<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Manages the email/domain blacklist from the Settings panel. Blacklist patterns
 are either full email addresses or @domain patterns that block matching
 addresses from joining any listing. Provides add and delete actions, with the
 index redirecting to the blacklist panel on the Settings page. Also saves the
 same panel's Blocked Words and Links card (FormTextRules).
*/

declare(strict_types=1);

namespace Luster\Controllers\Admin;

use Luster\Core\Application;
use Luster\Core\Request;
use Luster\Core\Response;
use Luster\Repositories\ActivityRepo;
use Luster\Repositories\BlacklistRepo;
use Luster\Repositories\SiteSettingsRepo;
use Luster\Support\FormTextRules;

/**
 * Manages the email/domain blacklist accessible from the Settings panel.
 *
 * Blacklist patterns are either full email addresses or @domain suffixes that
 * block matching addresses from joining any listing. The index simply redirects
 * to the blacklist panel on the Settings page; the add and delete actions handle
 * mutations and redirect back to the same panel after logging each change.
 */
final class BlacklistController
{
    /** A refused Blocked Words and Links save: what was typed, and the problem. */
    public const RULES_OLD_KEY = 'lstr_spam_rules_old';

    /** The Blocked Emails tab of Settings > Spam Filtering, where the list and its form live. */
    private const EMAILS_TAB = '/admin/settings?tab=spam-emails#panel-blacklist';

    /** The Blocked Words and Links tab of Settings > Spam Filtering. */
    private const WORDS_TAB = '/admin/settings?tab=spam-words#panel-blacklist';

    public function __construct(private readonly Application $app) {}

    // -----------------------------------------------------------------------
    // GET /admin/blacklist
    // -----------------------------------------------------------------------

    /**
     * Redirects to the blacklist panel on the Settings page.
     *
     * There is no dedicated blacklist index — the list is rendered on the
     * Blocked Emails tab of the Settings page's Spam Filtering panel.
     */
    public function index(Request $request, array $params): Response
    {
        return Response::redirect($this->app->getBaseUrl() . self::EMAILS_TAB);
    }

    // -----------------------------------------------------------------------
    // POST /admin/blacklist/add
    // -----------------------------------------------------------------------

    /**
     * Adds a new entry to the blacklist.
     *
     * The pattern must be either a full email address or an @domain string.
     * Duplicate entries are caught by the database unique constraint and reported
     * as a flash error rather than a 500.
     */
    public function add(Request $request, array $params): Response
    {
        $baseUrl = $this->app->getBaseUrl();
        $session = $this->app->getSession();
        $pattern = strtolower(trim((string) $request->post('pattern', '')));
        $note    = trim((string) $request->post('note', ''));

        if ($pattern === '') {
            $session->set('lstr_flash_error', 'Pattern is required.');
            return Response::redirect($baseUrl . self::EMAILS_TAB);
        }

        // Basic format check: must be an email address or start with '@'
        if (!str_starts_with($pattern, '@') && !filter_var($pattern, FILTER_VALIDATE_EMAIL)) {
            $session->set('lstr_flash_error', 'Pattern must be a full email address (e.g. spam@example.com) or a domain starting with @ (e.g. @spam.com).');
            return Response::redirect($baseUrl . self::EMAILS_TAB);
        }

        $repo = new BlacklistRepo($this->app->getDatabase());

        try {
            $repo->insert($pattern, $note);
        } catch (\PDOException $e) {
            // Duplicate entry
            $session->set('lstr_flash_error', 'That pattern is already on the blacklist.');
            return Response::redirect($baseUrl . self::EMAILS_TAB);
        }

        $adminId = (int) $this->app->getSession()->get('lstr_admin_id');
        (new ActivityRepo($this->app->getDatabase()))->log(
            $adminId,
            'blacklist.add',
            "Added blacklist pattern: {$pattern}",
            $request->ip(),
        );

        $session->set('lstr_flash_success', "Pattern \"{$pattern}\" added to blacklist.");
        return Response::redirect($baseUrl . self::EMAILS_TAB);
    }

    // -----------------------------------------------------------------------
    // POST /admin/blacklist/{id}/delete
    // -----------------------------------------------------------------------

    /**
     * Removes a blacklist entry by its ID.
     *
     * Fetches the pattern before deleting so it can be included in the activity
     * log entry. Returns a 404-style flash error if the ID is not found.
     */
    public function delete(Request $request, array $params): Response
    {
        $baseUrl = $this->app->getBaseUrl();
        $session = $this->app->getSession();
        $id      = (int) ($params['id'] ?? 0);

        $repo  = new BlacklistRepo($this->app->getDatabase());
        $entry = null;

        // Fetch pattern for the activity log before deleting
        foreach ($repo->getAll() as $e) {
            if ($e['id'] === $id) {
                $entry = $e;
                break;
            }
        }

        if ($entry === null) {
            $session->set('lstr_flash_error', 'Blacklist entry not found.');
            return Response::redirect($baseUrl . self::EMAILS_TAB);
        }

        $repo->delete($id);

        $adminId = (int) $session->get('lstr_admin_id');
        (new ActivityRepo($this->app->getDatabase()))->log(
            $adminId,
            'blacklist.delete',
            "Removed blacklist pattern: {$entry['pattern']}",
            $request->ip(),
        );

        $session->set('lstr_flash_success', "Pattern removed from blacklist.");
        return Response::redirect($baseUrl . self::EMAILS_TAB);
    }

