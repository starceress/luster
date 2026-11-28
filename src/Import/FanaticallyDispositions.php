<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What happens to each kind of Fanatically data in an import: kept as it was,
 changed on the way (and how), left for the owner to do, or left out on purpose
 (and why). One list, so every Fanatically report and every page that shows it
 says the same thing.
*/

declare(strict_types=1);

namespace Luster\Import;

final class FanaticallyDispositions
{
    public const KEPT     = 'kept';
    public const CHANGED  = 'changed';
    public const YOURS    = 'yours';
    public const LEFT_OUT = 'left_out';

    /** How each state reads as a heading. */
    public const STATE_LABELS = [
        self::KEPT     => 'Kept as it was',
        self::CHANGED  => 'Changed on the way',
        self::YOURS    => 'Left for you to do',
        self::LEFT_OUT => 'Left out on purpose',
    ];

    /**
     * Every kind of Fanatically data, in the order the import handles it. A saved
     * report keeps a copy of this list as it was when the import ran, so an old
     * report keeps saying what that import did.
     *
     * @return list<array{kind:string,state:string,how:string}>
     */
    public static function all(): array
    {
        return [
            ['kind' => 'Categories', 'state' => self::CHANGED,
             'how'  => "Official TFL and TAFL categories are matched to Luster's own. Sub-categories are flattened to one level."],
            ['kind' => 'Listings', 'state' => self::CHANGED,
             'how'  => 'Title, subject, address, opened date, description, last-updated date and approved-by network come over. '
                 . 'A blank subject becomes the title, which is what Fanatically showed. Closed and Adopted Out listings are '
                 . 'Closed and Adopted Out in Luster. Pending listings, and listings with no address, come over as inactive. '
                 . "Approved-by 'afl' becomes TAFL."],
            ['kind' => 'Custom fields', 'state' => self::CHANGED,
             'how'  => 'Each listing keeps its fields. A name Luster keeps for itself, or one that clashes, gets _2 on the end, '
                 . 'and a leading additional_ is dropped. The names stay the same on every later import.'],
            ['kind' => 'Previous owners', 'state' => self::KEPT,
             'how'  => "Names and links. A link Luster can't use is left out."],
            ['kind' => 'FansFansFans IDs', 'state' => self::KEPT,
             'how'  => "Each listing's ID is kept with it, as a link."],
            ['kind' => 'Members', 'state' => self::KEPT,
             'how'  => 'Name, email address, website, country, join date, approval and custom field answers. Passwords come '
                 . 'over as they are, so members sign in as before; one with no password uses Lost Password first. A member '
                 . "with no email address isn't imported (the report lists them)."],
            ['kind' => 'Queued member updates', 'state' => self::CHANGED,
             'how'  => "They go into Luster's Pending Updates queue for you to approve. A new password in a request is left "
                 . "out, and a request that only changes a password isn't imported."],
            ['kind' => 'Affiliates', 'state' => self::KEPT,
             'how'  => "Name, address and button, on the listings they're on, or on the collective."],
            ['kind' => 'Codes', 'state' => self::KEPT,
             'how'  => 'Each code with its size, donor and picture. Collective codes stay collective codes.'],
            ['kind' => 'Joined listings', 'state' => self::KEPT,
             'how'  => 'Each one with its categories, approved or waiting as it was.'],
            ['kind' => 'Wishlist', 'state' => self::KEPT,
             'how'  => 'Each wish, in the Wishlist add-on (installed if needed).'],
            ['kind' => 'KIM', 'state' => self::CHANGED,
             'how'  => 'Each sign-up on its listing, approved, waiting or as Fanatically had it (your KIM status choice). '
                 . "Sign-ups with no listing aren't imported. KIM passwords don't come over, so people set a new one "
                 . "through KIM's reset page."],
            ['kind' => 'Adoption applications', 'state' => self::CHANGED,
             'how'  => 'They come over as pending applications, in the Adoption add-on (installed if needed).'],
            ['kind' => 'Site settings', 'state' => self::KEPT,
             'how'  => 'When you tick them: the collective name, owner name, owner email and items per page. No other '
                 . 'setting comes over.'],
            ['kind' => 'Pictures', 'state' => self::KEPT,
             'how'  => 'Listing, affiliate, joined, wishlist and code pictures, copied from a ZIP, the server path or the '
                 . "web address. The report lists any that couldn't be copied, and why."],
            ['kind' => 'Templates', 'state' => self::YOURS,
             'how'  => 'Display and email templates come over in a step of their own: Import Fanatically Templates, with '
                 . 'a ZIP of your Fanatically folder.'],
            ['kind' => 'Old pages', 'state' => self::YOURS,
             'how'  => 'Your old include pages keep working once the bridge files are in place (the Fanatically Bridge page).'],
            ['kind' => 'Admin accounts', 'state' => self::LEFT_OUT,
             'how'  => "Fanatically's admin login and its password. Your Luster admin account is your own."],
            ['kind' => 'Sign-ins and links', 'state' => self::LEFT_OUT,
             'how'  => 'Login sessions, password reset links and remembered devices: nobody stays signed in, and old '
                 . 'links stop working.'],
            ['kind' => 'Secrets', 'state' => self::LEFT_OUT,
             'how'  => "Fanatically's member secret, its API key and its email (SMTP) settings. Luster has its own, in Settings."],
            ['kind' => "Fanatically's own switches", 'state' => self::LEFT_OUT,
             'how'  => 'Its bridge and import settings, which only mean something inside Fanatically.'],
        ];
    }
}
