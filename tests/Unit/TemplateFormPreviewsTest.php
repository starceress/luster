<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Tests\Unit\Support\PlacementProbes;
use Luster\Tests\Unit\Support\RunsMemberSaveHarness;
use PHPUnit\Framework\TestCase;

/**
 * Each form template's admin Preview, against the form's profile (which TemplatePlacementTest
 * holds to the real page): every token the profile knows and every name it doesn't, drawn by
 * the Preview. Where the Preview and the page disagree, one of them is wrong, and which is the
 * owner's call: KNOWN lists every difference found, so a new one fails here.
 */
final class TemplateFormPreviewsTest extends TestCase
{
    use RunsMemberSaveHarness;

    /** Each form template => its Preview's type. */
    private const PREVIEWS = [
        'join_form_template'                       => 'join_form',
        'update_form_template'                     => 'update_form',
        'reset_form_template'                      => 'reset_form',
        'contact_form_template'                    => 'contact_form',
        'codes_submit_form_template'               => 'codes_submit_form',
        'affiliate_apply_form_template'            => 'affiliate_apply_form',
        'listing_default_join_form_template'       => 'join_form',
        'listing_default_update_form_template'     => 'update_form',
        'listing_default_reset_form_template'      => 'reset_form',
        'listing_default_contact_form_template'    => 'contact_form',
        'listing_default_codes_submit_form_template' => 'codes_submit_form',
        'listing_default_affiliate_apply_form_template' => 'affiliate_apply_form',
        'collective_contact_form_template'         => 'collective_contact_form',
        'collective_codes_submit_form_template'    => 'collective_codes_submit_form',
        'collective_affiliate_apply_form_template' => 'collective_affiliate_apply_form',
        'collective_adoption_form_template'        => 'collective_adopt_form',
        'kim_signup_form_template'                 => 'kim_signup_form',
        'kim_update_form_template'                 => 'kim_update_form',
        'kim_reset_form_template'                  => 'kim_reset_form',
        'collective_update_form_template'          => 'collective_update_form',
    ];

    /** Where a Preview and the page differ (found Dec 8, for Star), by template. */
    private const KNOWN = [
        'collective_affiliate_apply_form_template' => [
            '{listing_subject}: the Preview shows it as typed, the page fills it',
        ],
        'collective_codes_submit_form_template' => [
            '{listing_title}: the Preview fills it, the page shows it as typed',
            '{listing_url}: the Preview fills it, the page shows it as typed',
        ],
        'collective_contact_form_template' => [
            '{listing_subject}: the Preview shows it as typed, the page fills it',
        ],
        'listing_default_reset_form_template' => [
            '{field_new_password}: the Preview shows it as typed, the page fills it',
            '{field_new_password_confirm}: the Preview shows it as typed, the page fills it',
            '{field_email_input}: the Preview fills it, the page shows it as typed',
        ],
        'listing_default_update_form_template' => [
            '{field_new_name}: the Preview shows it as typed, the page fills it',
            '{field_new_email}: the Preview shows it as typed, the page fills it',
            '{field_new_url}: the Preview shows it as typed, the page fills it',
            '{field_new_country}: the Preview shows it as typed, the page fills it',
            '{additional_fields}: the Preview shows it as typed, the page fills it',
            '{field_password}: the Preview shows it as typed, the page fills it',
            '{field_password_confirm}: the Preview shows it as typed, the page fills it',
            '{field_remove}: the Preview shows it as typed, the page fills it',
            '{captcha_block}: the Preview shows it as typed, the page fills it',
            '{captcha_block_input}: the Preview shows it as typed, the page fills it',
            '{captcha_question}: the Preview shows it as typed, the page fills it',
            '{sign_out_url}: the Preview shows it as typed, the page fills it',
            '{field_email}: the Preview shows it as typed, the page fills it',
        ],
        'reset_form_template' => [
            'listing tab: {field_new_password}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_new_password_confirm}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_email_input}: the Preview fills it, the page shows it as typed',
        ],
        'update_form_template' => [
            'listing tab: {field_new_name}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_new_email}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_new_url}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_new_country}: the Preview shows it as typed, the page fills it',
            'listing tab: {additional_fields}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_password}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_password_confirm}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_remove}: the Preview shows it as typed, the page fills it',
            'listing tab: {captcha_block}: the Preview shows it as typed, the page fills it',
            'listing tab: {captcha_block_input}: the Preview shows it as typed, the page fills it',
            'listing tab: {captcha_question}: the Preview shows it as typed, the page fills it',
            'listing tab: {sign_out_url}: the Preview shows it as typed, the page fills it',
            'listing tab: {field_email}: the Preview shows it as typed, the page fills it',
        ],
    ];

