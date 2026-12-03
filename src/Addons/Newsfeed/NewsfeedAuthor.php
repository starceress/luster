<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 The name a News Feed post goes under. Posts used to be saved under the
 posting admin's username, which is a sign-in name, not the name the owner
 shows on their site. A new post now takes the admin's display name, and a
 post saved under a username before shows that admin's name the same way.
*/

declare(strict_types=1);

namespace Luster\Addons\Newsfeed;

use Luster\Models\AdminUser;

/**
 * Picks the author name for News Feed posts, when they're saved and when they're shown.
 */
final class NewsfeedAuthor
{
    /**
     * The name a new post is saved under: the admin's display name, else the site's
     * Owner Name (General settings), else their username.
     */
    public static function forPoster(string $displayName, string $ownerName, string $username): string
    {
        foreach ([$displayName, $ownerName, $username] as $name) {
            if (trim($name) !== '') {
                return trim($name);
            }
        }

        return '';
    }

    /**
     * What a saved post shows as its author. One saved under an admin's username (every
     * post from before this) shows that admin's name as forPoster() picks it; anything
     * else shows as it was saved.
     *
     * @param AdminUser[] $admins every admin account (AdminUserRepo::getAll())
     */
    public static function shown(string $saved, array $admins, string $ownerName): string
    {
        if ($saved === '') {
            return '';
        }

        foreach ($admins as $admin) {
            if ($saved === $admin->username) {
                return self::forPoster((string) ($admin->displayName ?? ''), $ownerName, $admin->username);
            }
        }

        return $saved;
    }
}
