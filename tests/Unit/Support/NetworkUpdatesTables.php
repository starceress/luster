<?php

declare(strict_types=1);

namespace Luster\Tests\Unit\Support;

use Luster\Core\Database;

/**
 * The network update tables (Migration 120) and lstr_site_settings on SQLite, for
 * the Wishlist Watcher's tests. Same columns and unique keys as the MySQL ones.
 */
final class NetworkUpdatesTables
{
    public const DDL = <<<'SQL'
        CREATE TABLE lstr_site_settings (
            setting_key VARCHAR(100) NOT NULL PRIMARY KEY,
            setting_value TEXT NULL
        );
        CREATE TABLE lstr_network_update_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            network VARCHAR(8) NOT NULL,
            post_id INTEGER NOT NULL,
            title VARCHAR(500) NOT NULL DEFAULT '',
            url VARCHAR(500) NOT NULL DEFAULT '',
            categories TEXT NULL,
            published_at INTEGER NOT NULL,
            first_read_at INTEGER NOT NULL,
            last_read_at INTEGER NOT NULL,
            read_hash CHAR(64) NOT NULL,
            UNIQUE (network, post_id)
        );
        CREATE TABLE lstr_network_update_mentions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_ref INTEGER NOT NULL,
            status VARCHAR(16) NOT NULL,
            subject VARCHAR(500) NOT NULL DEFAULT '',
            subject_norm VARCHAR(500) NOT NULL DEFAULT '',
            subject_hash CHAR(64) NOT NULL,
            link_url VARCHAR(1000) NOT NULL DEFAULT '',
            link_norm VARCHAR(1000) NOT NULL DEFAULT '',
            link_hash VARCHAR(64) NOT NULL DEFAULT '',
            group_label VARCHAR(255) NOT NULL DEFAULT '',
            group_norm VARCHAR(255) NOT NULL DEFAULT '',
            section VARCHAR(500) NOT NULL DEFAULT '',
            deadline DATE NULL,
            mention_key CHAR(64) NOT NULL,
            identity_key CHAR(64) NOT NULL,
            withdrawn_at INTEGER NULL,
            UNIQUE (post_ref, mention_key)
        );
        SQL;

    public static function make(): Database
    {
        return SqliteDatabase::make(self::DDL);
    }
}
