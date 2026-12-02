<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use CurlHandle;

/**
 * Disable on the Add-ons page switches an add-on off on the owner's pages too, checked
 * over real HTTP with the snippets on the stand-in host page (embed-host.php).
 *
 * The forms (adoption, KIM sign-up, the rules gate):
 *
 *   - The add-on on: the snippet shows its form.
 *   - The real Disable button: a form opened before it gets no redirect back, saves
 *     nothing, and the snippet prints nothing, then and on the next visit, and a new
 *     visitor isn't given a session.
 *   - The real Enable button: the form is back, and a form sent then is handled
 *     again, which ends in a redirect back to the page (for adoption and KIM because
 *     it was sent too fast, so nothing is saved either way).
 *
 * The lists (a listing's news, the collective's news, the wishlist): they show their
 * entry while on, nothing at all while off (and no session), and the entry again once
 * back on.
 *
 * The visitor gets its own small curl client, because Browser follows redirects and
 * this has to see them. The admin's clicks go through the signed-in Browser. Everything
 * it changes is put back for the checks that follow.
 */
final class AddonsSwitchedOffCheck
{
    /** @param array<string, int> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Switched-off add-ons');

        $listing = $ids['listing'];
        $pdo     = $site->pdo();

        $wasAdoptable = $site->value('SELECT for_adoption FROM lstr_fanlisting_settings WHERE fanlisting_id = ?', [$listing]);
        $pdo->prepare('INSERT INTO lstr_fanlisting_settings (fanlisting_id, for_adoption) VALUES (?, 1) ON DUPLICATE KEY UPDATE for_adoption = 1')
            ->execute([$listing]);
        try {
            self::checkForm($report, $site, 'Adoption', 'Adoption', '/embed-host.php?embed=adopt', [
                'listing_id'     => (string) $listing,
                'name'           => 'Switched Off',
                'email'          => 'switched-off@example.com',
                'captcha_answer' => 'nobody knows',
            ], static fn(): int => (int) $site->value('SELECT COUNT(*) FROM lstr_adoption_applications'));
        } finally {
            $pdo->prepare('UPDATE lstr_fanlisting_settings SET for_adoption = ? WHERE fanlisting_id = ?')
                ->execute([$wasAdoptable === false ? 0 : (int) $wasAdoptable, $listing]);
        }

        self::checkForm($report, $site, 'Kim', 'KIM', '/embed-host.php?embed=kim-signup', [
            'fanlisting_id'  => (string) $listing,
            'name'           => 'Switched Off',
            'email'          => 'switched-off@example.com',
            'captcha_answer' => 'nobody knows',
        ], static fn(): int => (int) $site->value('SELECT COUNT(*) FROM lstr_kim_members'));

        // The rules gate keeps the agreement in the visitor's session, so there's no row
        // to count; the redirect (or none) is what shows it was recorded.
        $oldRules = $site->value('SELECT body FROM lstr_rules WHERE fanlisting_id = ?', [$listing]);
        $oldOn    = $site->value('SELECT enabled FROM lstr_rules WHERE fanlisting_id = ?', [$listing]);
        $pdo->prepare("INSERT INTO lstr_rules (fanlisting_id, body, enabled) VALUES (?, 'Be kind to the moon.', 1) ON DUPLICATE KEY UPDATE body = 'Be kind to the moon.', enabled = 1")
            ->execute([$listing]);
        try {
            self::checkForm($report, $site, 'Rules', 'Rules', '/embed-host.php?embed=rules-gate&listing=' . $listing, ['agree' => '1'], null);
            // The Rules embed (to read, no form) is one of the lists.
            self::checkList($report, $site, 'Rules', 'The rules', '/embed-host.php?embed=rules&listing=' . $listing, 'Be kind to the moon.');
            $read = self::visit(self::visitor(), $site, '/embed-host.php?embed=rules&listing=' . $listing, null);
            $report->check('The rules: give no session even while Rules is on (there\'s no form)', $read['status'] === 200 && !$read['cookie'], self::explain($read));
        } finally {
            if ($oldRules === false) {
                $pdo->prepare('DELETE FROM lstr_rules WHERE fanlisting_id = ?')->execute([$listing]);
            } else {
                $pdo->prepare('UPDATE lstr_rules SET body = ?, enabled = ? WHERE fanlisting_id = ?')->execute([$oldRules, $oldOn, $listing]);
            }
        }

        $pdo->prepare("INSERT INTO lstr_newsfeed (fanlisting_id, title, body, posted_at) VALUES (?, 'Switched-off check: the listing news', 'News.', NOW())")
            ->execute([$listing]);
        $listingNews = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO lstr_newsfeed (fanlisting_id, title, body, posted_at) VALUES (NULL, 'Switched-off check: the collective news', 'News.', NOW())");
        $collectiveNews = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO lstr_wishlist (subject, type, active) VALUES ('Switched-off check wish', 'wanted', 1)");
        $wish = (int) $pdo->lastInsertId();
        try {
            self::checkList($report, $site, 'Newsfeed', "A listing's news", '/embed-host.php?embed=newsfeed&listing=' . $listing, 'Switched-off check: the listing news');
            self::checkList($report, $site, 'Newsfeed', "The collective's news", '/embed-host.php?embed=collective-newsfeed', 'Switched-off check: the collective news');
            self::checkList($report, $site, 'Wishlist', 'The wishlist', '/embed-host.php?embed=wishlist', 'Switched-off check wish');
        } finally {
            $pdo->prepare('DELETE FROM lstr_newsfeed WHERE id IN (?, ?)')->execute([$listingNews, $collectiveNews]);
            $pdo->prepare('DELETE FROM lstr_wishlist WHERE id = ?')->execute([$wish]);
        }
    }

    /**
     * The whole off-and-on-again run for one add-on's form snippet. $typed is what the
     * visitor types in; $saved counts what the form saves, or is null when it saves
     * nothing countable.
     *
     * @param array<string, string> $typed
     * @param (callable(): int)|null $saved
     */
    private static function checkForm(Report $report, LusterSite $site, string $key, string $name, string $page, array $typed, ?callable $saved): void
    {
        $wasOn     = self::isOn($site, $key);
        $lastLimit = (int) $site->value('SELECT COALESCE(MAX(id), 0) FROM lstr_rate_limits');
        $visitor   = self::visitor();

        try {
            if (!$wasOn) {
                self::press($site, 'install', $key);
            }
            $before = $saved === null ? 0 : $saved();

            $shown = self::visit($visitor, $site, $page, null);
            $report->check("{$name} on: the snippet shows its form", $shown['status'] === 200 && str_contains($shown['body'], '<form'), self::explain($shown));
            $form = self::formFields($shown['body']) + $typed;

            self::press($site, 'uninstall', $key);
            $report->check("The Disable button switches {$name} off", !self::isOn($site, $key));

            $sent = self::visit($visitor, $site, $page, $form);
            $report->check("{$name} off: a form opened before gets no redirect back", $sent['status'] === 200 && $sent['location'] === '', self::explain($sent));
            $report->check("{$name} off: and the snippet prints nothing", trim($sent['body']) === '', self::explain($sent));
            if ($saved !== null) {
                $report->check("{$name} off: and nothing is saved", $saved() === $before);
            }

            $again = self::visit($visitor, $site, $page, null);
            $report->check("{$name} off: the next visit shows nothing either", $again['status'] === 200 && trim($again['body']) === '', self::explain($again));
            $stranger = self::visit(self::visitor(), $site, $page, null);
            $report->check("{$name} off: and a new visitor isn't given a session", !$stranger['cookie'] && trim($stranger['body']) === '', self::explain($stranger));

            self::press($site, 'install', $key);
            $report->check("The Enable button switches {$name} back on", self::isOn($site, $key));

            $back = self::visit($visitor, $site, $page, null);
            $report->check("{$name} back on: the form shows again", $back['status'] === 200 && str_contains($back['body'], '<form'), self::explain($back));

            $handled = self::visit($visitor, $site, $page, self::formFields($back['body']) + $form);
            $report->check("{$name} back on: a form sent is handled again, with a redirect back", $handled['status'] === 302 && $handled['location'] !== '', self::explain($handled));
            if ($saved !== null) {
                $report->check("{$name} back on: sent too fast, so nothing is saved", $saved() === $before);
            }
        } finally {
            self::putBack($site, $key, $wasOn);
            $site->pdo()->prepare('DELETE FROM lstr_rate_limits WHERE id > ?')->execute([$lastLimit]);
        }
    }

