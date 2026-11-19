<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Finds the saved emails that still use a password token, for the reminder on the
 Dashboard and the Emails page. It can't be dismissed, and goes away by itself
 once no saved email uses one.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Application;
use Luster\Repositories\EmailTemplateRepo;
use Luster\Repositories\ListingRepo;
use Luster\Repositories\ListingSettingsRepo;
use Luster\Repositories\SiteSettingsRepo;

/**
 * Looks at the subject and body of every saved template, including ones that are
 * turned off or that another template overrides, because any of those can come back
 * into use. The undo history is deliberately left out.
 *
 * The tokens themselves keep working. Nothing here stops an email from sending.
 *
 * The page calls this to show something, so a failed read just shows no reminder.
 * listingNames() and kindOf() raise their errors, because the controller uses those
 * to decide what it's allowed to change.
 */
final class EmailPasswordReminder
{
    public const TOKENS = ['{fan_password}', '{kim_password}'];

    /** The email really does send a password. Luster can suggest new words. */
    public const SENDS_PASSWORD = 'sends_password';
    /** This email has no password to put there. */
    public const NOTHING_TO_FILL = 'nothing_to_fill';
    /** Nothing ever reads this row, like the global copies of KIM emails Migration 83 left. */
    public const STALE = 'stale';

    private function __construct(private readonly Application $app) {}

    public static function for(Application $app): self
    {
        return new self($app);
    }

    public static function mentionsPassword(string $text): bool
    {
        foreach (self::TOKENS as $token) {
            if (str_contains($text, $token)) {
                return true;
            }
        }

        return false;
    }

    /** How many saved emails use a password token, for the Dashboard. */
    public function count(): int
    {
        return count($this->items());
    }

    /**
     * Every saved email that uses a password token: the ones Luster can help with
     * first, and the rows nothing reads last.
     *
     * @return list<array{listing_id: int, type: string, kind: string, where: string, fingerprint: string}>
     */
    public function items(): array
    {
        try {
            $rows = array_values(array_filter(
                $this->allRows(),
                static fn(object $row): bool => self::mentionsPassword($row->subject . $row->body),
            ));
            if ($rows === []) {
                return [];
            }

            $names = $this->listingNames();
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'listing_id'  => $row->listingId,
                    'type'        => $row->type,
                    'kind'        => (string) self::kindOf($row->listingId, $row->type, $row->subject . $row->body, $names),
                    'where'       => self::where($row->listingId, $names),
                    'fingerprint' => EmailTemplateChanges::fingerprint($row),
                ];
            }

            $order = [self::SENDS_PASSWORD => 0, self::NOTHING_TO_FILL => 1, self::STALE => 2];
            usort($items, static fn(array $a, array $b): int => [$order[$a['kind']], $a['where'], $a['type']] <=> [$order[$b['kind']], $b['where'], $b['type']]);

