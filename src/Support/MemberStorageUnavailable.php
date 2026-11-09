<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Thrown before anything is read or written, when a listing has no member table:
 none was ever set up (a blank name), or the one it names isn't in the database.
 Also holds what each kind of page says about it, so the wording lives in one place.
*/

declare(strict_types=1);

namespace Luster\Support;

use RuntimeException;

final class MemberStorageUnavailable extends RuntimeException
{
    /** The members and stats embeds, instead of the list. */
    public const MEMBERS_MESSAGE = "Member information for this listing isn't available right now.";

    public const JOIN_MESSAGE   = "This listing isn't accepting new members right now. Please try again later.";
    public const UPDATE_MESSAGE = "This listing isn't accepting membership updates right now. Please try again later.";
    public const RESET_MESSAGE  = "This listing can't reset passwords right now. Please try again later.";

    /** For an admin action when checking for the table itself failed. */
    public const CHECK_FAILED = "Couldn't check this listing's member table because of a database error. Nothing was changed.";

    /**
     * @param string $table The table's full name, or '' when none was ever set up.
     */
    public function __construct(public readonly string $table)
    {
        parent::__construct($table === ''
            ? 'This listing has no member table.'
            : "This listing's member table, {$table}, isn't in the database.");
    }

    /** What the admin pages say about a listing in this state, as plain text. */
    public static function describe(string $table): string
    {
        return $table === ''
            ? "This listing isn't ready for members yet, because Luster hasn't made the place to store them."
            : "This listing's member table, {$table}, isn't in the database, so its members can't be shown or changed.";
    }

    /** What a refused admin action says. */
    public static function refusal(string $table): string
    {
        return self::describe($table) . ' Nothing was changed.';
    }
}
