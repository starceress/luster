<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use CurlHandle;

/**
 * Disable on the Add-ons page switches an add-on off on the owner's pages too, checked
 * over real HTTP with the adoption snippet on the stand-in host page (embed-host.php):
 *
 *   - Adoption on: the snippet shows its form.
 *   - The real Disable button: a form opened before it gets no redirect back, saves
 *     nothing, and the snippet prints nothing, then and on the next visit.
 *   - The real Enable button: the form is back, and a form sent then is handled
 *     again, which ends in a redirect back to the page (here because it was sent too
 *     fast, so nothing is saved either way).
 *
 * The visitor gets its own small curl client, because Browser follows redirects and
 * this has to see them. The admin's clicks go through the signed-in Browser. Everything
 * it changes is put back for the checks that follow.
 */
final class AddonsSwitchedOffCheck
{
    private const PAGE = '/embed-host.php?embed=adopt';

    /** @param array<string, int> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Switched-off add-ons');

        $listing      = $ids['listing'];
        $wasAdoptable = $site->value('SELECT for_adoption FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$listing]);
        $lastLimit    = (int) $site->value('SELECT COALESCE(MAX(id), 0) FROM lstr_rate_limits');
        $applications = static fn(): int => (int) $site->value('SELECT COUNT(*) FROM lstr_adoption_applications');
        $before       = $applications();

        $site->pdo()->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, for_adoption) VALUES (?, 1) ON DUPLICATE KEY UPDATE for_adoption = 1')
            ->execute([$listing]);
        $visitor = self::visitor();

        try {
            $page = self::visit($visitor, $site, null);
            $report->check('Adoption on: the snippet shows its form', $page['status'] === 200 && str_contains($page['body'], '<form'), self::explain($page));
            $form = self::formFields($page['body']) + [
                'listing_id'     => (string) $listing,
                'name'           => 'Switched Off',
                'email'          => 'switched-off@example.com',
                'captcha_answer' => 'nobody knows',
            ];

            self::press($site, 'uninstall');
            $report->check('The Disable button switches Adoption off', !self::isOn($site));

            $sent = self::visit($visitor, $site, $form);
            $report->check('Off: a form opened before gets no redirect back', $sent['status'] === 200 && $sent['location'] === '', self::explain($sent));
            $report->check('Off: and the snippet prints nothing', trim($sent['body']) === '', self::explain($sent));
            $report->check('Off: and nothing is saved', $applications() === $before);

            $again = self::visit($visitor, $site, null);
            $report->check('Off: the next visit shows nothing either', $again['status'] === 200 && trim($again['body']) === '', self::explain($again));

            self::press($site, 'install');
            $report->check('The Enable button switches Adoption back on', self::isOn($site));

            $back = self::visit($visitor, $site, null);
            $report->check('Back on: the form shows again', $back['status'] === 200 && str_contains($back['body'], '<form'), self::explain($back));

            $handled = self::visit($visitor, $site, self::formFields($back['body']) + $form);
            $report->check('Back on: a form sent is handled again, with a redirect back', $handled['status'] === 302 && $handled['location'] !== '', self::explain($handled));
            $report->check('Back on: sent too fast, so nothing is saved', $applications() === $before);
        } finally {
            if (!self::isOn($site)) {
                $site->pdo()->exec("INSERT INTO lstr_addons (addon_key) VALUES ('Adoption')");
            }
            $site->pdo()->prepare('UPDATE lstr_fanlisting_settings SET for_adoption = ? WHERE fanlisting_id = ?')
                ->execute([$wasAdoptable === false ? 0 : (int) $wasAdoptable, $listing]);
            $site->pdo()->prepare('DELETE FROM lstr_rate_limits WHERE id > ?')->execute([$lastLimit]);
        }
    }

    /** Presses Disable ("uninstall") or Enable ("install") for Adoption on the real Add-ons page. */
    private static function press(LusterSite $site, string $action): void
    {
        $site->browser->get('/public/admin/addons');
        $site->browser->post('/public/admin/addons/' . $action, ['addon_key' => 'Adoption']);
    }

    private static function isOn(LusterSite $site): bool
    {
        return (int) $site->value("SELECT COUNT(*) FROM lstr_addons WHERE addon_key = 'Adoption'") === 1;
    }

    /** A visitor's browser that keeps cookies and doesn't follow redirects. */
    private static function visitor(): CurlHandle
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_COOKIEFILE     => '', // the in-memory cookie jar, for the session
            CURLOPT_HTTPHEADER     => ['Expect:'],
        ]);

        return $curl;
    }

    /**
     * Opens the host page, or sends it a form when $fields is given.
     *
     * @param array<string, string>|null $fields
     * @return array{status: int, location: string, body: string}
     */
    private static function visit(CurlHandle $curl, LusterSite $site, ?array $fields): array
    {
        $location = '';
        curl_setopt_array($curl, [
            CURLOPT_URL            => $site->url . self::PAGE,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$location): int {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
        ]);
        if ($fields === null) {
            curl_setopt($curl, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields)]);
        }
        $body = curl_exec($curl);

        return [
            'status'   => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'location' => $location,
            'body'     => is_string($body) ? $body : '',
        ];
    }

    /**
     * The hidden fields a browser sends back with the form: the session's token, the
     * form's own entry, which form it is, and the empty trap.
     *
     * @return array<string, string>
     */
    private static function formFields(string $html): array
    {
        preg_match_all('/<input\b[^>]*\btype="hidden"[^>]*>/i', $html, $inputs);
        $fields = [];
        foreach ($inputs[0] as $input) {
            if (preg_match('/\bname="([^"]*)"/', $input, $name) === 1) {
                $value = preg_match('/\bvalue="([^"]*)"/', $input, $found) === 1 ? html_entity_decode($found[1], ENT_QUOTES) : '';
                $fields[html_entity_decode($name[1], ENT_QUOTES)] = $value;
            }
        }

        return $fields;
    }

    /** @param array{status: int, location: string, body: string} $page */
    private static function explain(array $page): string
    {
        return 'HTTP ' . $page['status'] . ($page['location'] !== '' ? ' to ' . $page['location'] : '')
            . ': ' . substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($page['body']))), 0, 300);
    }
}
