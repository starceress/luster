<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateChecker;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every token an admin token card offers ($tok('textarea', '{token}') and $ltok(...) in
 * templates/admin) is one the checker knows for that textarea: a card token it calls
 * unknown means the profile or the card is wrong. And every card textarea has a profile,
 * but for the ones later units add.
 */
final class TemplateTokenCardsCheckTest extends TestCase
{
    /** Card textareas without a profile yet: the forms. */
    private const WAITING = [
        'affiliate_apply_form_template', 'codes_submit_form_template', 'collective_adoption_form_template',
        'collective_affiliate_apply_form_template', 'collective_codes_submit_form_template', 'collective_contact_form_template',
        'collective_update_form_template', 'contact_form_template', 'join_form_template', 'kim_reset_form_template',
        'kim_signup_form_template', 'kim_update_form_template', 'listing_default_affiliate_apply_form_template',
        'listing_default_codes_submit_form_template', 'listing_default_contact_form_template',
        'listing_default_join_form_template', 'listing_default_reset_form_template', 'listing_default_update_form_template',
        'reset_form_template', 'update_form_template',
    ];

    public function testEveryCardTokenIsKnownWhereItsOffered(): void
    {
        $unknown = [];
        foreach (self::cards() as $textarea => $tokens) {
            $profile = TemplateCatalog::profile($textarea);
            if ($profile === null) {
                continue;
            }
            foreach ($tokens as $token => $file) {
                // {fan_FIELDNAME} stands for a listing's own fields, which only a listing's check knows.
                if (str_contains($token, 'FIELDNAME')) {
                    continue;
                }
                foreach (TemplateChecker::checkProfile($profile, $token) as $finding) {
                    if ($finding->code === 'unknown_token' || $finding->code === 'unknown_block') {
                        $unknown[] = "{$textarea}: {$token} ({$file})";
                    }
                }
            }
        }

        self::assertSame([], $unknown);
    }

    public function testEveryCardTextareaHasAProfile(): void
    {
        $missing = array_keys(array_filter(self::cards(), static fn(string $textarea): bool => TemplateCatalog::profile($textarea) === null, ARRAY_FILTER_USE_KEY));
        sort($missing);

        self::assertSame(self::WAITING, $missing);
    }

    /**
     * The card tokens of every admin template, by textarea.
     *
     * @return array<string, array<string, string>> textarea => [token => file it's offered in]
     */
    private static function cards(): array
    {
        $root  = dirname(__DIR__, 2) . '/templates/admin';
        $cards = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                static fn(mixed $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT], true),
            ));
            foreach ($tokens as $i => $t) {
                if (!is_array($t) || $t[0] !== T_VARIABLE || !in_array($t[1], ['$tok', '$ltok'], true) || ($tokens[$i + 1] ?? null) !== '(') {
                    continue;
                }
                $textarea = self::literal($tokens[$i + 2] ?? null);
                $token    = self::literal($tokens[$i + 4] ?? null);
                self::assertNotNull($textarea, 'a card call names its textarea as a plain string in ' . $file->getFilename());
                self::assertNotNull($token, 'a card call gives its token as a plain string in ' . $file->getFilename());
                $cards[$textarea][$token] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
        self::assertNotSame([], $cards, 'cards found');
        return $cards;
    }

    /** A single-quoted PHP string's value, or null for anything else. */
    private static function literal(mixed $token): ?string
    {
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || !str_starts_with($token[1], "'")) {
            return null;
        }
        return strtr(substr($token[1], 1, -1), ['\\\\' => '\\', "\\'" => "'"]);
    }
}
