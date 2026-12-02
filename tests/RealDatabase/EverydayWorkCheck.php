<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use Luster\Support\FormQuestions;

/** What an owner and their fans do most days, through the real forms. */
final class EverydayWorkCheck
{
    public const SUBJECT = 'Real Database Cats';

    /** The listing's Success Message, and the Global one it's saved over. */
    private const OWN_SUCCESS    = '{if_joined_pending}<p class="fl-success">Thanks, {fan_name}! {listing_title} has you down.</p>{/if_joined_pending}';
    private const GLOBAL_SUCCESS = '{if_joined_pending}<p class="fl-success">Thanks from every listing.</p>{/if_joined_pending}';

    /**
     * Leaves the site with data on it, so the page walk later has something to show.
     *
     * @return array<string, int|string> The ids of what was made, for the later sections.
     */
    public static function run(Report $report, LusterSite $site): array
    {
        $report->section('Everyday work');

        $listing = self::addListing($report, $site);
        self::addMembers($report, $site, $listing);
        self::setSuccessMessages($report, $site, $listing);
        self::joinAsAFan($report, $site, $listing);
        self::approveTheFan($report, $site, $listing);
        self::setSpamQuestions($report, $site, $listing);
        self::addAField($report, $site, $listing);

        $affiliate = self::addAffiliate($report, $site, $listing);
        $ids = [
            'listing'   => (int) $listing['listingid'],
            'table'     => (string) $listing['dbtable'],
            'member'    => 'first@example.com',
            'affiliate' => $affiliate,
            'field'     => 'favorite_thing',
            'admin'     => (int) $site->value('SELECT id FROM lstr_admin_users ORDER BY id LIMIT 1'),
        ];

        self::addLotsOfMembers($report, $site, (string) $listing['dbtable']);
        self::restoreCollectiveDefaults($report, $site);

        FreshInstallCheck::checkNothingWasLogged($report, $site);

        return $ids;
    }

    /** @return array<string, mixed> The listing's row in `owned`. */
    private static function addListing(Report $report, LusterSite $site): array
    {
        $site->browser->get('/public/admin/listings/add');
        $page = $site->browser->post('/public/admin/listings/add', [
            'subject'      => self::SUBJECT,
            'title'        => 'Cats',
            'url'          => 'https://example.com/cats/',
            'email'        => 'owner@example.com',
            'status'       => 'current',
            'listing_type' => 'listing',
            'opened'       => '2024-03-05',
            'description'  => 'A listing for the check.',
        ]);

        $rows = $site->rows('SELECT * FROM owned WHERE subject = :subject', ['subject' => self::SUBJECT]);
        if (!$report->check('Add Listing saves the listing', count($rows) === 1, $page->excerpt())) {
            throw new \RuntimeException('Nothing after this can run without a listing.');
        }

        $table = (string) $rows[0]['dbtable'];
        $found = (int) $site->value(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name',
            ['name' => $table]
        );
        $report->check("Add Listing makes its member table ({$table})", $table !== '' && $found === 1, $page->excerpt());

        return $rows[0];
    }

    /** @param array<string, mixed> $listing */
    private static function addMembers(Report $report, LusterSite $site, array $listing): void
    {
        $id    = (int) $listing['listingid'];
        $table = (string) $listing['dbtable'];

        foreach ([['first@example.com', 'Canada', 'approved'], ['second@example.com', 'Japan', 'approved'], ['third@example.com', 'Japan', 'pending']] as [$email, $country, $status]) {
            $site->browser->get('/public/admin/members/add?listing_id=' . $id);
            $page = $site->browser->post('/public/admin/members/add', [
                'listing_id' => (string) $id,
                'name'       => 'Fan ' . strtok($email, '@'),
                'email'      => $email,
                'url'        => '',
                'country'    => $country,
                'showurl'    => '1',
                'status'     => $status,
                'email_fan'  => '0',
            ]);

            $pending = $site->value("SELECT pending FROM `{$table}` WHERE email = :email", ['email' => $email]);
            $report->check("Add Member saves {$email} as {$status}", $pending !== false && (int) $pending === ($status === 'pending' ? 1 : 0), $page->excerpt());
        }
    }