    /** The same for a snippet that only shows things: $shows while on, nothing while off. */
    private static function checkList(Report $report, LusterSite $site, string $key, string $name, string $page, string $shows): void
    {
        $wasOn = self::isOn($site, $key);

        try {
            if (!$wasOn) {
                self::press($site, 'install', $key);
            }

            $on = self::visit(self::visitor(), $site, $page, null);
            $report->check("{$name}: shows its entry while {$key} is on", $on['status'] === 200 && str_contains($on['body'], $shows), self::explain($on));

            self::press($site, 'uninstall', $key);
            $off = self::visit(self::visitor(), $site, $page, null);
            $report->check("{$name}: shows nothing while {$key} is off", $off['status'] === 200 && trim($off['body']) === '', self::explain($off));
            $report->check("{$name}: and gives no session then", !$off['cookie']);

            self::press($site, 'install', $key);
            $back = self::visit(self::visitor(), $site, $page, null);
            $report->check("{$name}: shows its entry again once {$key} is back on", $back['status'] === 200 && str_contains($back['body'], $shows), self::explain($back));
        } finally {
            self::putBack($site, $key, $wasOn);
        }
    }

    /** Leaves the add-on on or off, as it was before the check. */
    private static function putBack(LusterSite $site, string $key, bool $wasOn): void
    {
        if (self::isOn($site, $key) !== $wasOn) {
            $site->pdo()->prepare($wasOn ? 'INSERT INTO lstr_addons (addon_key) VALUES (?)' : 'DELETE FROM lstr_addons WHERE addon_key = ?')
                ->execute([$key]);
        }
    }

    /** Presses Disable ("uninstall") or Enable ("install") for an add-on on the real Add-ons page. */
    private static function press(LusterSite $site, string $action, string $key): void
    {
        $site->browser->get('/public/admin/addons');
        $site->browser->post('/public/admin/addons/' . $action, ['addon_key' => $key]);
    }

    private static function isOn(LusterSite $site, string $key): bool
    {
        return (int) $site->value('SELECT COUNT(*) FROM lstr_addons WHERE addon_key = ?', [$key]) === 1;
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
     * @return array{status: int, location: string, cookie: bool, body: string}
     */
    private static function visit(CurlHandle $curl, LusterSite $site, string $page, ?array $fields): array
    {
        $location = '';
        $cookie   = false;
        curl_setopt_array($curl, [
            CURLOPT_URL            => $site->url . $page,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$location, &$cookie): int {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                if (stripos($line, 'Set-Cookie:') === 0) {
                    $cookie = true;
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
            'cookie'   => $cookie,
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

    /** @param array{status: int, location: string, cookie: bool, body: string} $page */
    private static function explain(array $page): string
    {
        return 'HTTP ' . $page['status'] . ($page['location'] !== '' ? ' to ' . $page['location'] : '')
            . ($page['cookie'] ? ' (sets a cookie)' : '')
            . ': ' . substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($page['body']))), 0, 300);
    }
}
