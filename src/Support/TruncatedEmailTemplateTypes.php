<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Puts right the email template rows that were saved under a cut-off name, once
 the type column is wide enough to hold the real one. Run by Migration 113.
*/

declare(strict_types=1);

namespace Luster\Support;

use Luster\Repositories\EmailTemplateRepo;
use PDO;

/**
 * collective_update_confirm is 25 characters and the column used to hold 20, so a
 * server that doesn't refuse long values stored collective_update_co, a row nothing
 * reads. Saving that template looked like it worked, and its text and off switch
 * never took effect. Giving the row its real name makes what the owner saved count.
 *
 * Where a row already has the real name, it's the one in use, so the cut-off row
 * is left alone and reported rather than guessed at.
 */
final class TruncatedEmailTemplateTypes
{
    public const TRUNCATED = 'collective_update_co';

    private function __construct() {}

    /**
     * The column has to be wider first, or the new name would be cut off again.
     *
     * @return array{renamed: int, left: int} Rows given their real name, and rows left alone.
     */
    public static function repair(PDO $pdo): array
    {
        $find = $pdo->prepare('SELECT fanlisting_id FROM `lstr_email_templates` WHERE `type` = :type');
        $find->execute(['type' => self::TRUNCATED]);
        $scopes = $find->fetchAll(PDO::FETCH_COLUMN);

        $hasFull = $pdo->prepare('SELECT COUNT(*) FROM `lstr_email_templates` WHERE fanlisting_id = :id AND `type` = :type');
        $rename  = $pdo->prepare('UPDATE `lstr_email_templates` SET `type` = :full WHERE fanlisting_id = :id AND `type` = :old');

        $result = ['renamed' => 0, 'left' => 0];
        foreach ($scopes as $scope) {
            $hasFull->execute(['id' => $scope, 'type' => EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM]);
            if ((int) $hasFull->fetchColumn() > 0) {
                $result['left']++;
                continue;
            }
            $rename->execute(['full' => EmailTemplateRepo::TYPE_COLLECTIVE_UPDATE_CONFIRM, 'id' => $scope, 'old' => self::TRUNCATED]);
            $result['renamed']++;
        }

        return $result;
    }
}
