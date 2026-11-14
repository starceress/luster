<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Tells Fanatically's untouched default templates apart from the owner's edits.
*/

declare(strict_types=1);

namespace Luster\Import;

/**
 * Whether a Fanatically template file is its stock text or the owner's edit.
 *
 * Three references can say so, checked in this order:
 *  1. the shipped default in the same ZIP (`admin/default-templates/...`), compared
 *     byte for byte;
 *  2. the ZIP's own `admin/default-templates/defaults.json`, the install's hash list;
 *  3. HASHES below, the stock files of Fanatically 1.2.3 (hashes only; Luster never
 *     ships Fanatically's files).
 *
 * The first two come from the owner's own install, so either can prove an edit. The
 * third only knows 1.2.3, so a file that doesn't match it may be another version's
 * stock: on its own it can prove a file unchanged, never changed. When references
 * disagree the file is 'disagree', which the preview handles like 'unknown' (Luster
 * can't tell): a hash list calling it stock while the shipped default differs, or
 * the shipped default matching while defaults.json differs (both uploaded copies
 * could have been edited). 1.2.3's two stale defaults.json hashes are ignored first.
 *
 * Keys are the defaults.json ones: `display/stats.php`, `email/join.txt`, `style.css`.
 */
final class FanaticallyStockTemplates
{
    /**
     * SHA-256 of every template Fanatically 1.2.3 ships. Its `templates/` and
     * `admin/default-templates/` copies are identical; `collective-affiliates.php`
     * and `collective-codes.php` only ship in `templates/`, and `defaults.json` has
     * no entry for `owned-listings-past.php`.
     *
     * @var array<string, string>
     */
    public const HASHES = [
        'display/adopt.php'                 => '0f97f50d30080f926671c4c1b953f794a8198a9960f643a0e5997a0967892a06',
        'display/affiliate-item.php'        => '76378bae90996f329a9561905a0bc9a94ef532a8c010a81a559975a136a029a8',
        'display/affiliates.php'            => 'adb5a9a29ff25b6458c5616b996d972696360f3b475069c78575a0ceb364f6b7',
        'display/codes.php'                 => 'cbaa711abf203188c3dec180e25ddab0aa13d5aa25d58d4943fe611710569b1a',
        'display/collective-affiliates.php' => 'f6492b9810ef37ee1d6d5b569d7ee7a77ef1deaf94a9da401ee428d0c66e59cc',
        'display/collective-codes.php'      => '779b5cf8ddbce927fa1f32a9599c1fe1a7cdac1fcf7beb6d0600c511fc4a5306',
        'display/collective-stats.php'      => '482860811a0ef9383c2e4b1d921a0f01332c193d7e41a2308ae81aa38d5af395',
        'display/delete.php'                => '3150e443b788e1637c33a3f27d8e3b0850a26a62ea420dcceaada1f5152b08d5',
        'display/head.php'                  => '6884b61cde10a561f87a42ce65ec5358d0d5349acc3e07f96554b679832ee28e',
        'display/join.php'                  => 'f79f850952351eee31b08cb318097fc2e06d51a36200a7aaac3d84031c95fe1e',
        'display/joined.php'                => '712efaaa5379502ff46530e114d246f93864f50d48208a778724a4b2d9b7ed0a',
        'display/kim-item.php'              => '3ea7243f1b7e6fd799995b014da6ce2ce79a562c535fe35a75f6a65650693ac0',
        'display/kim.php'                   => '4ea22e619ef843ca4f7b70f35d5e24a69eca355bfbfc712b67d8bc2426983c5d',
        'display/lostpass.php'              => 'e9d1c2fb1af3efa1ac54e889f3ff7f0e68a819d6e4227e909661af6e1d852460',
        'display/members.php'               => '6a73b3096e48a85c7f435eb91b3330d91f15cbfb67b24c9dfa93e483f6477896',
        'display/owned-listing-item.php'    => '1916922dcea5382bde810b2b9640c799642d486d59b968181ac380f4b65a9b76',
        'display/owned-listings-past.php'   => 'eb41b5524cdcb7bc6c8990fc52d9ef732db85718863fad4725de01e03dddc5d7',
        'display/owned-listings.php'        => '6555893fe78f2bc6cf1536844665b36593e74a8772bb7062d4ac89b21758863d',
        'display/rules.php'                 => '40a67e202eddd3e48d603b6c5b599fe4f8b83c49c4599d4a9ba9b748c1f1fd1d',
        'display/stats.php'                 => '8eaf6814ee909587b195dad927a51b0c76fd2f7dacb7f178bcabc2886c29eaf8',
        'display/update.php'                => '7aafea2acfa5eefc53a76532fcd05d4fd9c3281e75de3faf17781aaf44d2565c',
        'display/wishlist-item.php'         => '66fb73385b50e7cd50a7ce057b9bcb7e50a459bf5de829883484e52f3a795970',
        'display/wishlist.php'              => 'c3b226a852c663edc2a2219275a101e07cfa7c440f5f6906d70303fa76d8c805',
        'email/admin-member-update.txt'     => '02b0bd34de283a9ecdb62fc76d6808c47139671c16bf40b63a575dc30bbeeedb',
        'email/admin-new-affiliate.txt'     => 'a9d5457c43476c5cdc0668ddaa501ea818ece4c12d7d18b2d761445444e75520',
        'email/admin-new-code-donation.txt' => '9dc9608ab9cfc609ce3dd0cd03ea0fee5f1eb7952d5495c1e4cff27861ec349d',
        'email/admin-new-member.txt'        => '9448718a35c5d8139a377c470b359fe25ab4def1646c1b707aa6089f8df09dcb',
        'email/admin-overdue-listings.txt'  => 'd7b017770423527cfe78197d8608a68cd1e01d0fdcdb8c04335144beb47bce94',
        'email/affiliate-approved.txt'      => 'e1d072cee263a6b34a2e864a823d00cdea89a89249198cdb80a1760bcec1d0ea',
        'email/approved.txt'                => 'b445bb55f04a760938897a855d8f69f518f387d5a05e97f255032f58ac310baf',
        'email/donor-code-approved.txt'     => '2bc10cecc6c849309950c53b8b66fea4e971964bbf3a1bb3befa00f70899e96c',
        'email/join.txt'                    => '492dbe35f21cc224fb2a8229884da5b9c77060d35fe05c098d0c55cb55fb457e',
        'email/kim-approved.txt'            => 'd9f8744c7f41228bfa042ddf7daaf11bb4095e79519d485c5cb13d7b076b5caf',
        'email/kim-suggestion.txt'          => '240d81136c0e6786919f239ad5c622c43d2585b71ab290bb756b0904f25e9110',
        'email/lostpassword.txt'            => '6fb61eb87b74d42355b70499e00bee05e4af44b2b4ac241e381115ffcfa710dc',
        'email/removal.txt'                 => '73705898c5ed8eec45b67525542dd0e53d50dfbabf1274d1aba13dc6d90f4cc8',
        'email/reset-password.txt'          => '3fa92cd8f49ba7456aa7ae9b18eda4d16bd3e95da8809e904fecf663f0a114f3',
        'email/update-approved.txt'         => 'fee1daa307b089049de8ef198ba45b86d35e1fa1bc4acb5b79f049d558d6eccc',
        'email/update-pending.txt'          => 'dfcd8e30be0fbb7416205875b71178d768d5b974518e84fa75558fe00c99af44',
        'email/update.txt'                  => 'bae845634c235ac59550a9457a31abb0a135dd8ba77a4be3c2a293aa3c8f8785',
        'style.css'                         => '5c532e366f5c18f51102281902e22535537877a2e81709bad8b09647b1f6ccde',
    ];

