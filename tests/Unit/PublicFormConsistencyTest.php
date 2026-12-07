<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Repositories\SiteSettingsRepo;
use Luster\Tests\Unit\Support\RunsMemberAuthHarness;
use PHPUnit\Framework\TestCase;

/**
 * Every public form, and the admin previews that copy them, follow the same rules, so
 * no form says "Email Address" where the rest say "Email", and no dropdown or checkbox
 * misses the class that styles the others. Read from the source, so a new form that
 * breaks a rule fails here.
 */
final class PublicFormConsistencyTest extends TestCase
{
    use RunsMemberAuthHarness;

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * The files that describe public form fields: every embed, and the two controllers
     * whose template previews draw the same forms.
     *
     * @return list<string>
     */
    private static function descriptorFiles(): array
    {
        $files = glob(self::root() . '/public/embed/*.php') ?: [];
        $files[] = self::root() . '/src/Controllers/Admin/ListingController.php';
        $files[] = self::root() . '/src/Controllers/Admin/SettingsController.php';
        $files[] = self::root() . '/src/Controllers/Admin/EmbedCodesController.php';

        return $files;
    }

    /**
     * Every field description: [where, name, label, whether it's required, the line].
     *
     * @return list<array{string, string, string, string, string}>
     */
    private static function fields(): array
    {
        $fields = [];
        foreach (self::descriptorFiles() as $file) {
            foreach (file($file) ?: [] as $i => $line) {
                if (!str_contains($line, "'type' =>") || preg_match("/'label' *=> *'([^']*)'/", $line, $label) !== 1
                    || preg_match("/'name' *=> *'([a-z_]+)'/", $line, $name) !== 1) {
                    continue;
                }
                preg_match("/'required' *=> *([^,\\]]+)/", $line, $required);
                $fields[] = [basename($file) . ':' . ($i + 1), $name[1], $label[1], trim($required[1] ?? ''), $line];
            }
        }

        return $fields;
    }

    public function testThereAreFieldsToCheck(): void
    {
        self::assertGreaterThan(80, count(self::fields()));
    }

    public function testAnEmailBoxIsCalledEmail(): void
    {
        foreach (self::fields() as [$where, , $label]) {
            self::assertNotContains($label, ['Email Address', 'Your email address', 'Email address'], $where);
        }
    }

    public function testAnOptionalBoxSaysSoInItsLabelNotInAHint(): void
    {
        foreach (self::fields() as [$where, $name, $label, $required, $line]) {
            self::assertDoesNotMatchRegularExpression("/'hint' *=> *'Optional'/i", $line, $where);
            // An update step's "New ..." boxes are all left blank to keep what's there.
            if ($required === 'false' && in_array($name, ['url', 'submitter_url', 'message'], true) && !str_starts_with($label, 'New ')) {
                self::assertStringEndsWith('(optional)', $label, $where . ': ' . $name);
            }
        }
    }

    public function testAWebsiteBoxIsCalledWebsiteUrl(): void
    {
        foreach (self::fields() as [$where, $name, $label]) {
            if (in_array($name, ['url', 'submitter_url'], true)) {
                self::assertContains($label, ['Website URL', 'Website URL (optional)', 'New Website URL'], $where);
            }
        }
    }