    // -----------------------------------------------------------------------
    // POST /admin/blacklist/rules
    // -----------------------------------------------------------------------

    /**
     * Saves the Blocked Words and Links card (FormTextRules): the blocked words, one
     * per line (up to MAX_BLOCKED_WORDS of MAX_BLOCKED_WORD_CHARS, and no more than
     * MAX_BLOCKED_WORDS_BYTES altogether, the size of the settings column), and the link
     * limit, a whole number from 0 to MAX_LINK_LIMIT or blank for no limit. A save that
     * breaks a rule saves nothing; what was typed and the
     * problem go in the session under RULES_OLD_KEY for the card to show again.
     * Both settings are written together, in one transaction.
     */
    public function saveRules(Request $request, array $params): Response
    {
        $back       = $this->app->getBaseUrl() . self::WORDS_TAB;
        $session    = $this->app->getSession();
        $wordsTyped = is_string($request->post('spam_blocked_words')) ? (string) $request->post('spam_blocked_words') : '';
        $limitTyped = is_string($request->post('spam_link_limit')) ? trim((string) $request->post('spam_link_limit')) : '';

        $words   = FormTextRules::parseBlockedWords($wordsTyped);
        $problem = null;
        if (count($words) > FormTextRules::MAX_BLOCKED_WORDS) {
            $problem = 'That is more than ' . FormTextRules::MAX_BLOCKED_WORDS . ' blocked words. Please remove some.';
        }
        foreach ($words as $word) {
            if ($problem === null && mb_strlen($word) > FormTextRules::MAX_BLOCKED_WORD_CHARS) {
                $problem = '"' . mb_substr($word, 0, 30) . '..." is too long. A blocked word or phrase can be up to '
                    . FormTextRules::MAX_BLOCKED_WORD_CHARS . ' characters.';
            }
        }
        // What's saved is the list one per line, which has to fit its database column.
        if ($problem === null && strlen(implode("\n", $words)) > FormTextRules::MAX_BLOCKED_WORDS_BYTES) {
            $problem = 'That list is too long to save all together. Please take some words out, or shorten the longest ones.';
        }
        if ($problem === null && $limitTyped !== '' && (preg_match('/^\d{1,3}$/', $limitTyped) !== 1 || (int) $limitTyped > FormTextRules::MAX_LINK_LIMIT)) {
            $problem = 'The link limit has to be a whole number from 0 to ' . FormTextRules::MAX_LINK_LIMIT . ', or blank for no limit.';
        }
        if ($problem !== null) {
            $session->set(self::RULES_OLD_KEY, ['words' => $wordsTyped, 'limit' => $limitTyped, 'error' => $problem]);
            return Response::redirect($back);
        }

        // Blank is saved as blank: no limit. Only a setting that was never saved means the default.
        $limit = $limitTyped === '' ? '' : (string) (int) $limitTyped;
        $db    = $this->app->getDatabase();
        $repo  = new SiteSettingsRepo($db);
        $db->beginTransaction();
        try {
            $repo->setStrict(FormTextRules::BLOCKED_WORDS_KEY, implode("\n", $words));
            $repo->setStrict(FormTextRules::LINK_LIMIT_KEY, $limit);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->pdo()->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        (new ActivityRepo($db))->log(
            (int) $session->get('lstr_admin_id'),
            'blacklist.rules',
            'Saved blocked words (' . count($words) . ') and the link limit (' . ($limit === '' ? 'none' : $limit) . ')',
            $request->ip(),
        );

        $session->set('lstr_flash_success', 'Blocked words and link limit saved.');
        return Response::redirect($back);
    }

    /**
     * What the Blocked Words and Links card shows: the saved words, one per line,
     * and the limit (2 when never saved, blank for no limit), or what was typed
     * into a refused save, with its problem. A refused save is shown once.
     *
     * The settings are read strictly: this card's save replaces them, so a read
     * that failed must not show an empty list someone could save over theirs.
     *
     * @return array{words: string, limit: string, error: ?string}
     */
    public function rulesData(): array
    {
        $session = $this->app->getSession();
        $old     = $session->get(self::RULES_OLD_KEY);
        $session->remove(self::RULES_OLD_KEY);
        if (is_array($old)) {
            return [
                'words' => is_string($old['words'] ?? null) ? $old['words'] : '',
                'limit' => is_string($old['limit'] ?? null) ? $old['limit'] : '',
                'error' => is_string($old['error'] ?? null) ? $old['error'] : null,
            ];
        }

        $repo  = new SiteSettingsRepo($this->app->getDatabase());
        $limit = FormTextRules::linkLimit($repo->getStrict(FormTextRules::LINK_LIMIT_KEY));

        return [
            'words' => implode("\n", FormTextRules::parseBlockedWords((string) $repo->getStrict(FormTextRules::BLOCKED_WORDS_KEY))),
            'limit' => $limit === null ? '' : (string) $limit,
            'error' => null,
        ];
    }
}