            return $items;
        } catch (\Throwable $e) {
            error_log('[Luster] Checking emails for password tokens failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Which of the three a saved email is, or null if it doesn't use a password token.
     *
     * @param array<int, string> $listingNames From listingNames().
     */
    public static function kindOf(int $listingId, string $type, string $text, array $listingNames): ?string
    {
        if (!self::mentionsPassword($text)) {
            return null;
        }
        if (self::isNeverRead($listingId, $type, $listingNames)) {
            return self::STALE;
        }

        $sendsIt = ($type === EmailTemplateRepo::TYPE_JOIN && str_contains($text, '{fan_password}'))
            || ($type === EmailTemplateRepo::TYPE_KIM_SIGNUP && str_contains($text, '{kim_password}'));

        return $sendsIt ? self::SENDS_PASSWORD : self::NOTHING_TO_FILL;
    }

    /**
     * The name Luster's own emails know this row by, or $type as it came when none of
     * them would find it. The database decides, not PHP: the column ignores capitals,
     * accents and trailing spaces, so a row called "Join" or "join " IS the Join email
     * to the code that sends it. Calling that row unknown would let its off switch be
     * deleted as a leftover. Raises its errors.
     */
    public function readerType(int $listingId, string $type): string
    {
        if (in_array($type, EmailTemplateRepo::TYPES, true)) {
            return $type;
        }

        $rowId = $this->rowIdFound($listingId, $type);
        if ($rowId === null) {
            return $type;
        }

        foreach (EmailTemplateRepo::TYPES as $known) {
            if ($this->rowIdFound($listingId, $known) === $rowId) {
                return $known;
            }
        }

        return $type;
    }

    /** Which row this name finds, asked the same way the code that sends emails asks. */
    private function rowIdFound(int $listingId, string $type): ?int
    {
        $stmt = $this->app->getDatabase()->prepare('SELECT id FROM lstr_email_templates WHERE fanlisting_id = :fid AND type = :type');
        $stmt->execute(['fid' => $listingId, 'type' => $type]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @param array<int, string> $listingNames */
    private static function isNeverRead(int $listingId, string $type, array $listingNames): bool
    {
        if (!in_array($type, EmailTemplateRepo::TYPES, true)) {
            return true;
        }
        if ($listingId === EmailTemplateRepo::COLLECTIVE_ID) {
            return !in_array($type, EmailTemplateRepo::COLLECTIVE_TYPES, true);
        }
        if ($listingId < 0 || in_array($type, EmailTemplateRepo::COLLECTIVE_ONLY_TYPES, true)) {
            return true;
        }

        return $listingId > 0 && !isset($listingNames[$listingId]);
    }

    /** @param array<int, string> $listingNames */
    public static function where(int $listingId, array $listingNames): string
    {
        return match (true) {
            $listingId === 0                              => 'Global',
            $listingId === EmailTemplateRepo::COLLECTIVE_ID => 'Collective',
            isset($listingNames[$listingId])              => $listingNames[$listingId],
            default                                       => 'A listing that no longer exists',
        };
    }

    /**
     * Listing ids and what they're called. Raises its errors.
     *
     * @return array<int, string>
     */
    public function listingNames(): array
    {
        $names = [];
        foreach ((new ListingRepo($this->app->getDatabase(), $this->app->getConfig()))->getAll() as $listing) {
            $names[$listing->id] = $listing->subject !== '' ? $listing->subject : $listing->title;
        }

        return $names;
    }

    /**
     * Where a fan who's just been approved has no way to set a password. These are
     * only notes, so on their own they don't bring up the reminder.
     *
     * @return list<array{kind: string, listing_id: int, type: string, where: string, has_page: bool, count: int}>
     */
    public function notes(): array
    {
        try {
            $db           = $this->app->getDatabase();
            $site         = new SiteSettingsRepo($db);
            $settings     = new ListingSettingsRepo($db);
            $names        = $this->listingNames();
            $hasKim       = $this->app->isAddonInstalled('Kim');
            $globalReset  = trim((string) ($site->getGlobalFormUrls()['global_form_url_reset'] ?? ''));
            $kimReset     = trim((string) $site->get('kim_url_reset'));
            $notes        = [];

            foreach ($this->allRows() as $row) {
                $isMemberEmail = $row->type === EmailTemplateRepo::TYPE_APPROVE && !self::isNeverRead($row->listingId, $row->type, $names);
                $isKimEmail    = $row->type === EmailTemplateRepo::TYPE_KIM_APPROVED && $row->listingId === EmailTemplateRepo::COLLECTIVE_ID && $hasKim;
                if ((!$isMemberEmail && !$isKimEmail) || !$row->enabled || trim($row->subject) === '') {
                    continue;
                }
                if (str_contains($row->subject . $row->body, '{reset_url}')) {
                    continue;
                }

                $hasPage = $isKimEmail ? $kimReset !== '' : $globalReset !== '';
                if ($isMemberEmail && $row->listingId > 0 && !$hasPage) {
                    $hasPage = trim((string) ($settings->getEmbedSettings($row->listingId)['form_url_reset'] ?? '')) !== '';
                }

                $notes[] = [
                    'kind'       => 'email_has_no_link',
                    'listing_id' => $row->listingId,
                    'type'       => $row->type,
                    'where'      => self::where($row->listingId, $names),
                    'has_page'   => $hasPage,
                    'count'      => 1,
                ];
            }

            if ($globalReset === '') {
                $missing = 0;
                foreach (array_keys($names) as $listingId) {
                    if (trim((string) ($settings->getEmbedSettings($listingId)['form_url_reset'] ?? '')) === '') {
                        $missing++;
                    }
                }
                if ($missing > 0) {
                    $notes[] = ['kind' => 'members_have_no_page', 'listing_id' => 0, 'type' => EmailTemplateRepo::TYPE_APPROVE, 'where' => 'Global', 'has_page' => false, 'count' => $missing];
                }
            }
            if ($hasKim && $kimReset === '') {
                $notes[] = ['kind' => 'kim_has_no_page', 'listing_id' => EmailTemplateRepo::COLLECTIVE_ID, 'type' => EmailTemplateRepo::TYPE_KIM_APPROVED, 'where' => 'Collective', 'has_page' => false, 'count' => 1];
            }

            return $notes;
        } catch (\Throwable $e) {
            error_log('[Luster] Checking approval emails for a password link failed: ' . $e->getMessage());
            return [];
        }
    }

    /** @return list<object{listingId: int, type: string, enabled: bool, subject: string, body: string}> */
    private function allRows(): array
    {
        $stmt = $this->app->getDatabase()->prepare('SELECT fanlisting_id, type, enabled, subject, body FROM lstr_email_templates');
        $stmt->execute();

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[] = (object) [
                'listingId' => (int) $row['fanlisting_id'],
                'type'      => $this->readerType((int) $row['fanlisting_id'], (string) $row['type']),
                'enabled'   => (bool) $row['enabled'],
                'subject'   => (string) $row['subject'],
                'body'      => (string) $row['body'],
            ];
        }

        return $rows;
    }
}
