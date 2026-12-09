<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Models\AdditionalField;
use Luster\Models\Affiliate;
use Luster\Models\Member;
use Luster\Support\AffiliateRowRenderer;
use Luster\Support\MembersTemplateRenderer;
use Luster\Support\TemplateCheck\CheckContext;
use Luster\Support\TemplateCheck\CheckReport;
use Luster\Support\TemplateCheck\Finding;
use Luster\Support\TemplateCheck\TemplateCatalog;
use Luster\Support\TemplateCheck\TemplateChecker;
use Luster\Support\TemplateCheck\TemplateCheck;
use Luster\Support\TemplateCheck\TemplateSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The check of one template box (TemplateCheck::run()): an empty box is checked as what
 * fans get instead, findings the saved text didn't have are marked new, and Members and
 * Join are checked with the listing's own fields.
 */
final class TemplateCheckRunTest extends TestCase
{
    /** The tokens a Join form can't do without, so a test sees only what it's about. */
    private const JOIN = "{field_name}\n{field_email}\n{captcha_block}\n{submit_button}";

    // ---------------------------------------------------------------------
    // An empty box
    // ---------------------------------------------------------------------

    public function testABoxWithTextIsCheckedAsItIs(): void
    {
        $report = TemplateCheck::run('stats_template', '<p>{stat_aproved}</p>', self::listing(), '<p>{stat_aproved}</p>');

        self::assertSame(Finding::IN_BOX, $report->source);
        self::assertSame('', $report->note);
        self::assertSame(['unknown_token'], self::codes($report));
        self::assertSame(3, $report->findings[0]->start, 'a finding in the box can be shown there');
    }

    public function testAListingsEmptyBoxIsCheckedAsTheGlobalTemplate(): void
    {
        $global = "<p>Stats</p>\n<p>{stat_aproved}</p>";
        $report = TemplateCheck::run('stats_template', " \n\t", self::listing(['stats_template' => $global]), null);

        self::assertSame(Finding::IN_GLOBAL, $report->source);
        self::assertSame('This box is empty, so this listing uses the Global template. This checks that one.', $report->note);
        self::assertSame(['unknown_token'], self::codes($report));

        $finding = $report->findings[0]->toArray();
        self::assertSame(Finding::IN_GLOBAL, $finding['source']);
        self::assertNull($finding['start'], 'the Global text is not in the box, so there is nothing to show there');
        self::assertNull($finding['length']);
        self::assertSame(2, $finding['line'], 'where it is in the Global template stays');
        self::assertStringContainsString('{stat_aproved}', $finding['quote']);
    }

