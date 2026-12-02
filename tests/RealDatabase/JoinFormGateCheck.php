<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

/**
 * Join Rules plan, J6: the join form brings its own rules gate, checked over real HTTP
 * with real redirects, on owner pages written next to the site (return mode, so every
 * redirect is a real Location header):
 *
 * - a join page shows the gate in place of the form; agreeing comes back to the same
 *   page, address and all, where the form now shows; with an absolute and with a
 *   relative $luster_redirect_url the gate still comes back to the page, and the join
 *   itself goes on to the override;
 * - a page with the gate (rules-gate.php) and the form, in either order, has one gate,
 *   and the form once the fan agrees;
 * - the old two-page layout: a rules page's gate sends the fan on to the join page,
 *   which shows the form;
 * - two listings' join forms on one page each show their own gate, and agreeing to one
 *   leaves the other's.
 *
 * Each fan is a new browser. What it changes (both listings' rules, the switch, the
 * Rules add-on, the fans who joined, its pages) is put back afterwards.
 */
final class JoinFormGateCheck
{
    private const CATS_RULES     = 'Gate check: be kind to the moon.';
    private const CAPITALS_RULES = 'Gate check: be kind to the sun.';

    /** @param array<string, int|string> $ids */
    public static function run(Report $report, LusterSite $site, array $ids): void
    {
        $report->section('Join Rules: the join form brings its own gate');

        $cats     = (int) $ids['listing'];
        $capitals = (int) $ids['capitals_listing'];
        $pdo      = $site->pdo();
        $table    = (string) $site->value('SELECT dbtable FROM owned WHERE listingid = ?', [$cats]);
        $folder   = $site->root . '/gate-check';

        $rulesWereOn = (int) $site->value("SELECT COUNT(*) FROM lstr_addons WHERE addon_key = 'Rules'") === 1;
        if (!$rulesWereOn) {
            $site->browser->get('/public/admin/addons');
            $site->browser->post('/public/admin/addons/install', ['addon_key' => 'Rules']);
        }
        $oldMode  = $site->value("SELECT setting_value FROM lstr_site_settings WHERE setting_key = 'rules_mode'");
        $oldRules = [];
        foreach ([$cats, $capitals] as $id) {
            $row = $site->rows('SELECT body, enabled, use_global, ask_agreement FROM lstr_rules WHERE fanlisting_id = ?', [$id]);
            $oldRules[$id] = $row[0] ?? null;
        }

        try {
            $pdo->exec("INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES ('rules_mode', 'per_listing') ON DUPLICATE KEY UPDATE setting_value = 'per_listing'");
            $own = $pdo->prepare('INSERT INTO lstr_rules (fanlisting_id, body, enabled, use_global, ask_agreement) VALUES (?, ?, 1, 0, 1)
                ON DUPLICATE KEY UPDATE body = VALUES(body), enabled = 1, use_global = 0, ask_agreement = 1');
            $own->execute([$cats, self::CATS_RULES]);
            $own->execute([$capitals, self::CAPITALS_RULES]);

            self::writePages($site, $folder, $cats, $capitals);
            self::checkTheJoinPage($report, $site, $cats);
            self::checkTheOverrides($report, $site, $cats, $table);
            self::checkOneGateAPage($report, $site, $cats);
            self::checkTheRulesPageLayout($report, $site, $cats);
            self::checkTwoListings($report, $site, $cats, $capitals);
        } finally {
            $pdo->prepare("DELETE FROM `{$table}` WHERE email LIKE 'gate-check-%@example.com'")->execute();
            foreach ($oldRules as $id => $row) {
                if ($row === null) {
                    $pdo->prepare('DELETE FROM lstr_rules WHERE fanlisting_id = ?')->execute([$id]);
                } else {
                    $pdo->prepare('UPDATE lstr_rules SET body = ?, enabled = ?, use_global = ?, ask_agreement = ? WHERE fanlisting_id = ?')
                        ->execute([$row['body'], $row['enabled'], $row['use_global'], $row['ask_agreement'], $id]);
                }
            }
            if ($oldMode === false) {
                $pdo->exec("DELETE FROM lstr_site_settings WHERE setting_key = 'rules_mode'");
            } else {
                $pdo->prepare("UPDATE lstr_site_settings SET setting_value = ? WHERE setting_key = 'rules_mode'")->execute([$oldMode]);
            }
            if (!$rulesWereOn) {
                $pdo->exec("DELETE FROM lstr_addons WHERE addon_key = 'Rules'");
            }
            if (is_dir($folder)) {
                LusterSite::removeFolder($folder);
            }
        }
    }

    /** The owner's pages: each draws its embeds in return mode and prints them between markers. */
    private static function writePages(LusterSite $site, string $folder, int $cats, int $capitals): void
    {
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        $embed = var_export(str_replace('\\', '/', $site->root) . '/public/embed', true);
        $page  = static fn(string $body): string => "<?php\ndeclare(strict_types=1);\n\$luster_return = true;\n\$luster_fanlisting_id = {$cats};\n" . $body;
        $join  = "\$form = require {$embed} . '/join.php';\n";
        $gate  = "\$gate = require {$embed} . '/rules-gate.php';\n";

        $pages = [
            'join.php'          => $page($join . "echo '[JOIN]' . \$form . '[END]';\n"),
            'join-absolute.php' => $page('$luster_redirect_url = ' . var_export($site->url . '/gate-check/thanks.php', true) . ";\n" . $join . "echo '[JOIN]' . \$form . '[END]';\n"),
            'join-relative.php' => $page("\$luster_redirect_url = 'thanks.php';\n" . $join . "echo '[JOIN]' . \$form . '[END]';\n"),
            // The override page: as in every form embed, it's where the join form posts as
            // well as where it lands, so it has the join form too, which takes the post.
            'thanks.php'        => $page($join . "echo '[THANKS]' . \$form . '[END]';\n"),
            'gate-then-form.php' => $page($gate . $join . "echo '[GATE]' . \$gate . '[FORM]' . \$form . '[END]';\n"),
            'form-then-gate.php' => $page($join . $gate . "echo '[FORM]' . \$form . '[GATE]' . \$gate . '[END]';\n"),
            'rules.php'         => $page("\$luster_redirect_url = 'join.php';\n" . $gate . "echo '[RULES]' . \$gate . '[END]';\n"),
            'two-listings.php'  => $page($join . "\$first = \$form;\n\$luster_fanlisting_id = {$capitals};\n" . $join
                . "echo '[A]' . \$first . '[B]' . \$form . '[END]';\n"),
        ];
        foreach ($pages as $name => $php) {
            file_put_contents($folder . '/' . $name, $php);
        }
    }

    /** What a page drew between two of its markers. */
    private static function between(Page $page, string $from, string $to): string
    {
        return (string) strstr(substr((string) strstr($page->body, $from), strlen($from)), $to, true);
    }

    private static function hasGate(string $html, int $listing): bool
    {
        return str_contains($html, 'value="rules_gate:' . $listing . '"');
    }

    private static function hasForm(string $html, int $listing): bool
    {
        return str_contains($html, 'value="join:' . $listing . '"');
    }

    /** The gate's "I agree", sent the way the browser sends its form: to the page it's on. */
    private static function agree(Browser $fan, string $path, int $listing): Page
    {
        return $fan->post($path, ['_luster_embed_form' => 'rules_gate:' . $listing, 'agree' => '1']);
    }

    private static function checkTheJoinPage(Report $report, LusterSite $site, int $cats): void
    {
        $fan  = new Browser($site->url);
        $path = '/gate-check/join.php?from=check&n=1';
        $page = $fan->get($path);
        $join = self::between($page, '[JOIN]', '[END]');
        $report->check(
            'a join page shows the rules gate in place of the form, posting back to the same page',
            self::hasGate($join, $cats) && !self::hasForm($join, $cats) && str_contains($join, self::CATS_RULES)
                && str_contains($join, 'action="' . htmlspecialchars($path, ENT_QUOTES) . '"'),
            $page->excerpt(900),
        );

        $page = self::agree($fan, $path, $cats);
        $join = self::between($page, '[JOIN]', '[END]');
        $report->check(
            'agreeing comes back to the same page, address and all, where the form now shows',
            $page->url === $site->url . $path && self::hasForm($join, $cats) && !self::hasGate($join, $cats),
            $page->url . "\n" . $page->excerpt(900),
        );
    }

    /**
     * With $luster_redirect_url (absolute, then relative), the gate still comes back to the
     * join page, and the join itself goes on to the override.
     */
    private static function checkTheOverrides(Report $report, LusterSite $site, int $cats, string $table): void
    {
        $forms = [];
        foreach (['absolute', 'relative'] as $kind) {
            $a    = $kind === 'absolute' ? 'an' : 'a';
            $fan  = new Browser($site->url);
            $path = '/gate-check/join-' . $kind . '.php';
            $page = $fan->get($path);
            $report->check(
                "with {$a} {$kind} \$luster_redirect_url, the gate posts to the join page itself",
                self::hasGate($page->body, $cats) && $page->contains('action="' . $path . '"') && !$page->contains('thanks.php'),
                $page->excerpt(900),
            );
            $page = self::agree($fan, $path, $cats);
            $report->check(
                "with {$a} {$kind} \$luster_redirect_url, agreeing comes back to the join page, not to the override",
                $page->url === $site->url . $path && self::hasForm(self::between($page, '[JOIN]', '[END]'), $cats),
                $page->url . "\n" . $page->excerpt(600),
            );
            $forms[$kind] = [$fan, $path, $page, $a];
        }

        // The form checks the time since it was shown.
        sleep(3);
        foreach ($forms as $kind => [$fan, $path, $form, $a]) {
            $fields = EverydayWorkCheck::joinFields($form);
            $action = preg_match('~<form[^>]*\saction="([^"]*)"(?:(?!</form>).)*value="join:' . $cats . '"~s', $form->body, $found) === 1
                ? html_entity_decode($found[1], ENT_QUOTES) : null;
            if ($fields === null || $action === null) {
                $report->fail("with {$a} {$kind} \$luster_redirect_url, the join form shows its question, trap, id and address", $form->excerpt(900));
                continue;
            }
            // Sent where the form says, as a browser would: the override, absolute or next to the page.
            $target = str_starts_with($action, $site->url) ? substr($action, strlen($site->url))
                : (str_starts_with($action, '/') ? $action : '/gate-check/' . $action);
            $email  = 'gate-check-' . $kind . '@example.com';
            $page   = $fan->post($target, ['email' => $email, 'name' => 'Gate Check ' . ucfirst($kind)] + $fields);
            $saved = $site->value("SELECT pending FROM `{$table}` WHERE email = ?", [$email]);
            $report->check(
                "with {$a} {$kind} \$luster_redirect_url, the join itself goes on to the override",
                $page->url === $site->url . '/gate-check/thanks.php' && $page->contains('[THANKS]') && $saved !== false,
                $page->url . "\n" . $page->excerpt(600),
            );
        }
    }

    /** The gate and the form on one page, in both orders: one gate, then the form. */
    private static function checkOneGateAPage(Report $report, LusterSite $site, int $cats): void
    {
        foreach (['gate-then-form' => 'the gate above the form', 'form-then-gate' => 'the form above the gate'] as $name => $what) {
            $fan  = new Browser($site->url);
            $path = '/gate-check/' . $name . '.php';
            $page = $fan->get($path);
            $gate = self::between($page, '[GATE]', $name === 'gate-then-form' ? '[FORM]' : '[END]');
            $form = self::between($page, '[FORM]', $name === 'gate-then-form' ? '[END]' : '[GATE]');
            $first = $name === 'gate-then-form' ? $gate : $form;
            $second = $name === 'gate-then-form' ? $form : $gate;
            $report->check(
                "{$what}: one gate, from whichever comes first, and nothing from the other",
                substr_count($page->body, 'value="rules_gate:' . $cats . '"') === 1 && self::hasGate($first, $cats)
                    && trim($second) === '' && !self::hasForm($page->body, $cats),
                $page->excerpt(900),
            );

            $page = self::agree($fan, $path, $cats);
            $report->check(
                "{$what}: agreeing comes back to the page, with the form and no gate",
                $page->url === $site->url . $path && self::hasForm(self::between($page, '[FORM]', $name === 'gate-then-form' ? '[END]' : '[GATE]'), $cats)
                    && !self::hasGate($page->body, $cats),
                $page->url . "\n" . $page->excerpt(900),
            );
        }
    }

    /** The old layout: the gate on a rules page of its own, sending fans on to the join page. */
    private static function checkTheRulesPageLayout(Report $report, LusterSite $site, int $cats): void
    {
        $fan  = new Browser($site->url);
        $page = $fan->get('/gate-check/rules.php');
        $report->check('a rules page of its own shows the gate', self::hasGate(self::between($page, '[RULES]', '[END]'), $cats), $page->excerpt(600));

        $page = self::agree($fan, '/gate-check/rules.php', $cats);
        $report->check(
            'its gate sends the fan on to the join page, which shows the form',
            $page->url === $site->url . '/gate-check/join.php' && self::hasForm(self::between($page, '[JOIN]', '[END]'), $cats),
            $page->url . "\n" . $page->excerpt(600),
        );
    }

    /** Two listings' join forms on one page: a gate each; agreeing to one leaves the other's. */
    private static function checkTwoListings(Report $report, LusterSite $site, int $cats, int $capitals): void
    {
        $fan  = new Browser($site->url);
        $page = $fan->get('/gate-check/two-listings.php');
        $report->check(
            "two listings' join forms on one page each show their own gate",
            self::hasGate(self::between($page, '[A]', '[B]'), $cats) && self::hasGate(self::between($page, '[B]', '[END]'), $capitals)
                && $page->contains(self::CATS_RULES) && $page->contains(self::CAPITALS_RULES),
            $page->excerpt(900),
        );

        $page = self::agree($fan, '/gate-check/two-listings.php', $cats);
        $report->check(
            "agreeing to one listing's rules shows its form, and the other's gate stays",
            self::hasForm(self::between($page, '[A]', '[B]'), $cats) && self::hasGate(self::between($page, '[B]', '[END]'), $capitals),
            $page->excerpt(900),
        );
    }
}
