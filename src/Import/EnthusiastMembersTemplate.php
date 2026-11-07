<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 Turns the extra-field tokens in an Enthusiast member list template into Luster's,
 for one listing, once its fields are known. That way $$fan_name$$ (the fan's
 name) and a field that happens to be called "name" don't end up as the same
 token, and a token uses the same spelling as the field Luster kept.
*/

declare(strict_types=1);

namespace Luster\Import;

use Luster\Models\AdditionalField;

/**
 * Runs after the built-in tokens ($$fan_name$$, $$fan_url$$...) have been translated, so
 * every $$fan_...$$ left is meant to be a field or is something Luster doesn't know.
 *
 * How a field's token is written depends on the layout. Real Enthusiast (the bare layout)
 * writes $$fan_fave$$. The enth_ layout writes $$fan_additional_fave$$, after its column.
 * Each layout's own form is tried first, then the other one, so a template written either
 * way finds its field. A token with a built-in's name and no prefix is the member's own,
 * never a field: built-ins win.
 */
final class EnthusiastMembersTemplate
{
    private const PREFIX = 'additional_';

    private function __construct() {}

    /**
     * @param list<string> $fieldNames The listing's fields, spelled as Luster keeps them.
     * @return array{template: string, usesFields: bool} usesFields is true when at
     *         least one token turned out to be one of those fields, {fan_email}
     *         included when the listing has a field called exactly "email".
     */
    public static function translateFieldTokens(string $template, string $schema, array $fieldNames): array
    {
        $byLower = [];
        foreach ($fieldNames as $name) {
            $byLower[strtolower($name)] ??= $name;
        }

        $enth       = $schema === 'enthusiast_enth';
        $usesFields = false;

        $translated = preg_replace_callback(
            '/\$\$fan_([a-zA-Z0-9_]+)\$\$/',
            static function (array $match) use ($byLower, $enth, &$usesFields): string {
                $written  = $match[1];
                $stripped = str_starts_with($written, self::PREFIX) ? substr($written, strlen(self::PREFIX)) : '';

                // The member's own, whatever fields the listing has.
                $plain = in_array(strtolower($written), AdditionalField::BUILT_IN_TOKEN_NAMES, true) ? '' : $written;

                foreach ($enth ? [$stripped, $plain] : [$plain, $stripped] as $candidate) {
                    $field = $candidate === '' ? null : ($byLower[strtolower($candidate)] ?? null);
                    if ($field !== null) {
                        $usesFields = true;
                        return '{fan_' . AdditionalField::tokenKey($field) . '}';
                    }
                }

                // Not a field this listing has, so it shows as text, as it would have in
                // Enthusiast. This is the token it always became, except that
                // $$fan_additional_name$$ was only ever meant for a field, so it can't
                // turn into the member's {fan_name}.
                return $stripped !== ''
                    ? '{fan_' . AdditionalField::tokenKey($stripped) . '}'
                    : '{fan_' . $written . '}';
            },
            $template,
        );

        $translated ??= $template;

        // A field called exactly "email" owns {fan_email} (MembersTemplateRenderer), and the
        // built-in table has already turned $$fan_email$$ into that token, so it never
        // reaches the step above. It still shows that field's answer, so it counts.
        if (in_array('email', $fieldNames, true) && str_contains($translated, '{fan_email}')) {
            $usesFields = true;
        }

        return ['template' => $translated, 'usesFields' => $usesFields];
    }
}