    public function testAGlobalTemplateOfOnlySpacesHandsOnToo(): void
    {
        $report = TemplateCheck::run('members_template', '', self::listing(['members_template' => "  \n"]), null);

        self::assertNull($report->source);
        self::assertSame([], $report->findings);
        self::assertSame(
            'This box and the Global one are empty, so this listing\'s page uses Luster\'s own layout. There\'s no template to check.',
            $report->note,
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: CheckContext, 2: ?string, 3: string}>
     */
    public static function lastResorts(): iterable
    {
        $listing    = self::listing();
        $global     = CheckContext::forGlobal();
        $collective = CheckContext::forCollective();

        yield 'listing, built-in' => ['stats_template', $listing, Finding::IN_BUILT_IN,
            'This box and the Global one are empty, so this listing uses Luster\'s built-in template. This checks that one.'];
        yield 'listing, layout' => ['join_form_template', $listing, null,
            'This box and the Global one are empty, so this listing\'s page uses Luster\'s own layout. There\'s no template to check.'];
        yield 'listing, messages' => ['success_template', $listing, null,
            'This box and the Global one are empty, so this listing\'s forms show Luster\'s own messages. There\'s no template to check.'];
        yield 'Global, built-in' => ['listing_default_stats_template', $global, Finding::IN_BUILT_IN,
            'This box is empty, so listings without their own template use Luster\'s built-in one. This checks that one.'];
        yield 'Global, layout' => ['listing_default_members_template', $global, null,
            'This box is empty, so listings without their own template use Luster\'s own layout. There\'s no template to check.'];
        yield 'Global, messages' => ['listing_default_success_template', $global, null,
            'This box is empty, so listings without their own messages show Luster\'s own. There\'s no template to check.'];
        yield 'collective, built-in' => ['joined_template', $collective, Finding::IN_BUILT_IN,
            'This box is empty, so the page uses Luster\'s built-in template. This checks that one.'];
        yield 'collective, layout' => ['collective_codes_template', $collective, null,
            'This box is empty, so the page uses Luster\'s own layout. There\'s no template to check.'];
        yield 'collective, messages' => ['collective_success_template', $collective, null,
            'This box is empty, so each form shows Luster\'s own message. There\'s no template to check.'];
    }

    #[DataProvider('lastResorts')]
    public function testAnEmptyBoxWithNothingToHandOnToSaysWhatFansGet(string $key, CheckContext $context, ?string $source, string $note): void
    {
        $report = TemplateCheck::run($key, "\n", $context, null);

        self::assertSame($source, $report->source);
        self::assertSame($note, $report->note);
        if ($source === null) {
            self::assertSame([], $report->findings);
        }
    }

    public function testLustersOwnTemplatesCheckClean(): void
    {
        $checked = 0;
        foreach (TemplateCatalog::keys() as $key) {
            if (TemplateSources::builtIn($key) === null) {
                continue;
            }
            $context = match (true) {
                TemplateSources::isListingKey($key) => self::listing(),
                TemplateSources::isGlobalKey($key)  => CheckContext::forGlobal(),
                default                             => CheckContext::forCollective(),
            };
            $report = TemplateCheck::run($key, '', $context, null);
            self::assertSame(Finding::IN_BUILT_IN, $report->source, $key);
            self::assertSame([], array_map(static fn(Finding $f): string => $f->message, $report->findings), $key);
            $checked++;
        }
        self::assertSame(12, $checked, 'Statistics (a listing\'s and Global), the seven Owned and Joined templates, the grouped KIM list and the collective Adoption and Update forms');
    }

    public function testJoinRulesHandOnTheWayTheCallerSays(): void
    {
        $withGlobal = TemplateCheck::run('rules_body', ' ', self::listing(['rules_body' => '<p>Be {nice}</p>']), null);
        self::assertSame(Finding::IN_GLOBAL, $withGlobal->source);
        self::assertSame('This box is empty, so this listing shows the Global Join Rules. This checks those.', $withGlobal->note);
        self::assertSame(['unknown_token'], self::codes($withGlobal));

        // The listing doesn't show the Global rules (ActiveRules), so the caller passes none.
        $without = TemplateCheck::run('rules_body', '', self::listing(['rules_body' => null]), null);
        self::assertNull($without->source);
        self::assertSame('This box is empty, so this listing shows no Join Rules. There\'s nothing to check.', $without->note);

        $global = TemplateCheck::run('rules_body', '', CheckContext::forGlobal(), null);
        self::assertNull($global->source);
        self::assertSame('This box is empty, so no listing gets the Global Join Rules. There\'s nothing to check.', $global->note);
    }

    /**
     * @return iterable<string, array{0: string, 1: CheckContext}>
     */
    public static function boxesOfOtherPages(): iterable
    {
        yield 'a listing\'s own on Global Templates'      => ['members_template', CheckContext::forGlobal()];
        yield 'a Global one on a listing\'s Templates tab' => ['listing_default_members_template', self::listing()];
        yield 'a collective one on a listing\'s tab'      => ['owned_template', self::listing()];
        yield 'a listing\'s own on Collective Templates'  => ['stats_template', CheckContext::forCollective()];
        yield 'Join Rules on Collective Templates'        => ['rules_body', CheckContext::forCollective()];
        yield 'a key no template has'                     => ['no_such_template', self::listing()];
    }

    #[DataProvider('boxesOfOtherPages')]
    public function testABoxFromAnotherPageIsRefused(string $key, CheckContext $context): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TemplateCheck::run($key, 'x', $context, null);
    }

    // ---------------------------------------------------------------------
    // New since saved
    // ---------------------------------------------------------------------

    public function testEveryFindingIsNewWhenNothingWasSaved(): void
    {
        self::assertSame([true], self::news(TemplateCheck::run('stats_template', '{stat_aproved}', self::listing(), null)));
    }

    public function testNothingIsNewInTheSavedText(): void
    {
        $text = "<p>{stat_aproved}</p>\r\n";
        self::assertSame([false], self::news(TemplateCheck::run('stats_template', $text, self::listing(), $text)));
        // Line endings the browser changed are the same text.
        self::assertSame([false], self::news(TemplateCheck::run('stats_template', $text, self::listing(), "<p>{stat_aproved}</p>\n")));
    }

    public function testMovingAFindingDoesNotMakeItNew(): void
    {
        $report = TemplateCheck::run('stats_template', "{stat_aproved}\n<p>Stats</p>", self::listing(), "<p>Stats</p>\n{stat_aproved}");

        self::assertSame([false], self::news($report));
    }

    public function testASecondCopyOfAFindingIsNew(): void
    {
        $report = TemplateCheck::run('stats_template', '{stat_aproved} and {stat_aproved}', self::listing(), '{stat_aproved}');

        self::assertSame(['unknown_token', 'unknown_token'], self::codes($report));
        self::assertSame(1, count(array_filter(self::news($report))));
    }

