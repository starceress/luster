<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What an import reads, in words, for the Preview and the wizard's step 5: the old
 database as it is now, or something uploaded at a time, which is a copy from then.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Plan E: the page names what an import would read, "the live database at <host kind>"
 * or "the SQL file you uploaded at <time>". A host is named by kind only (this server,
 * Luster's database server, another server), never by its address, and nothing here
 * names a path or a login.
 *
 * Anything uploaded is a copy from when it was made, so it can't have what changed on
 * the old site since. That's fine for trying again after fixing something, and wrong for
 * the last import before switching over (G.9), so a copy always comes with a note saying
 * to start again from Import Data with a fresh one.
 */
final class WhatItReads
{
    /** The old database itself, over a connection. */
    public const LIVE = 'live';

    /** The old tables in Luster's own database. */
    public const SAME_DATABASE = 'same_database';

    /** An uploaded SQL file, loaded into Luster's database as it was uploaded. */
    public const SQL_FILE = 'sql_file';

    /** BellaBuffs' members files, uploaded. */
    public const FILES = 'files';

    /** BellaBuffs' folder on this server. */
    public const FOLDER = 'folder';

    /** Where a live database is: by kind only. */
    public const THIS_SERVER    = 'this_server';
    public const LUSTERS_SERVER = 'lusters_server';
    public const ANOTHER_SERVER = 'another_server';

    /**
     * What an import reads, in words: the sentence for "Reads", and the note that goes
     * with a copy ('' when nothing read is a copy). Plain text: the page escapes it.
     *
     * @param array{kind: string, where: ?string, uploaded: ?int, zip: bool, zip_at: ?int} $reads
     *        where: a live database's kind of host; uploaded: when the SQL file or the
     *        BellaBuffs files were uploaded (null when Luster can't say); zip: whether a
     *        picture ZIP is read too, and zip_at when it was uploaded
     * @return array{reads: string, note: string}
     */
    public static function describe(array $reads, string $dateFormat, string $timeFormat): array
    {
        $when = static fn(?int $at): string => $at === null ? '' : ' on ' . date($dateFormat, $at) . ' at ' . date($timeFormat, $at);

        $what = match ($reads['kind']) {
            self::LIVE => 'the old database as it is now, ' . match ($reads['where']) {
                self::THIS_SERVER    => 'on this server',
                self::LUSTERS_SERVER => 'on Luster\'s database server',
                default              => 'on another server',
            },
            self::SAME_DATABASE => 'the old tables in Luster\'s own database, as they are now',
            self::SQL_FILE      => 'the SQL file you uploaded' . $when($reads['uploaded']),
            self::FILES         => 'the BellaBuffs files you uploaded' . $when($reads['uploaded']),
            self::FOLDER        => 'your BellaBuffs folder on this server, as it is now',
            default             => 'the old data',
        };
        if ($reads['zip']) {
            $what .= ', and the picture ZIP you uploaded' . $when($reads['zip_at']);
        }

        $note = match ($reads['kind']) {
            self::SQL_FILE => 'An uploaded file is a copy from when it was exported: it doesn\'t have anything that changed on the old site since. For the last import before you switch over, start again from Import Data with a fresh export, or connect to the old database live.',
            self::FILES    => 'Uploaded files are a copy from when you downloaded them: they don\'t have anything that changed on the old site since. For the last import before you switch over, start again from Import Data with fresh copies, or read the BellaBuffs folder on this server.',
            default        => '',
        };
        if ($reads['zip']) {
            $note .= ($note === '' ? 'The picture ZIP is a copy from when you made it' : ' The picture ZIP is a copy too')
                . ': if any picture changed on the old site since, upload a new one.';
        }

        return ['reads' => $what, 'note' => $note];
    }
}
