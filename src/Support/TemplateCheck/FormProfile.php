<?php
/*
 Luster — https://luster.nu | https://github.com/starceress/luster
 Copyright (c) 2026 Star (https://dreamesque.net)

 What a form template's boxes send, and what the form reads back.
*/

declare(strict_types=1);

namespace Luster\Support\TemplateCheck;

/**
 * The form part of a form template's profile, written from the controller that reads
 * what the form sends: it reads the names its box tokens send, and no other.
 *
 * Luster puts its own <form> around a form template (FormTemplateRenderer::wrapForm()),
 * with the boxes whose names start with "_" (the security token, which form it is, the
 * time check), so a template only holds the boxes fans fill in. A box sends its name;
 * when two boxes share a name, PHP keeps only the last one's answer.
 */
final class FormProfile
{
    /**
     * Not disabled (a disabled box or button sends nothing), in a tag as
     * TagReader::written() puts it, where ' disabled="' is only ever that attribute.
     */
    private const ENABLED = '(?![^>]* disabled=")';

    /**
     * A hand-written button that sends the form: a <button> that isn't type="button"
     * or "reset" (a button's type is submit unless it's one of those), or an <input> of
     * type submit or image. Like every Need::$orHtml, it's matched against one tag as
     * TagReader::written() puts it.
     */
    public const SUBMIT_HTML = '/\A<(?:button(?=[ >])(?![^>]* type="(?i:button|reset)")'
        . '|input(?=[ >])(?=[^>]* type="(?i:submit|image)"))' . self::ENABLED . '/';

    /** The tags the form checks read. */
    public const ELEMENTS = ['form', 'fieldset', 'legend', 'input', 'select', 'textarea', 'button'];

    /**
     * @param array<string, string> $boxes    each box token as written => the name its box sends,
     *                                        such as '{field_name}' => 'name'
     * @param list<string>          $prefixes names starting with one of these are read too, such as
     *                                        'field_' for a listing's own fields on the Join form
     * @param list<string>          $also     names read that no token of this form sends on its own,
     *                                        such as 'field_fave' for one listing's own field
     * @param array<string, string> $draws    a token as written that draws boxes of its own => their
     *                                        HTML, as the page draws them, such as '{additional_fields}'
     *                                        => one listing's fields' boxes; two boxes of one name count
     *                                        there too
     */
    public function __construct(
        public readonly array $boxes,
        public readonly array $prefixes = [],
        public readonly array $also = [],
        public readonly array $draws = [],
    ) {}

    /**
     * A pattern for a hand-written box (<input>, <select> or <textarea>) that sends this
     * name: not a button (an <input> of type submit, button, reset or image sends its
     * name only as the button pressed), not a list (name="x[]", which sends the answers
     * as a list where the form reads one), and the name as written: PHP reads "Email"
     * and "email" as two names. Matched like SUBMIT_HTML.
     */
    public static function boxHtml(string $name): string
    {
        return '/\A<(?:input(?=[ >])(?![^>]* type="(?i:submit|button|reset|image)")|select(?=[ >])|textarea(?=[ >]))'
            . self::ENABLED . '[^>]* name="' . preg_quote(TagReader::escaped($name), '/') . '"/';
    }

    /**
     * Like boxHtml(), but a list (name="x[]") counts too: a checkbox group with more than
     * one choice sends its answers that way (FieldRenderer::checkboxGroup()), and the form
     * reads it either way (AdditionalField::answerFrom()).
     */
    public static function boxOrListHtml(string $name): string
    {
        return '/\A<(?:input(?=[ >])(?![^>]* type="(?i:submit|button|reset|image)")|select(?=[ >])|textarea(?=[ >]))'
            . self::ENABLED . '[^>]* name="' . preg_quote(TagReader::escaped($name), '/') . '(?:\[\])?"/';
    }

    /** Whether the form reads a box with this name (without any "[]"), or it's one of Luster's own. */
    public function reads(string $name): bool
    {
        if ($name === '' || str_starts_with($name, '_') || in_array($name, $this->boxes, true) || in_array($name, $this->also, true)) {
            return true;
        }
        foreach ($this->prefixes as $prefix) {
            if (str_starts_with($name, $prefix) && strlen($name) > strlen($prefix)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> every name the form reads by name, in order: the boxes', then $also */
    public function names(): array
    {
        return array_values(array_unique([...array_values($this->boxes), ...$this->also]));
    }

    /** The box token that sends this name (the full one, not the _input one), or null. */
    public function tokenFor(string $name): ?string
    {
        foreach ($this->boxes as $token => $sends) {
            if ($sends === $name && !str_ends_with($token, '_input}')) {
                return $token;
            }
        }
        return null;
    }
}