    public function testEmptyingABoxMarksOnlyWhatTheGlobalTemplateAdds(): void
    {
        $context = self::listing(['stats_template' => '{stat_aproved} {stat_pendng}']);
        $report  = TemplateCheck::run('stats_template', '', $context, '{stat_aproved}');

        self::assertSame(Finding::IN_GLOBAL, $report->source);
        $new = [];
        foreach ($report->findings as $finding) {
            $new[$finding->text] = $finding->new;
        }
        self::assertSame(['{stat_aproved}' => false, '{stat_pendng}' => true], $new);
    }

    public function testAnEmptyBoxThatStaysEmptyHasNothingNew(): void
    {
        $context = self::listing(['stats_template' => '{stat_aproved}']);

        self::assertSame([false], self::news(TemplateCheck::run('stats_template', ' ', $context, null)));
        self::assertSame([false], self::news(TemplateCheck::run('stats_template', '', $context, "\n")));
    }

    // ---------------------------------------------------------------------
    // Members and a listing's own fields
    // ---------------------------------------------------------------------

    public function testMembersOnAListingFillItsOwnFields(): void
    {
        $context = self::listing([], [self::field('fave'), self::field('url'), self::field('email')]);
        $text    = '{each_member}{fan_name} {fan_fave} {if_fan_fave}[{fan_fave}]{/if_fan_fave}{if_no_fan_fave}-{/if_no_fan_fave}'
            . ' {fan_field:url} {if_fan_field:url}*{/if_fan_field:url} {fan_email}{/each_member}';

        self::assertSame([], self::messages(TemplateCheck::run('members_template', $text, $context, $text)));
    }

    public function testAMistypedFieldIsToldItsName(): void
    {
        $report = TemplateCheck::run('members_template', '{each_member}{fan_fav}{/each_member}', self::listing([], [self::field('fave')]), null);

        self::assertSame(['unknown_token'], self::codes($report));
        self::assertSame('Did you mean {fan_fave}?', $report->findings[0]->suggestion);
    }

    public function testAFieldTheListingDoesNotHaveIsNotFilled(): void
    {
        $report = TemplateCheck::run('members_template', '{each_member}{fan_color}{/each_member}', self::listing([], [self::field('fave')]), null);

        self::assertSame(['unknown_token'], self::codes($report));
    }

    public function testFanEmailIsOnlyBlankWithoutAFieldCalledEmail(): void
    {
        $text = '{each_member}{fan_name} {fan_email}{/each_member}';

        $without = TemplateCheck::run('members_template', $text, self::listing([], [self::field('fave')]), null);
        self::assertSame(['token_tip'], self::codes($without));
        self::assertStringContainsString('{fan_email}', $without->findings[0]->message);

        self::assertSame([], self::codes(TemplateCheck::run('members_template', $text, self::listing([], [self::field('email')]), null)));
    }

    public function testAFieldCalledNameHasOneAnswerForBothItsBlocks(): void
    {
        foreach (['name', 'added'] as $name) {
            $context = self::listing([], [self::field($name)]);
            // {if_fan_name} and {if_fan_field:name} come out the same way, so the <span> opens and closes together.
            $same = "{each_member}{if_fan_{$name}}<span>{/if_fan_{$name}}Hi{if_fan_field:{$name}}</span>{/if_fan_field:{$name}}{/each_member}";
            self::assertSame([], self::codes(TemplateCheck::run('members_template', $same, $context, null)), $name);

            $opposite = "{each_member}{if_fan_{$name}}<span>{/if_fan_{$name}}Hi{if_no_fan_field:{$name}}</span>{/if_no_fan_field:{$name}}{/each_member}";
            self::assertSame(['html_left_open', 'html_extra_close'], self::codes(TemplateCheck::run('members_template', $opposite, $context, null)), $name);

            // Inside the other one's opposite, it never shows, and nor does a token in it.
            $never = "{each_member}{if_fan_{$name}}{if_no_fan_field:{$name}}{fan_nope}{/if_no_fan_field:{$name}}{/if_fan_{$name}}x{/each_member}";
            self::assertSame(['never_shown'], self::codes(TemplateCheck::run('members_template', $never, $context, null)), $name);
        }

        // A field called url has {if_fan_field:url}; {if_fan_url} is the member's own website.
        $url = '{each_member}{if_fan_url}<span>{/if_fan_url}Hi{if_fan_field:url}</span>{/if_fan_field:url}{/each_member}';
        self::assertSame(['html_left_open', 'html_extra_close'], self::codes(TemplateCheck::run('members_template', $url, self::listing([], [self::field('url')]), null)));
    }

