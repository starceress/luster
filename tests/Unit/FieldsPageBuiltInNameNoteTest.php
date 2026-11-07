<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Models\AdditionalField;
use PHPUnit\Framework\TestCase;

/**
 * The Fields page tells the owner which token a field called name, url, country or added
 * uses, through the real template.
 */
final class FieldsPageBuiltInNameNoteTest extends TestCase
{
    /** @param AdditionalField[] $fields */
    private function render(array $fields): string
    {
        $base_url         = 'https://luster.test';
        $listing          = (object) ['id' => 3, 'title' => 'Moon'];
        $unsavable_fields = [];
        $success          = '';
        $error            = '';
        $csrf_token       = 'token';

        ob_start();
        try {
            include dirname(__DIR__, 2) . '/templates/admin/listings/fields/index.php';
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    public function testAFieldWithABuiltInsNameSaysWhichTokenItUses(): void
    {
        $html = $this->render([
            new AdditionalField('url', 'Their other site', 'text', false),
            new AdditionalField('added', 'When they found it', 'text', false),
        ]);

        self::assertStringContainsString('<code>{fan_field:url}</code>', $html);
        self::assertStringContainsString("<code>{fan_url}</code> is always the member&#039;s own website.", $html);
        self::assertStringContainsString('<code>{fan_field:added}</code>', $html);
        self::assertStringContainsString('<code>{fan_added}</code> is always the date the member joined.', $html);
    }

    public function testOtherFieldsGetNoNote(): void
    {
        $html = $this->render([
            new AdditionalField('fave', 'Fave', 'text', false),
            new AdditionalField('Name', 'Other capitals', 'text', false),
            new AdditionalField('email', 'An email field', 'text', false),
        ]);

        self::assertStringNotContainsString('fan_field:', $html);
        self::assertStringNotContainsString('In your member list template', $html);
    }
}