    /**
     * Every public dropdown, and the ones the previews build by hand, has the class that
     * styles them all alike.
     */
    public function testEveryPublicDropdownLooksTheSame(): void
    {
        $files = [
            ...(glob(self::root() . '/public/embed/*.php') ?: []),
            ...(glob(self::root() . '/templates/default/*.php') ?: []),
            ...(glob(self::root() . '/templates/default/addons/*/*.php') ?: []),
            self::root() . '/src/Core/Countries.php',
            self::root() . '/src/Core/FieldRenderer.php',
            self::root() . '/src/Support/PublicCategoryPresenter.php',
        ];
        $found = 0;
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            // A tag being written, not "<select>" in a comment.
            preg_match_all('/<select[\s\'"]/', $source, $selects, PREG_OFFSET_CAPTURE);
            foreach ($selects[0] as [, $at]) {
                $found++;
                self::assertStringContainsString('fl-select', substr($source, $at, 300), basename($file) . ' at ' . $at);
            }
        }
        foreach (['ListingController.php', 'SettingsController.php'] as $controller) {
            $source = (string) file_get_contents(self::root() . '/src/Controllers/Admin/' . $controller);
            preg_match_all("/Html *= *'<select[^']*'/", $source, $previews);
            foreach ($previews[0] as $preview) {
                $found++;
                self::assertStringContainsString('class="fl-select"', $preview, $controller);
            }
        }
        self::assertGreaterThan(10, $found);
    }

    public function testEveryPublicCheckboxLooksTheSame(): void
    {
        $files = [
            ...(glob(self::root() . '/public/embed/*.php') ?: []),
            ...(glob(self::root() . '/templates/default/*.php') ?: []),
            ...(glob(self::root() . '/templates/default/addons/*/*.php') ?: []),
            self::root() . '/src/Core/FieldRenderer.php',
            self::root() . '/src/Addons/Rules/RulesGate.php',
            self::root() . '/src/Support/RulesBodyRenderer.php',
            self::root() . '/src/Controllers/Admin/EmbedCodesController.php',
        ];
        $found = 0;
        foreach ($files as $file) {
            preg_match_all('/<input\b[^>]*type="checkbox"[^>]*>/', (string) file_get_contents($file), $boxes);
            foreach ($boxes[0] as $box) {
                $found++;
                self::assertStringContainsString('fl-checkbox', $box, basename($file));
            }
        }
        self::assertGreaterThan(5, $found);
    }

    /**
     * The classes in the shared sub-heading rule (bold, the host page's h2 size), read
     * from the stylesheet itself.
     *
     * @return list<string>
     */
    private static function sharedSubHeadingClasses(): array
    {
        $css = (string) file_get_contents(self::root() . '/public/assets/css/default/style.css');
        self::assertSame(
            1,
            preg_match('/((?:\.[a-z0-9-]+,\s*)*\.[a-z0-9-]+)\s*\{\s*font-weight: bold;\s*margin: 0\.75em 0 0\.5em;\s*\}/', $css, $rule),
            'the shared sub-heading rule is in default/style.css',
        );
        preg_match_all('/\.([a-z0-9-]+)/', $rule[1], $classes);

        return $classes[1];
    }

    /**
     * Every heading a public page draws has a class: an embed's own heading is an h1
     * with fl-heading, and a sub-heading (h2, or h3 under one) has a class the shared
     * sub-heading rule styles, so the host page's own h2 rules can't make one look
     * different. The first heading is the h1 and no level is skipped going down.
     */
    public function testEveryPublicHeadingHasAClass(): void
    {
        // The built-in pages, read from their source (keyed by their path, since an
        // add-on's page can share a name with a listing's), and every default template
        // as the code gives it (the repositories also hold old defaults, word for word,
        // to recognise them in saved templates, so their source isn't read).
        $sources = [];
        foreach ([
            ...(glob(self::root() . '/public/embed/*.php') ?: []),
            ...(glob(self::root() . '/templates/default/*.php') ?: []),
            ...(glob(self::root() . '/templates/default/addons/*/*.php') ?: []),
        ] as $file) {
            $sources[substr($file, strlen(self::root()) + 1)] = (string) file_get_contents($file);
        }
        foreach (SiteSettingsRepo::collectiveDefaults() as $key => $template) {
            $sources['default ' . $key] = $template;
        }
        foreach ((new \ReflectionClass(\Luster\Repositories\ListingSettingsRepo::class))->getMethods(\ReflectionMethod::IS_STATIC) as $method) {
            if (str_starts_with($method->getName(), 'default') && $method->getNumberOfParameters() === 0) {
                $sources['ListingSettingsRepo::' . $method->getName()] = (string) $method->invoke(null);
            }
        }
        $sources['default rules body'] = \Luster\Support\RulesBodyRenderer::defaultBody();

        $shared = self::sharedSubHeadingClasses();
        self::assertContains('fl-code-group-label', $shared);

        $found = 0;
        foreach ($sources as $where => $source) {
            preg_match_all('/<h([1-6])\b[^>]*>/', $source, $headings, PREG_SET_ORDER);
            $previous = 0;
            foreach ($headings as [$tag, $level]) {
                $found++;
                $level = (int) $level;
                self::assertLessThanOrEqual($previous + 1, $level, $where . ': ' . $tag . ' (embeds start at h1 and skip no level)');
                $previous = $level;
                self::assertSame(1, preg_match('/class="([^"]*)"/', $tag, $class), $where . ': ' . $tag . ' has a class');
                $classes = preg_split('/\s+/', trim($class[1])) ?: [];
                if ($level === 1) {
                    self::assertContains('fl-heading', $classes, $where . ': ' . $tag);
                } else {
                    self::assertNotContains('fl-heading', $classes, $where . ': ' . $tag . ' (only the h1 is the page heading)');
                    self::assertNotSame([], array_intersect($classes, $shared), $where . ': ' . $tag . ' is styled by the shared sub-heading rule');
                }
            }
        }
        self::assertGreaterThan(60, $found);
    }

    public function testTheToggleLabelsHaveOneSpellingEach(): void
    {
        self::assertSame('Apply to Affiliate?', SiteSettingsRepo::AFFILIATE_APPLY_TOGGLE_LABEL);
        self::assertSame('Donate a Code?', SiteSettingsRepo::CODES_SUBMIT_TOGGLE_LABEL);

        foreach ([...self::descriptorFiles(), ...(glob(self::root() . '/templates/admin/*/*.php') ?: [])] as $file) {
            $source = (string) file_get_contents($file);
            self::assertStringNotContainsString('Apply to become an affiliate', $source, basename($file));
            self::assertDoesNotMatchRegularExpression('/Donate a code\?/', $source, basename($file));
        }
    }

    /**
     * Collective Update's second step says who it's for, like the KIM and listing Update
     * forms, with a way back to the email step for someone else.
     */
    public function testCollectiveUpdateSaysWhoItsForWithAWayBack(): void
    {
        $r = $this->runOne([
            'layout'  => 'owned',
            'members' => [['email' => 'a@x.test', 'password' => 'a-password-1', 'listing' => 1]],
            'steps'   => [
                ['do' => 'collective_token'],
                ['do' => 'embed', 'embed' => 'collective-update', 'collective_link' => true],
            ],
        ]);

        self::assertNull($r['error']);
        $html = (string) $r['embeds'][0]['html'];
        self::assertMatchesRegularExpression('#<p class="fl-form-intro">\s*Signed in as <strong>a@x\.test</strong>\.#', $html);
        self::assertSame(1, preg_match('#<a href="([^"]*)">Not you\?</a>#', $html, $link), 'a "Not you?" link');
        self::assertStringNotContainsString('_luster_cu_token', html_entity_decode($link[1]), 'it leaves the emailed link behind');
        self::assertStringContainsString('<h1 class="fl-heading">Update or Remove Information</h1>', $html);
    }
}