    public function testAFieldsTwoNamesOpenAndCloseACommentTogether(): void
    {
        $context = self::listing([], [self::field('name')]);
        foreach ([['fan_name', 'fan_field:name'], ['fan_field:name', 'fan_name']] as [$first, $second]) {
            // Both come out the same way: "<!--{typo}-->" or just "-->", so {typo} never shows.
            $same = "{each_member}{if_{$first}}<!--{/if_{$first}}{if_{$second}}{typo}{/if_{$second}}-->{/each_member}";
            self::assertNotContains('unknown_token', self::codes(TemplateCheck::run('members_template', $same, $context, null)), $first);
            foreach (['Real Name', ''] as $name) {
                self::assertStringNotContainsString('{typo}', self::outsideComments(self::rendered($same, $name)), "{$first}, name '{$name}'");
            }
        }

        // The other one's opposite is on when this one is off: then {typo} shows.
        $opposite = '{each_member}{if_fan_name}<!--{/if_fan_name}{if_no_fan_field:name}{typo}{/if_no_fan_field:name}-->{/each_member}';
        self::assertContains('unknown_token', self::codes(TemplateCheck::run('members_template', $opposite, $context, null)));
        self::assertStringContainsString('{typo}', self::outsideComments(self::rendered($opposite, '')));

        // An unpaired tag of the other side goes with its tags when the field is empty, and is
        // in the comment when it isn't: "-->" or "<!--{/if_no_fan_field:name}-->".
        $dropped = [
            '{each_member}{if_fan_name}<!--{/if_fan_name}{/if_no_fan_field:name}-->{/each_member}',
            '{each_member}{if_fan_name}<!--{/if_fan_name}{if_no_fan_field:name}-->{/each_member}',
            '{each_member}{if_fan_field:name}<!--{/if_fan_field:name}{/if_no_fan_name}-->{/each_member}',
            '{each_member}{if_fan_field:name}<!--{/if_fan_field:name}{if_no_fan_name}-->{/each_member}',
        ];
        foreach ($dropped as $template) {
            self::assertSame(['comment_split'], self::codes(TemplateCheck::run('members_template', $template, $context, null)), $template);
            foreach (['Real Name', ''] as $answer) {
                self::assertStringNotContainsString('{', self::outsideComments(self::rendered($template, $answer)), "{$template}, '{$answer}'");
            }
        }

        // One of this side stays when its blocks go, so it shows once the field is empty.
        $left = [
            '{each_member}{if_fan_name}<!--{/if_fan_name}{/if_fan_field:name}-->{/each_member}' => 'stray_close',
            '{each_member}{if_fan_name}<!--{/if_fan_name}{/if_fan_name}-->{/each_member}'       => 'stray_close',
            '{each_member}{if_fan_name}<!--{/if_fan_name}{if_fan_name}-->{/each_member}'        => 'unclosed',
        ];
        foreach ($left as $template => $code) {
            self::assertSame([$code, 'comment_split'], self::codes(TemplateCheck::run('members_template', $template, $context, null)), $template);
            self::assertStringContainsString('{', self::outsideComments(self::rendered($template, '')), $template);
            self::assertStringNotContainsString('{', self::outsideComments(self::rendered($template, 'Real Name')), $template);
        }
    }

    public function testTheRenderedHelperFillsTheFieldBothWays(): void
    {
        $template = '{each_member}{if_fan_name}FILLED{/if_fan_name}{if_no_fan_name}EMPTY{/if_no_fan_name}{/each_member}';
        $filled   = self::rendered($template, 'Real Name');
        $empty    = self::rendered($template, '');
        self::assertStringContainsString('FILLED', $filled);
        self::assertStringNotContainsString('EMPTY', $filled);
        self::assertStringContainsString('EMPTY', $empty);
        self::assertStringNotContainsString('FILLED', $empty);
    }

    public function testALoopsTagLeftInACommentShowsWhenTheListIsEmpty(): void
    {
        // With nothing to list, the block takes its <!-- with it and the tag after it stays:
        // "{/each_affiliate}-->". With an affiliate, the row's "<!--" hides it.
        $left = [
            '{each_affiliate}<!--{/each_affiliate}{/each_affiliate}-->' => 'stray_close',
            '{each_affiliate}<!--{/each_affiliate}{each_affiliate}-->'  => 'unclosed',
        ];
        foreach ($left as $template => $code) {
            self::assertSame([$code, 'comment_split'], self::codes(TemplateCheck::run('affiliates_section_template', $template, self::listing(), null)), $template);
            self::assertStringContainsString('{', self::outsideComments(self::affiliates($template, [])), $template);
            self::assertStringNotContainsString('{', self::outsideComments(self::affiliates($template, [self::affiliate(null)])), $template);
        }
    }

