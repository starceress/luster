<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 One request claiming a turn by moving a setting from the value it read to a
 new one. Only one request can move it, so only one gets the turn. The
 scheduled checks' timers work this way, and so does Check Now.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Core\Database;

/**
 * Claims through lstr_site_settings.
 *
 * read() tells a missing row from one holding NULL, because a claim needs to know
 * which: an INSERT for no row, an UPDATE ... IS NULL for a NULL.
 */
final class SettingClaim
{
    /**
     * Moves $key from the value this request read ($seen) to $value, and says
     * whether this request did it. Only one request can: the others find the
     * setting already moved and leave the work alone.
     *
     * - A value: UPDATE ... WHERE the value is still the one read. One row changed
     *   means it's ours. $value must always be new (a later time, or a later version
     *   and time), so a change is never mistaken for none.
     * - A row holding NULL: the same, with IS NULL.
     * - No row: an INSERT. Only a duplicate key means someone else got there first;
     *   any other error is thrown.
     *
     * @param array{exists: bool, value: ?string} $seen
     */
    public static function take(Database $db, string $key, array $seen, string $value): bool
    {
        if ($seen['value'] === $value) {
            return false;
        }

        if (!$seen['exists']) {
            try {
                $db->prepare('INSERT INTO lstr_site_settings (setting_key, setting_value) VALUES (:key, :value)')
                    ->execute(['key' => $key, 'value' => $value]);
            } catch (\PDOException $e) {
                if (self::isDuplicateKey($e)) {
                    return false;
                }
                throw $e;
            }
            return true;
        }

        if ($seen['value'] === null) {
            $stmt = $db->prepare('UPDATE lstr_site_settings SET setting_value = :value WHERE setting_key = :key AND setting_value IS NULL');
            $stmt->execute(['value' => $value, 'key' => $key]);
        } else {
            $stmt = $db->prepare('UPDATE lstr_site_settings SET setting_value = :value WHERE setting_key = :key AND setting_value = :seen');
            $stmt->execute(['value' => $value, 'key' => $key, 'seen' => $seen['value']]);
        }

        return $stmt->rowCount() === 1;
    }

    /**
     * $key as it's saved right now. Throws when the read fails, so nothing is ever
     * claimed on a guess.
     *
     * @return array{exists: bool, value: ?string}
     */
    public static function read(Database $db, string $key): array
    {
        $stmt = $db->prepare('SELECT setting_value FROM lstr_site_settings WHERE setting_key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        if ($row === false) {
            return ['exists' => false, 'value' => null];
        }

        return ['exists' => true, 'value' => $row['setting_value'] === null ? null : (string) $row['setting_value']];
    }

    /** MySQL's duplicate key (1062), or SQLite's unique constraint for the tests. */
    public static function isDuplicateKey(\PDOException $e): bool
    {
        $info = $e->errorInfo;
        if (!is_array($info) || ($info[0] ?? null) !== '23000') {
            return false;
        }
        $code = (int) ($info[1] ?? 0);

        return $code === 1062 || ($code === 19 && str_contains((string) ($info[2] ?? ''), 'UNIQUE constraint failed'));
    }
}