    /** @param array<string, mixed> $listing */
    private static function joinAsAFan(Report $report, LusterSite $site, array $listing): void
    {
        $id   = (int) $listing['listingid'];
        $fan  = new Browser($site->url);
        $form = $fan->get('/embed-host.php?embed=join&listing=' . $id);

        // Sent straight away, the form is turned away and comes back, fresh.
        $fields = self::joinFields($form);
        if ($fields === null) {
            $report->fail('The Join form shows its question, its trap and its id', $form->excerpt(600));
            return;
        }
        $form = $fan->post('/public/join/' . $id, $fields);
        $report->check('a Join form sent straight away is turned away', $form->contains('That was quick!'), $form->excerpt(600));

        // Three seconds after it was shown, it goes through.
        $fields = self::joinFields($form);
        if ($fields === null) {
            $report->fail('The Join form comes back with a new question and id', $form->excerpt(600));
            return;
        }
        sleep(3);
        $page = $fan->post('/public/join/' . $id, $fields);

        $table   = (string) $listing['dbtable'];
        $pending = $site->value("SELECT pending FROM `{$table}` WHERE email = :email", ['email' => 'fan@example.com']);
        $report->check('a fan can join and waits for approval', $pending !== false && (int) $pending === 1, $page->excerpt());
        $report->check("the fan who joined sees the listing's own Success Message", $page->contains('Thanks, A Real Fan! Cats has you down.'), $page->excerpt(600));
    }