    public function testATagLeftInACommentShowsOnceTheNextCommentOpens(): void
    {
        // Without a name the first <!-- goes, and the second one hides the stray {/if_fan_name};
        // without a link that one goes too: "{/if_fan_name}-->-->".
        $template = '{each_member}{if_fan_name}<!--{/if_fan_name}{if_fan_url}<!--{/if_fan_url}{/if_fan_name}-->-->{/each_member}';
        $report   = TemplateCheck::run('members_template', $template, self::listing([], [self::field('name')]), null);
        self::assertSame(['stray_close', 'comment_split', 'comment_split'], self::codes($report));
        self::assertSame('{/if_fan_name}', $report->findings[0]->text);
        self::assertStringContainsString('{/if_fan_name}', self::outsideComments(self::rendered($template, '')));
        self::assertStringNotContainsString('{', self::outsideComments(self::rendered($template, 'Real Name')));
    }

    public function testATagLeftBesideItsOwnBlockIsNotPairedAgain(): void
    {
        // Without a picture the inner {if_no_aff_image} is left over:
        // "{if_no_aff_image}<!--{typo}{/if_no_aff_image}-->-->". It's said once, as nested,
        // and nothing pairs it with the last {/if_no_aff_image}, so {typo} stays hidden.
        $template = '{each_affiliate}{if_aff_image}<!--{/if_aff_image}{if_no_aff_image}{if_no_aff_image}<!--{/if_no_aff_image}{typo}{/if_no_aff_image}-->-->{/each_affiliate}';
        $report   = TemplateCheck::run('affiliates_section_template', $template, self::listing(), null);
        self::assertSame(['nested_same', 'comment_split'], self::codes($report));
        self::assertSame('{if_aff_image}', $report->findings[1]->text);

        $without = self::outsideComments(self::affiliates($template, [self::affiliate(null)]));
        self::assertStringContainsString('{if_no_aff_image}', $without);
        self::assertStringNotContainsString('{typo}', $without);
        self::assertStringNotContainsString('{', self::outsideComments(self::affiliates($template, [self::affiliate('friend.png')])));
    }

    public function testAKimFormsOtherNameForALinkIsTheSameLink(): void
    {
        $form = "{field_name}\n{field_email}\n{field_fanlisting_id}\n{field_password}\n{field_password_confirm}\n{captcha_block}\n{submit_button}\n";
        $same = $form . '{if_kim_overview_url}<span>{/if_kim_overview_url}List{if_kim_list_url}</span>{/if_kim_list_url}';
        self::assertSame([], self::codes(TemplateCheck::run('kim_signup_form_template', $same, CheckContext::forCollective(), null)));
    }

    public function testGlobalMembersSayWhichListingsHaveAField(): void
    {
        $context = CheckContext::forGlobal([self::field('fave'), self::field('color'), self::field('email')]);
        $report  = TemplateCheck::run(
            'listing_default_members_template',
            '{each_member}{fan_fave} {if_fan_color}c{/if_fan_color} {fan_colr} {fan_email}{/each_member}',
            $context,
            null,
        );

        $messages = self::messages($report);
        self::assertContains('{fan_fave} only works on listings that have a field called fave.', $messages);
        self::assertContains('{if_fan_color} only works on listings that have a field called color.', $messages);
        self::assertContains('Did you mean {fan_color}?', array_map(static fn(Finding $f): ?string => $f->suggestion, $report->findings));
        $email = array_values(array_filter($messages, static fn(string $m): bool => str_starts_with($m, '{fan_email}')));
        self::assertCount(1, $email);
        self::assertStringEndsWith('On listings with a field called email, it shows that field instead.', $email[0]);
    }

    // ---------------------------------------------------------------------
    // Join and what the listing's form needs
    // ---------------------------------------------------------------------

    public function testJoinNeedsCountryWhenTheListingAsksForIt(): void
    {
        self::assertSame([], self::codes(TemplateCheck::run('join_form_template', self::JOIN, self::listing(), null)));

        $asks = self::listing([], [], true);
        $without = TemplateCheck::run('join_form_template', self::JOIN, $asks, null);
        self::assertSame(['needs:country'], self::codes($without));
        self::assertSame(Finding::PROBLEM, $without->findings[0]->level);

        self::assertSame([], self::codes(TemplateCheck::run('join_form_template', self::JOIN . '{field_country}', $asks, null)));
        self::assertSame([], self::codes(TemplateCheck::run('join_form_template', self::JOIN . '<input type="text" name="country">', $asks, null)));
    }

    public function testJoinNeedsEachRequiredField(): void
    {
        $fields  = [self::field('fave', true, 'text', '', 'Favourite'), self::field('picks', true, 'checkbox', 'a, b'), self::field('color')];
        $context = self::listing([], $fields);

        $without = TemplateCheck::run('join_form_template', self::JOIN, $context, null);
        self::assertSame(['needs:field:fave', 'needs:field:picks'], self::codes($without));
        self::assertSame(
            'This form has no {additional_fields}, so Luster turns down every form fans send with it: it needs their answer to Favourite, a required field.',
            $without->findings[0]->message,
        );

        self::assertSame([], self::codes(TemplateCheck::run('join_form_template', self::JOIN . '{additional_fields}', $context, null)));
        self::assertSame([], self::codes(TemplateCheck::run('join_form_template', self::JOIN . '{additional_fields_input}', $context, null)));
    }