    public function testEachFormsPreviewDrawsItLikeThePage(): void
    {
        $templates = [];
        $probes    = [];
        foreach (self::PREVIEWS as $key => $type) {
            $profile                = TemplateCatalog::profile($key);
            [$values, $conditions]  = PlacementProbes::names($profile);
            [$others, $otherIfs]    = PlacementProbes::others($profile);
            $probes[$key]           = [new PlacementProbes(), new PlacementProbes()];
            $known                  = $probes[$key][0]->all($values, $conditions);
            $unknown                = $probes[$key][1]->all($others, $otherIfs);
            // Each condition the page always settles one way, on its own.
            $fixed = 'x';
            foreach (array_keys($profile->fixed) as $name) {
                $fixed .= '«' . $name . '»{if_' . $name . '}on{/if_' . $name . '}«/' . $name . '»';
            }
            $templates[$key] = [$type, $known, $unknown, $fixed];
        }

        // A listing's own through listing 1's Templates tab; the Global ones through Global
        // Templates, and the collective's through Collective Templates.
        $isListings = static fn(string $key, string $type): bool => !str_starts_with($key, 'listing_default_')
            && !str_starts_with($type, 'collective_') && !str_starts_with($type, 'kim_');
        $drawn = [];
        foreach ([true, false] as $listing) {
            $list = [];
            foreach ($templates as $key => [$type, $known, $unknown, $fixed]) {
                if ($isListings($key, $type) === $listing) {
                    $list[] = [$key, $type, $known, $unknown, $fixed];
                }
            }
            $result = $this->runOne([
                'layout'    => 'owned',
                'action'    => 'template_previews',
                'listing'   => $listing,
                'templates' => array_merge(...array_map(static fn(array $row): array => [[$row[1], $row[2]], [$row[1], $row[3]], [$row[1], $row[4]]], $list)),
            ]);
            self::assertNull($result['error'] ?? null);
            foreach ($list as $i => [$key]) {
                $drawn[$key][$listing ? 'listing' : 'global'] = array_map(static fn(int $n): string => $result['display']['template:' . (3 * $i + $n)], [0, 1, 2]);
            }
        }

        $found = [];
        foreach ($drawn as $key => $ways) {
            $profile = TemplateCatalog::profile($key);
            foreach ($ways as $way => [$knownHtml, $unknownHtml, $fixedHtml]) {
                foreach ($profile->fixed as $name => $on) {
                    $shown = preg_match('/«' . $name . '»(.*?)«\/' . $name . '»/s', $fixedHtml, $m) === 1 ? $m[1] : null;
                    if ($shown !== ($on ? 'on' : '')) {
                        $found[$key][] = '{if_' . $name . '}: the Preview has it ' . match ($shown) {
                            'on'    => 'on',
                            ''      => 'off',
                            default => 'drawn some other way',
                        } . ', the page ' . ($on ? 'on' : 'off');
                    }
                }
                $compared = $probes[$key][0]->compare($profile, $templates[$key][1], [$knownHtml]);
                $filled   = $probes[$key][1]->filled([$unknownHtml]);
                $say      = static fn(string $line, string $what): string => preg_replace('/^#\d+ (\S+?)(?::.*)?$/s', '$1', $line) . ': ' . $what;
                foreach ($compared['disagree'] as $line) {
                    $found[$key][] = $say($line, str_contains($line, 'the renderer leaves it as typed')
                        ? 'the Preview shows it as typed, the page fills it'
                        : 'the Preview fills it, the page shows it as typed');
                }
                foreach ($filled['filled'] as $line) {
                    $found[$key][] = $say($line, 'the Preview fills it, the page shows it as typed');
                }
                foreach ([...$compared['unseen'], ...$filled['unseen']] as $line) {
                    $found[$key][] = $say($line, 'the Preview doesn\'t show it at all');
                }
                if (isset($found[$key])) {
                    $found[$key] = array_map(static fn(string $line): string => ($way === 'listing' ? 'listing tab: ' : '') . $line, $found[$key]);
                }
            }
        }
        ksort($found);

        self::assertSame(self::KNOWN, $found);
    }
}