    /**
     * Hashes 1.2.3's own defaults.json gives for two files it ships with different
     * text. They describe no file Fanatically 1.2.3 has, so they're ignored: without
     * this, every untouched copy of these two would read as "references disagree".
     *
     * @var array<string, string>
     */
    public const STALE_DEFAULTS_JSON = [
        'display/owned-listing-item.php' => '75d76fff36b8b8f7519143d15b885067df23dfb97a025d22e8d6dc1289abb08b',
        'display/owned-listings.php'     => '0db84026367e2c91ebb92cf0d91a4f8a03467edc28d25df3a6170ce332ff4712',
    ];

    public const UNCHANGED = 'unchanged';
    public const CHANGED   = 'changed';
    public const UNKNOWN   = 'unknown';
    public const DISAGREE  = 'disagree';

    public const IN_ZIP_DEFAULT = 'in_zip_default';
    public const DEFAULTS_JSON  = 'defaults_json';
    public const LUSTER_LIST    = 'luster_list';

    /**
     * Not a reference but a fact: no Fanatically version ships this file (a
     * `collective-<name>` variant other than affiliates and codes), so it's the
     * owner's own. ZipTemplateReader sets it; state() never returns it.
     */
    public const NOT_SHIPPED = 'not_shipped';

    /**
     * Decides one file's state.
     *
     * 'reference' is what decided it (null for 'unknown'); for 'disagree' it's the
     * reference that called the file stock, and 'conflict' the one that didn't.
     *
     * @param string  $key           defaults.json key, e.g. 'display/stats.php'
     * @param string  $sha256        the file's own hash
     * @param ?string $inZipDefault  hash of the shipped default in the same ZIP, if read
     * @param ?string $defaultsJson  the ZIP's defaults.json hash for $key, if any
     * @return array{state: string, reference: ?string, conflict: ?string}
     */
    public static function state(string $key, string $sha256, ?string $inZipDefault, ?string $defaultsJson): array
    {
        if ($defaultsJson !== null && (self::STALE_DEFAULTS_JSON[$key] ?? null) === $defaultsJson) {
            $defaultsJson = null;
        }
        $listed = self::HASHES[$key] ?? null;

        $matchesJson   = $defaultsJson !== null && hash_equals($defaultsJson, $sha256);
        $matchesListed = $listed !== null && hash_equals($listed, $sha256);

        if ($inZipDefault !== null) {
            if (hash_equals($inZipDefault, $sha256)) {
                // Two uploaded copies agreeing doesn't prove neither was edited: the
                // shipped default could have been changed too. defaults.json saying
                // otherwise keeps it "can't tell" (its two stale hashes are already gone).
                return $defaultsJson !== null && !$matchesJson
                    ? self::result(self::DISAGREE, self::IN_ZIP_DEFAULT, self::DEFAULTS_JSON)
                    : self::result(self::UNCHANGED, self::IN_ZIP_DEFAULT);
            }
            if ($matchesJson || $matchesListed) {
                return self::result(self::DISAGREE, $matchesJson ? self::DEFAULTS_JSON : self::LUSTER_LIST, self::IN_ZIP_DEFAULT);
            }

            return self::result(self::CHANGED, self::IN_ZIP_DEFAULT);
        }

        if ($defaultsJson !== null) {
            if ($matchesJson) {
                return self::result(self::UNCHANGED, self::DEFAULTS_JSON);
            }
            if ($matchesListed) {
                return self::result(self::DISAGREE, self::LUSTER_LIST, self::DEFAULTS_JSON);
            }

            return self::result(self::CHANGED, self::DEFAULTS_JSON);
        }

        return $matchesListed
            ? self::result(self::UNCHANGED, self::LUSTER_LIST)
            : self::result(self::UNKNOWN, null);
    }

    /** @return array{state: string, reference: ?string, conflict: ?string} */
    private static function result(string $state, ?string $reference, ?string $conflict = null): array
    {
        return ['state' => $state, 'reference' => $reference, 'conflict' => $conflict];
    }
}