    public function testHandWrittenBoxesAnswerRequiredFields(): void
    {
        $context = self::listing([], [self::field('fave', true), self::field('picks', true, 'checkbox', 'a, b'), self::field('color')]);
        $boxes   = '<input name="field_fave"> <input type="checkbox" name="field_picks[]" value="a"> <input name="field_color">';

        self::assertSame([], self::codes(TemplateCheck::run('join_form_template', self::JOIN . $boxes, $context, null)));

        // A list of answers only counts for a field with a list of choices to tick.
        $listed = TemplateCheck::run('join_form_template', self::JOIN . '<input name="field_fave[]"><input type="checkbox" name="field_picks">', $context, null);
        self::assertContains('needs:field:fave', self::codes($listed));
        self::assertNotContains('needs:field:picks', self::codes($listed));
    }

    public function testABoxAdditionalFieldsDrawsIsNotWrittenAgain(): void
    {
        $fields  = [self::field('fave'), self::field('color', false, 'textarea'), self::field('col', false, 'radio', 'r, g'), self::field('picks', false, 'checkbox', 'a, b')];
        $context = self::listing([], $fields);
        $run     = static fn(string $more): CheckReport => TemplateCheck::run('join_form_template', self::JOIN . $more, $context, null);

        // Before it or after it, said on the hand-written box, which is the one to take out.
        foreach (['{additional_fields}<input name="field_fave" value="">', '<input name="field_fave" value="">{additional_fields_input}'] as $more) {
            $report = $run($more);
            self::assertSame(['same_box'], self::codes($report), $more);
            self::assertSame('<input name="field_fave" value="">', $report->findings[0]->text, $more);
        }
        self::assertSame(
            'Take out this box: {additional_fields} draws one called "field_fave" too, and when a form has two, only what\'s in the last one is kept.',
            $run('{additional_fields}<input name="field_fave">')->findings[0]->message,
        );

        // Drawn twice: said once, on the second, however many fields it draws.
        $twice = $run('{additional_fields}{additional_fields}');
        self::assertSame(['same_box'], self::codes($twice));
        self::assertSame(
            'Take out one of the two {additional_fields}: each draws the same boxes, and when a form has two boxes of one name, only what\'s in the last one is kept.',
            $twice->findings[0]->message,
        );
        self::assertSame(['same_box'], self::codes($run('{additional_fields}{additional_fields_input}')));

        // A radio button joins the group of that name it draws, and a list sends every answer.
        self::assertSame([], self::codes($run('{additional_fields}<input type="radio" name="field_col" value="b"><input type="checkbox" name="field_picks[]" value="c">')));
        // So a radio group drawn twice is still one group, and so is a list.
        $choices = self::listing([], [self::field('col', false, 'radio', 'r, g'), self::field('picks', false, 'checkbox', 'a, b')]);
        self::assertSame([], self::codes(TemplateCheck::run('join_form_template', self::JOIN . '{additional_fields}{additional_fields}', $choices, null)));
    }

    public function testABoxAndAListOfOneNameClash(): void
    {
        // PHP keeps whichever comes last: the box's one answer, or the list without it.
        parse_str('field_picks[]=b&field_picks=a', $boxLast);
        parse_str('field_picks=a&field_picks[]=b', $listLast);
        self::assertSame('a', $boxLast['field_picks']);
        self::assertSame(['b'], $listLast['field_picks']);

        $context = self::listing([], [self::field('picks', true, 'checkbox', 'a, b')]);
        $run     = static fn(string $more): CheckReport => TemplateCheck::run('join_form_template', self::JOIN . $more, $context, null);

        // The list {additional_fields} draws, before the box or after it.
        foreach (['{additional_fields}<input name="field_picks" value="a">', '<input name="field_picks" value="a">{additional_fields}'] as $more) {
            $report = $run($more);
            self::assertSame(['same_box'], self::codes($report), $more);
            self::assertSame('<input name="field_picks" value="a">', $report->findings[0]->text, $more);
            self::assertSame(
                'Take out this box: {additional_fields} draws one called "field_picks" too, and when a form has two, only what\'s in the last one is kept.',
                $report->findings[0]->message,
                $more,
            );
        }
        // A hand-written list, either way round.
        foreach (['<input type="checkbox" name="field_picks[]" value="a"><input name="field_picks">', '<input name="field_picks"><input type="checkbox" name="field_picks[]" value="a">'] as $more) {
            self::assertSame(['same_box'], self::codes($run($more)), $more);
        }
        // Never there together (the box is turned off when the list is drawn): no clash.
        self::assertSame([], self::codes($run('{if_update_url}{additional_fields}{/if_update_url}<input name="field_picks" value="a" {if_update_url}disabled{/if_update_url}>')));
        // Two lists send every answer.
        self::assertSame([], self::codes($run('{additional_fields}<input type="checkbox" name="field_picks[]" value="c">')));
    }

