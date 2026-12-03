<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Static list of world countries used by public join and update forms. Provides
 a sorted array of country names and an HTML <select> builder. The list is
 intentionally hardcoded rather than pulled from the database so it remains
 available even when the DB is unreachable.
*/

declare(strict_types=1);

namespace Luster\Core;

/**
 * Static country list and HTML select builder for public join/update forms.
 *
 * The list is hardcoded rather than database-driven so it is available even
 * when the database is unreachable and requires no migration to update.
 */
final class Countries
{
    /**
     * The parts of the United Kingdom that Enthusiast's country list had on their own
     * (it had no "United Kingdom"). Luster's list has only "United Kingdom", so these
     * are saved as that: imports change them as they copy members (canonical()), and
     * Migration 121 changed the ones already saved.
     */
    public const UK_PARTS = ['England', 'Scotland', 'Wales', 'Northern Ireland'];

    /**
     * $country as Luster saves it: one of UK_PARTS, in any capitals and with any
     * spacing, becomes "United Kingdom". Anything else comes back as it was given.
     */
    public static function canonical(string $country): string
    {
        $key = strtolower((string) preg_replace('/\s+/', ' ', trim($country)));
        foreach (self::UK_PARTS as $part) {
            if ($key === strtolower($part)) {
                return 'United Kingdom';
            }
        }

        return $country;
    }

    /**
     * Returns an alphabetically sorted list of country names.
     *
     * @return string[]
     */
    public static function list(): array
    {
        return [
            'Afghanistan',
            'Albania',
            'Algeria',
            'Andorra',
            'Angola',
            'Antigua and Barbuda',
            'Argentina',
            'Armenia',
            'Australia',
            'Austria',
            'Azerbaijan',
            'Bahamas',
            'Bahrain',
            'Bangladesh',
            'Barbados',
            'Belarus',
            'Belgium',
            'Belize',
            'Benin',
            'Bhutan',
            'Bolivia',
            'Bosnia and Herzegovina',
            'Botswana',
            'Brazil',
            'Brunei',
            'Bulgaria',
            'Burkina Faso',
            'Burundi',
            'Cabo Verde',
            'Cambodia',
            'Cameroon',
            'Canada',
            'Central African Republic',
            'Chad',
            'Chile',
            'China',
            'Colombia',
            'Comoros',
            'Congo (Democratic Republic)',
            'Congo (Republic)',
            'Costa Rica',
            'Croatia',
            'Cuba',
            'Cyprus',
            'Czech Republic',
            'Denmark',
            'Djibouti',
            'Dominica',
            'Dominican Republic',
            'Ecuador',
            'Egypt',
            'El Salvador',
            'Equatorial Guinea',
            'Eritrea',
            'Estonia',
            'Eswatini',
            'Ethiopia',
            'Fiji',
            'Finland',
            'France',
            'Gabon',
            'Gambia',
            'Georgia',
            'Germany',
            'Ghana',
            'Greece',
            'Grenada',
            'Guatemala',
            'Guinea',
            'Guinea-Bissau',
            'Guyana',
            'Haiti',
            'Honduras',
            'Hungary',
            'Iceland',
            'India',
            'Indonesia',
            'Iran',
            'Iraq',
            'Ireland',
            'Israel',
            'Italy',
            'Jamaica',
            'Japan',
            'Jordan',
            'Kazakhstan',
            'Kenya',
            'Kiribati',
            'Kosovo',
            'Kuwait',
            'Kyrgyzstan',
            'Laos',
            'Latvia',
            'Lebanon',
            'Lesotho',
            'Liberia',
            'Libya',
            'Liechtenstein',
            'Lithuania',
            'Luxembourg',
            'Madagascar',
            'Malawi',
            'Malaysia',
            'Maldives',
            'Mali',
            'Malta',
            'Marshall Islands',
            'Mauritania',
            'Mauritius',
            'Mexico',
            'Micronesia',
            'Moldova',
            'Monaco',
            'Mongolia',
            'Montenegro',
            'Morocco',
            'Mozambique',
            'Myanmar',
            'Namibia',
            'Nauru',
            'Nepal',
            'Netherlands',
            'New Zealand',
            'Nicaragua',
            'Niger',
            'Nigeria',
            'North Korea',
            'North Macedonia',
            'Norway',
            'Oman',
            'Pakistan',
            'Palau',
            'Palestine',
            'Panama',
            'Papua New Guinea',
            'Paraguay',
            'Peru',
            'Philippines',
            'Poland',
            'Portugal',
            'Qatar',
            'Romania',
            'Russia',
            'Rwanda',
            'Saint Kitts and Nevis',
            'Saint Lucia',
            'Saint Vincent and the Grenadines',
            'Samoa',
            'San Marino',
            'Sao Tome and Principe',
            'Saudi Arabia',
            'Senegal',
            'Serbia',
            'Seychelles',
            'Sierra Leone',
            'Singapore',
            'Slovakia',
            'Slovenia',
            'Solomon Islands',
            'Somalia',
            'South Africa',
            'South Korea',
            'South Sudan',
            'Spain',
            'Sri Lanka',
            'Sudan',
            'Suriname',
            'Sweden',
            'Switzerland',
            'Syria',
            'Taiwan',
            'Tajikistan',
            'Tanzania',
            'Thailand',
            'Timor-Leste',
            'Togo',
            'Tonga',
            'Trinidad and Tobago',
            'Tunisia',
            'Turkey',
            'Turkmenistan',
            'Tuvalu',
            'Uganda',
            'Ukraine',
            'United Arab Emirates',
            'United Kingdom',
            'United States',
            'Uruguay',
            'Uzbekistan',
            'Vanuatu',
            'Vatican City',
            'Venezuela',
            'Vietnam',
            'Yemen',
            'Zambia',
            'Zimbabwe',
        ];
    }

    /**
     * Builds a <select> element pre-populated with all country names.
     *
     * A saved country that isn't on the list (an older spelling such as "UK", or
     * one an import brought in) is kept as a choice of its own and picked. Without
     * it nothing was picked, the browser showed the first country, and saving the
     * form changed the member's country to Afghanistan.
     *
     * @param string $selected  Currently selected country name (for pre-selecting on edit/repopulate).
     * @param string $id        The HTML id attribute. Defaults to 'country'.
     * @param string $name      The form field name. Defaults to 'country'.
     * @param string $keepLabel When set, the first choice is this text with an empty
     *                          value that can be sent, picked while $selected is ''
     *                          (for "keep each membership's own country" on a form
     *                          that changes several at once). When '', the first
     *                          choice is the "Select a Country" prompt, which can't
     *                          be sent.
     */
    public static function buildSelect(
        string $selected = '',
        string $id = 'country',
        string $name = 'country',
        string $keepLabel = '',
    ): string {
        $e = static fn(string $v): string =>
            htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html  = '<select class="fl-select" id="' . $e($id) . '" name="' . $e($name) . '">';
        $html .= $keepLabel !== ''
            ? '<option value=""' . ($selected === '' ? ' selected' : '') . '>' . $e($keepLabel) . '</option>'
            : '<option value="" disabled' . ($selected === '' ? ' selected' : '') . '>&mdash; Select a Country &mdash;</option>';

        if ($selected !== '' && !in_array($selected, self::list(), true)) {
            $html .= '<option value="' . $e($selected) . '" selected>' . $e($selected) . '</option>';
        }

        foreach (self::list() as $country) {
            $sel   = ($country === $selected) ? ' selected' : '';
            $html .= '<option value="' . $e($country) . '"' . $sel . '>' . $e($country) . '</option>';
        }

        $html .= '</select>';

        return $html;
    }
}