    /**
     * The Success Message saved on Global Templates and on the listing's Templates
     * tab, through the real pages, and both read back from the real tables. The fan
     * who joins next sees the listing's own one (joinAsAFan()).
     *
     * @param array<string, mixed> $listing
     */
    private static function setSuccessMessages(Report $report, LusterSite $site, array $listing): void
    {
        $id = (int) $listing['listingid'];

        $site->browser->get('/public/admin/listings/global-templates');
        $page  = $site->browser->post('/public/admin/listings/global-templates', ['listing_default_success_template' => self::GLOBAL_SUCCESS]);
        $saved = $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key', ['key' => 'listing_default_success_template']);
        $report->check('Global Templates saves the Success Message', $saved === self::GLOBAL_SUCCESS, $page->excerpt());

        $site->browser->get('/public/admin/listings/' . $id . '/edit');
        $page  = $site->browser->post('/public/admin/listings/' . $id . '/templates', ['success_template' => self::OWN_SUCCESS]);
        $saved = $site->value('SELECT success_template FROM lstr_fanlisting_settings WHERE fanlisting_id = :id', ['id' => $id]);
        $report->check("the listing's Templates tab saves its own Success Message", $saved === self::OWN_SUCCESS, $page->excerpt());
        $report->check("the Templates tab shows the listing's Success Message after saving", $page->contains(htmlspecialchars(self::OWN_SUCCESS, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')), $page->excerpt());

        self::closingScriptTagInAGlobalTemplate($report, $site, $id);
    }

    /**
     * A listing's Templates tab hands Reset to Default its texts in a JSON block,
     * the saved Global Templates among them. One holding </script> mustn't end that
     * block early (JsonScriptBlocksTest): its text comes back whole, and none of it
     * lands on the page as markup. Stats, which nothing here draws; put back after.
     */
    private static function closingScriptTagInAGlobalTemplate(Report $report, LusterSite $site, int $id): void
    {
        $key    = 'listing_default_stats_template';
        $text   = '<p>{listing_title}</p></script><img src="x" alt="realdb-escaped"><!-- <script>alert(1)</script>';
        $pdo    = $site->pdo();
        $before = $site->value('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key', ['key' => $key]);
        $put    = static function (mixed $value) use ($pdo, $key): void {
            $pdo->prepare('DELETE FROM lstr_site_settings WHERE setting_key = :key')->execute(['key' => $key]);
            if (is_string($value)) {
                $pdo->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:key, :value)')->execute(['key' => $key, 'value' => $value]);
            }
        };
        $put($text);
        try {
            $page = $site->browser->get('/public/admin/listings/' . $id . '/edit');
        } finally {
            $put($before);
        }

        preg_match('#<script type="application/json" id="luster-coltpl-defaults">(.*?)</script>#s', $page->body, $block);
        $defaults = json_decode($block[1] ?? '', true);
        $report->check("a Global Template holding </script> comes back whole for the Templates tab's Reset to Default", is_array($defaults) && ($defaults['stats_template'] ?? null) === $text, $page->excerpt());
        // Out of a broken block, the tag lands with JSON's \" quotes; inside the textarea
        // it's escaped (&lt;img), and inside a whole block it's <img.
        $report->check("none of that template lands on the listing's page as markup", preg_match('#<img src=\\\\?"x\\\\?" alt=#', $page->body) !== 1, $page->excerpt());
    }

    /**
     * The owner's spam questions (Migration 116): the collective's list from
     * Settings, then the listing's own with its switch on, each asked by the Join
     * form in turn, and back to the built-ins at the end.
     *
     * @param array<string, mixed> $listing
     */
    private static function setSpamQuestions(Report $report, LusterSite $site, array $listing): void
    {
        $id  = (int) $listing['listingid'];
        $fan = new Browser($site->url);

        $site->browser->get('/public/admin/settings');
        $page = $site->browser->post('/public/admin/blacklist/questions', [
            'q_question' => ['Which café is ours?', 'What is our mascot?'],
            'q_answers'  => ['Café Luna, the Luna', 'a cat'],
        ]);
        $saved = $site->rows('SELECT question, answers FROM lstr_form_questions WHERE fanlisting_id = 0 ORDER BY position');
        $report->check(
            "the collective's spam questions save",
            array_column($saved, 'question') === ['Which café is ours?', 'What is our mascot?']
                && json_decode((string) ($saved[0]['answers'] ?? ''), true) === ['Café Luna', 'the Luna'],
            $page->excerpt()
        );
        $asked = self::questionOn($fan->get('/embed-host.php?embed=join&listing=' . $id));
        $report->check("a listing's Join form asks the collective's questions", in_array($asked, ['Which café is ours?', 'What is our mascot?'], true), (string) $asked);

        $site->browser->get('/public/admin/listings/' . $id . '/edit');
        $page = $site->browser->post('/public/admin/listings/' . $id . '/questions', [
            'own_questions' => '1',
            'q_question'    => ['Which cat is the mascot?'],
            'q_answers'     => ['Luna'],
        ]);
        $own = $site->value('SELECT own_questions FROM lstr_fanlisting_settings WHERE fanlisting_id = :id', ['id' => $id]);
        $report->check("a listing's own spam questions switch on", $own !== false && (int) $own === 1, $page->excerpt());
        $asked = self::questionOn($fan->get('/embed-host.php?embed=join&listing=' . $id));
        $report->check('then its Join form asks its own', $asked === 'Which cat is the mascot?', (string) $asked);

        // Back as they were, for the checks after this one.
        $site->browser->get('/public/admin/settings');
        $site->browser->post('/public/admin/blacklist/questions/reset');
        $site->browser->get('/public/admin/listings/' . $id . '/edit');
        $site->browser->post('/public/admin/listings/' . $id . '/questions', ['q_question' => [''], 'q_answers' => ['']]);
        $left = (int) $site->value('SELECT COUNT(*) FROM lstr_form_questions');
        $report->check('going back to the built-in questions empties the list', $left === 0, (string) $left);
        $asked = self::questionOn($fan->get('/embed-host.php?embed=join&listing=' . $id));
        $report->check('and the Join form asks a built-in one again', isset(self::builtInAnswers()[(string) $asked]), (string) $asked);
    }

    /** The question in a form's "Captcha: ..." label, or null when there isn't one. */
    private static function questionOn(Page $form): ?string
    {
        return preg_match('/Captcha: ([^<]+)/', $form->body, $label) === 1
            ? trim(html_entity_decode($label[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            : null;
    }

    /** @return array<string, string> Each built-in question, with an answer it accepts. */
    private static function builtInAnswers(): array
    {
        $answers = [];
        foreach (FormQuestions::BUILT_IN as $question) {
            $answers[$question['question']] = $question['answers'][0];
        }
        return $answers;
    }

    /**
     * What a fan sends with the Join form on $form: their details, the answer to
     * its question (a built-in one: nothing else is saved yet), the site's trap
     * left empty, and the form's id. Null when the page doesn't show all of those.
     * JoinFormGateCheck sends it too.
     *
     * @return array<string, string>|null
     */
    public static function joinFields(Page $form): ?array
    {
        $trap = preg_match('/<div style="display:none" aria-hidden="true"><input type="text" name="([^"]+)"/', $form->body, $found) === 1
            ? html_entity_decode($found[1], ENT_QUOTES)
            : '';
        $formId = $form->hiddenValue('_luster_form_id');
        $answer = self::builtInAnswers()[(string) self::questionOn($form)] ?? null;
        if ($trap === '' || $formId === '' || $answer === null) {
            return null;
        }

        return [
            'name'               => 'A Real Fan',
            'email'              => 'fan@example.com',
            'url'                => '',
            'country'            => 'Canada',
            'password'           => '',
            'password_confirm'   => '',
            $trap                => '',
            'captcha_answer'     => $answer,
            '_luster_form_id'    => $formId,
            '_luster_embed_form' => $form->hiddenValue('_luster_embed_form'),
        ];
    }

    private static function approveTheFan(Report $report, LusterSite $site, array $listing): void
    {
        $id    = (int) $listing['listingid'];
        $table = (string) $listing['dbtable'];

        $site->browser->get('/public/admin/members/' . $id . '?status=pending');
        $page = $site->browser->post('/public/admin/members/' . $id . '/approve', ['member_email' => 'fan@example.com']);

        $pending = $site->value("SELECT pending FROM `{$table}` WHERE email = :email", ['email' => 'fan@example.com']);
        $report->check('approving the fan works', $pending !== false && (int) $pending === 0, $page->excerpt());
    }

    /** @param array<string, mixed> $listing */
    private static function addAField(Report $report, LusterSite $site, array $listing): void
    {
        $id = (int) $listing['listingid'];

        $site->browser->get('/public/admin/listings/' . $id . '/fields');
        $page = $site->browser->post('/public/admin/listings/' . $id . '/fields/add', [
            'field_name'  => 'favorite_thing',
            'name'        => 'favorite_thing',
            'field_label' => 'Favorite Thing',
            'label'       => 'Favorite Thing',
            'field_type'  => 'text',
            'type'        => 'text',
        ]);

        $column = (int) $site->value(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
            ['t' => (string) $listing['dbtable'], 'c' => 'favorite_thing']
        );
        $report->check('adding a field makes its column', $column === 1, $page->excerpt());
    }

    /** @param array<string, mixed> $listing */
    private static function addAffiliate(Report $report, LusterSite $site, array $listing): int
    {
        $site->browser->get('/public/admin/affiliates/add');
        $page = $site->browser->post('/public/admin/affiliates/add', [
            'fanlisting_id' => (string) $listing['listingid'],
            'name'          => 'A Friend',
            'url'           => 'https://example.com/friend/',
            'email'         => 'friend@example.com',
            'sort_order'    => '1',
        ]);

        $id = (int) $site->value('SELECT id FROM lstr_affiliates ORDER BY id DESC LIMIT 1');
        $report->check('adding an affiliate works', $id > 0, $page->excerpt());

        return $id;
    }

    /**
     * Collective Settings: settings saved through the page, then "Restore to Defaults",
     * which clears every one of them, so each is back to a fresh install's (switches
     * on, addresses blank). The site has Adoption and KIM on, so their addresses too.
     */
    private static function restoreCollectiveDefaults(Report $report, LusterSite $site): void
    {
        $keys = [
            'collective_contact_enabled', 'collective_contact_recipient', 'collective_affiliate_apply_enabled',
            'collective_form_url_codes_submit', 'collective_form_url_affiliate_apply', 'collective_form_url_contact',
            'collective_codes_submit_enabled', 'collective_form_url_adopt',
            'kim_url_signup', 'kim_url_update', 'kim_url_reset', 'kim_url_list',
        ];
        $values = static function () use ($site, $keys): array {
            $marks = implode(', ', array_fill(0, count($keys), '?'));
            $found = array_fill_keys($keys, null);
            foreach ($site->rows("SELECT setting_key, setting_value FROM lstr_site_settings WHERE setting_key IN ({$marks})", $keys) as $row) {
                $found[$row['setting_key']] = $row['setting_value'];
            }
            return $found;
        };

        // Every switch left off (unticked boxes aren't sent) and every address filled in.
        $site->browser->get('/public/admin/collective/settings');
        $site->browser->post('/public/admin/collective/settings', [
            'collective_contact_recipient'        => 'collective@example.com',
            'collective_form_url_codes_submit'    => 'give-codes.php',
            'collective_form_url_affiliate_apply' => 'link-us.php',
            'collective_form_url_contact'         => 'talk.php',
            'collective_form_url_adopt'           => 'adopt-us.php',
            'kim_url_signup'                      => 'kim-join.php',
            'kim_url_update'                      => 'kim-change.php',
            'kim_url_reset'                       => 'kim-forgot.php',
            'kim_url_list'                        => 'kim-all.php',
        ]);
        $saved = $values();
        $report->check(
            'Collective Settings save every setting',
            $saved['collective_contact_enabled'] === '0' && $saved['collective_codes_submit_enabled'] === '0'
                && $saved['collective_form_url_contact'] === 'talk.php' && $saved['kim_url_list'] === 'kim-all.php',
            json_encode($saved)
        );

        $site->browser->get('/public/admin/collective/settings');
        $page  = $site->browser->post('/public/admin/collective/settings', ['reset_defaults' => '1']);
        $after = $values();
        $report->check(
            'Collective Settings: Restore to Defaults clears every setting on the page',
            $after === array_fill_keys($keys, null) && $page->contains('Collective settings restored to defaults.'),
            json_encode($after) . ' ' . $page->excerpt(300)
        );
    }

    /** Enough rows that the member list has a second page and the stats have something to count. */
    private static function addLotsOfMembers(Report $report, LusterSite $site, string $table): void
    {
        $stmt = $site->pdo()->prepare(
            "INSERT INTO `{$table}` (email, name, country, url, pending, password, showemail, showurl, added)
             VALUES (:email, :name, :country, '', 0, '', 0, 1, '2024-06-01')"
        );
        foreach (range(1, 40) as $number) {
            $stmt->execute(['email' => "bulk{$number}@example.com", 'name' => "Bulk Fan {$number}", 'country' => $number % 2 === 0 ? 'Japan' : 'Brazil']);
        }

        $report->check('the member table takes a batch of rows', true);
    }
}