    public function testAClashNamesTheRadioButtonThatIsThere(): void
    {
        $context = self::listing([], [self::field('color', false, 'radio', 'a, b')]);
        // {additional_fields} draws its buttons only with the update link; the box is turned off then.
        $report = TemplateCheck::run(
            'join_form_template',
            self::JOIN . '{if_update_url}{additional_fields}{/if_update_url}<input type="radio" name="field_color" value="a"><input name="field_color" {if_update_url}disabled{/if_update_url}>',
            $context,
            null,
        );
        self::assertSame(['same_box'], self::codes($report));
        self::assertSame(
            'Take out one of the two boxes called "field_color": when a form has two, only what\'s in the last one is kept.',
            $report->findings[0]->message,
        );

        // A radio group and a box are said once, however many buttons the group has.
        $group = TemplateCheck::run(
            'join_form_template',
            self::JOIN . '<input type="radio" name="field_color" value="a"><input name="field_color"><input type="radio" name="field_color" value="b">',
            $context,
            null,
        );
        self::assertSame(['same_box'], self::codes($group));
    }

    public function testABoxForNoFieldIsUnread(): void
    {
        $report = TemplateCheck::run('join_form_template', self::JOIN . '<input name="field_favx">', self::listing([], [self::field('fave')]), null);

        self::assertSame(['unread_box'], self::codes($report));
        self::assertSame('Did you mean "field_fave"?', $report->findings[0]->suggestion);
    }

    public function testGlobalJoinTipsWhatSomeListingsNeed(): void
    {
        $plain = TemplateCheck::run('listing_default_join_form_template', self::JOIN, CheckContext::forGlobal([self::field('color')]), null);
        self::assertSame(['needs:country'], self::codes($plain));
        self::assertSame(Finding::TIP, $plain->findings[0]->level);

        $required = TemplateCheck::run('listing_default_join_form_template', self::JOIN, CheckContext::forGlobal([self::field('color'), self::field('fave', true)]), null);
        self::assertSame(['needs:country', 'needs:field:fave'], self::codes($required));
        self::assertSame([Finding::TIP, Finding::TIP], array_map(static fn(Finding $f): string => $f->level, $required->findings));
        self::assertSame(
            'This form has no {additional_fields}, so listings with a required field called fave turn down every form fans send with it.',
            $required->findings[1]->message,
        );

        $whole = TemplateCheck::run('listing_default_join_form_template', self::JOIN . '{field_country}{additional_fields}', CheckContext::forGlobal([self::field('fave', true)]), null);
        self::assertSame([], self::codes($whole));
    }

    public function testGlobalJoinTakesHandWrittenBoxesForRequiredFields(): void
    {
        // Two listings with a required field called fave: one Tip for the name.
        $context = CheckContext::forGlobal([self::field('fave', true), self::field('picks', true, 'checkbox', 'a, b'), self::field('fave', true)]);
        $run     = static fn(string $more): array => self::codes(TemplateCheck::run('listing_default_join_form_template', self::JOIN . '{field_country}' . $more, $context, null));

        self::assertSame(['needs:field:fave', 'needs:field:picks'], $run(''));
        self::assertSame([], $run('<input name="field_fave"><input type="checkbox" name="field_picks[]" value="a">'));
        self::assertSame(['needs:field:picks'], $run('<input name="field_fave">'));

        // A list counts only when every listing's field of that name has choices to tick.
        $mixed = CheckContext::forGlobal([self::field('picks', true, 'checkbox', 'a, b'), self::field('picks', true)]);
        $listed = TemplateCheck::run('listing_default_join_form_template', self::JOIN . '{field_country}<input type="checkbox" name="field_picks[]" value="a">', $mixed, null);
        self::assertSame(['needs:field:picks'], self::codes($listed));
        // Required or not: a text field turns a list down even when it's optional.
        $optional = CheckContext::forGlobal([self::field('picks', true, 'checkbox', 'a, b'), self::field('picks')]);
        $listed   = TemplateCheck::run('listing_default_join_form_template', self::JOIN . '{field_country}<input type="checkbox" name="field_picks[]" value="a">', $optional, null);
        self::assertSame(['needs:field:picks'], self::codes($listed));
        // An optional field alone needs nothing.
        self::assertSame([], self::codes(TemplateCheck::run('listing_default_join_form_template', self::JOIN . '{field_country}', CheckContext::forGlobal([self::field('picks')]), null)));
    }

    public function testAFindingPastTheCutIsNotNewWhenItMoves(): void
    {
        $limit = TemplateChecker::MAX_FINDINGS;
        $saved = str_repeat('{zz_a}', $limit) . '{zz_b}';
        $moved = TemplateCheck::run('stats_template', '{zz_b}' . str_repeat('{zz_a}', $limit), self::listing(), $saved);
        self::assertSame('too_many', $moved->findings[$limit]->code);
        self::assertSame([], array_values(array_filter($moved->findings, static fn(Finding $f): bool => $f->new)));

        // Past the cut, one more of the same is new only where it's listed: the first ones are the old ones.
        $more = TemplateCheck::run('stats_template', str_repeat('{zz_a}', $limit + 1), self::listing(), str_repeat('{zz_a}', $limit - 1));
        self::assertSame(
            [$limit - 1 => 'unknown_token', $limit => 'too_many'],
            array_map(static fn(Finding $f): string => $f->code, array_filter($more->findings, static fn(Finding $f): bool => $f->new)),
        );
    }

    // ---------------------------------------------------------------------
    // Where else a token comes from
    // ---------------------------------------------------------------------

    public function testAFanaticallyNameIsToldLustersForThisTemplate(): void
    {
        self::assertSame('Did you mean {stat_approved}?', self::suggestion('stats_template', '{member_count}', self::listing()));
        self::assertSame('Did you mean {stat_approved}?', self::suggestion('listing_default_stats_template', '{member_count}', CheckContext::forGlobal()));
        // The same old name stands for another token in another of its files.
        self::assertSame('Did you mean {members_approved}?', self::suggestion('collective_stats_template', '{member_count}', CheckContext::forCollective()));
    }

    public function testATokenFilledElsewhereSaysWhere(): void
    {
        self::assertSame(
            '{fan_name} is filled in the Members List template, but not in this one.',
            self::suggestion('stats_template', '{fan_name}', self::listing()),
        );
    }

    // ---------------------------------------------------------------------

    /**
     * @param array<string, string|null> $globals
     * @param list<AdditionalField>      $fields
     */
    private static function listing(array $globals = [], array $fields = [], bool $countryOn = false): CheckContext
    {
        return CheckContext::forListing(1, $fields, $countryOn, $globals);
    }

    private static function field(string $name, bool $required = false, string $type = 'text', string $options = '', string $label = ''): AdditionalField
    {
        return new AdditionalField($name, $label, $type, $required, $options);
    }

    /** The Members page for one member whose answer to the field called name is $answer. */
    private static function rendered(string $template, string $answer): string
    {
        $member = new Member(
            id: 1,
            name: 'Member',
            email: 'fan@example.test',
            url: '',
            country: '',
            showurl: false,
            password: 'hash',
            approved: true,
            rejected: false,
            added: '2026-01-02',
            updated: '2026-01-02',
            extraColumns: ['additional_name' => $answer],
            bareLayout: false,
        );
        return MembersTemplateRenderer::render($template, [$member], [self::field('name')], '/join', 1);
    }

    /**
     * The Affiliates section with these affiliates.
     *
     * @param list<Affiliate> $affiliates
     */
    private static function affiliates(string $template, array $affiliates): string
    {
        return AffiliateRowRenderer::renderSection($template, $affiliates, count($affiliates), '/uploads');
    }

    /** An affiliate with this picture, or none. */
    private static function affiliate(?string $image): Affiliate
    {
        return new Affiliate(
            id: 1,
            listingId: null,
            name: 'Friend',
            url: 'https://friend.example',
            email: null,
            image: $image,
            sortOrder: 0,
            active: true,
            status: 'approved',
            createdAt: '',
            updatedAt: '',
            linkStatus: 'unchecked',
            linkCheckedAt: null,
            linkRedirectUrl: null,
            reciprocalStatus: 'unchecked',
            reciprocalCheckedAt: null,
            pending: false,
            applicationMessage: null,
        );
    }

    private static function outsideComments(string $html): string
    {
        return (string) preg_replace('/<!--.*?-->/s', '', $html);
    }

    private static function suggestion(string $key, string $text, CheckContext $context): ?string
    {
        $report = TemplateCheck::run($key, $text, $context, null);
        self::assertSame(['unknown_token'], self::codes($report), $key);
        return $report->findings[0]->suggestion;
    }

    /** @return list<string> */
    private static function codes(CheckReport $report): array
    {
        return array_map(static fn(Finding $f): string => $f->code, $report->findings);
    }

    /** @return list<string> */
    private static function messages(CheckReport $report): array
    {
        return array_map(static fn(Finding $f): string => $f->message, $report->findings);
    }

    /** @return list<bool> */
    private static function news(CheckReport $report): array
    {
        return array_map(static fn(Finding $f): bool => $f->new, $report->findings);
    }
}
