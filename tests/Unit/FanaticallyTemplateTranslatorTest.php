<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\FanaticallyTemplateTranslator;
use Luster\Import\TemplateContracts;
use Luster\Import\TranslationResult;
use PHPUnit\Framework\TestCase;

/**
 * Tests for FanaticallyTemplateTranslator.
 *
 * Verifies token mapping, PHP detection, unsupported-structure detection, and
 * importability logic. No I/O — pure string transformation.
 */
final class FanaticallyTemplateTranslatorTest extends TestCase
{
    private FanaticallyTemplateTranslator $t;

    protected function setUp(): void
    {
        $this->t = new FanaticallyTemplateTranslator();
    }

    private function translate(string $path, string $category, string $content): TranslationResult
    {
        return $this->t->translate($path, $category, $content);
    }

    // -----------------------------------------------------------------------
    // Stats template
    // -----------------------------------------------------------------------

    public function testStatsTranslatesMemberCount(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '{member_count} members');
        self::assertStringContainsString('{stat_approved}', $r->translatedContent);
        self::assertStringNotContainsString('{member_count}', $r->translatedContent);
    }

    public function testStatsTranslatesTitle(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<h1>{title}</h1>');
        self::assertStringContainsString('{listing_title}', $r->translatedContent);
    }

    public function testStatsApprovedByIsNotTakenForLustersOwnApprovedBy(): void
    {
        // Fanatically's {approved_by} is a link with the network's full name; Luster's is
        // an acronym. Same name, different meaning, so it must not pass on its name.
        $r = $this->translate('templates/display/stats.php', 'display', 'Network: {approved_by}');
        self::assertFalse($r->importable);
        self::assertSame(['{approved_by}'], $r->unmappedTokens);
        self::assertStringNotContainsString('{network_status}', $r->translatedContent);
    }

    public function testStatsApprovedByConditionStillMaps(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '{if_approved_by}Approved{/if_approved_by}');
        self::assertTrue($r->importable);
        self::assertSame('{if_approved_by}Approved{/if_approved_by}', $r->translatedContent);
    }

    /** @dataProvider statsTokensTheStatsPageDoesNotFill */
    public function testStatsOwnerAndCollectiveNameAreNotImportable(string $token): void
    {
        // public/embed/stats.php fills neither, so they'd show on the page as typed.
        $r = $this->translate('templates/display/stats.php', 'display', '<p>' . $token . '</p>');
        self::assertFalse($r->importable);
        self::assertSame([$token], $r->unmappedTokens);
    }

    /** @return array<string, array{string}> */
    public static function statsTokensTheStatsPageDoesNotFill(): array
    {
        return ['owner name' => ['{owner_name}'], 'collective name' => ['{collective_name}']];
    }

    public function testStatsImportableWhenAllTokensMapped(): void
    {
        $content = '<p>{member_count} / {pending_count} / {countries_count}</p>';
        $r = $this->translate('templates/display/stats.php', 'display', $content);
        self::assertTrue($r->importable);
        self::assertEmpty($r->unmappedTokens);
        self::assertSame('stats_template', $r->targetTemplateKey);
    }

    public function testStatsNotImportableWithUnmappedToken(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<p>{description}</p>');
        self::assertFalse($r->importable);
        self::assertContains('{description}', $r->unmappedTokens);
    }

    // -----------------------------------------------------------------------
    // Collective stats template
    // -----------------------------------------------------------------------

    public function testCollectiveStatsTranslatesOwnedCount(): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '{owned_count}');
        self::assertStringContainsString('{owned_active}', $r->translatedContent);
    }

    public function testCollectiveStatsTranslatesAffiliatesToSitewide(): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '{affiliate_count}');
        self::assertStringContainsString('{affiliates_sitewide}', $r->translatedContent);
    }

    public function testCollectiveStatsTargetKey(): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '{owned_count}');
        self::assertSame('collective_stats_template', $r->targetTemplateKey);
    }

    /**
     * The tokens and conditions the old map pointed at names collective-stats.php
     * never fills.
     *
     * @dataProvider collectiveStatsCorrections
     */
    public function testCollectiveStatsMapsToTokensThePageFills(string $source, string $expected): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', $source);
        self::assertSame($expected, $r->translatedContent);
        self::assertTrue($r->importable);
    }

    /** @return array<string, array{string, string}> */
    public static function collectiveStatsCorrections(): array
    {
        return [
            'newest owned'     => ['{newest_owned_url}', '{owned_newest_url}'],
            'random owned'     => ['{random_owned_url}', '{owned_random_url}'],
            'upcoming'       => ['{if_upcoming}{owned_upcoming}{/if_upcoming}', '{if_owned_upcoming}{owned_upcoming}{/if_owned_upcoming}'],
            'pending members'  => ['{if_pending_members}{pending_members}{/if_pending_members}', '{if_pending}{members_pending}{/if_pending}'],
            'collective name'  => ['{collective_name}', '{site_name}'],
        ];
    }

    /** @dataProvider collectiveStatsWithNoLusterMatch */
    public function testCollectiveStatsTokensWithNoLusterMatchAreNotImportable(string $token): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', $token . 'x' . str_replace('{', '{/', $token));
        self::assertFalse($r->importable);
        self::assertContains($token, $r->unmappedTokens);
    }

    /** @return array<string, array{string}> */
    public static function collectiveStatsWithNoLusterMatch(): array
    {
        return [
            'newest owned condition' => ['{if_newest_owned}'],
            'random owned condition' => ['{if_random_owned}'],
            'owner name'             => ['{owner_name}'],
        ];
    }

    /**
     * Fanatically's newest/random owned "name" is the subject, or the title when the
     * subject is blank. Luster's {owned_*_subject} is blank then, so a listing called
     * Moon with no subject would show an empty link. The name stays a manual copy;
     * the real-database TemplateContractsCheck draws both kinds of listing.
     *
     * @dataProvider ownedListingNames
     */
    public function testNewestAndRandomOwnedNamesStayManualCopies(string $name, string $url, string $lusterUrl): void
    {
        $r = $this->translate('templates/display/collective-stats.php', 'display', '<a href="' . $url . '">' . $name . '</a>');
        self::assertFalse($r->importable);
        self::assertSame([$name], $r->unmappedTokens);
        self::assertStringNotContainsString('_subject}', $r->translatedContent);
        self::assertStringNotContainsString('_title}', $r->translatedContent);

        // The address on its own still comes over.
        $alone = $this->translate('templates/display/collective-stats.php', 'display', '<a href="' . $url . '">x</a>');
        self::assertTrue($alone->importable);
        self::assertSame('<a href="' . $lusterUrl . '">x</a>', $alone->translatedContent);
    }

    /** @return array<string, array{string, string, string}> */
    public static function ownedListingNames(): array
    {
        return [
            'newest' => ['{newest_owned_name}', '{newest_owned_url}', '{owned_newest_url}'],
            'random' => ['{random_owned_name}', '{random_owned_url}', '{owned_random_url}'],
        ];
    }

    // -----------------------------------------------------------------------
    // Owned listings template
    // -----------------------------------------------------------------------

    public function testOwnedListingsContentBlockIsNotImportable(): void
    {
        // Luster has no {current_content}; it lists owned fanlistings with {each_current}
        // loops, which 5B builds. Until then the block is a manual copy.
        $r = $this->translate('templates/display/owned-listings.php', 'display', '{content}');
        self::assertFalse($r->importable);
        self::assertSame(['{content}'], $r->unmappedTokens);
        self::assertStringNotContainsString('{current_content}', $r->translatedContent);
    }

    /** @dataProvider ownedCounts */
    public function testOwnedListingsCountsMapToTheSectionCounts(string $source, string $expected): void
    {
        $r = $this->translate('templates/display/owned-listings.php', 'display', $source);
        self::assertSame($expected, $r->translatedContent);
    }

    /** @return array<string, array{string, string}> */
    public static function ownedCounts(): array
    {
        return [
            'current'     => ['{current_count}', '{current_owned_count}'],
            'pending'     => ['{pending_count}', '{pending_owned_count}'],
            'upcoming'    => ['{upcoming_count}', '{upcoming_owned_count}'],
            'closed'      => ['{closed_count}', '{closed_owned_count}'],
            'adopted out' => ['{adopted_out_count}', '{adopted_out_owned_count}'],
        ];
    }

    public function testOwnedListingsWithoutAListBlockIsAManualCopy(): void
    {
        // Every token maps, but the owned page only shows a template that has one of its
        // list loops, so saving this would change nothing anyone sees.
        $r = $this->translate('templates/display/owned-listings.php', 'display',
            '{if_current_listings}<h2>{current_count} fanlistings</h2>{/if_current_listings}');
        self::assertSame([], $r->unmappedTokens);
        self::assertFalse($r->importable);
        self::assertNotNull($r->manualOnlyReason);
        self::assertStringContainsString('list', $r->manualOnlyReason);
    }

    public function testOwnedListingsTargetKey(): void
    {
        $r = $this->translate('templates/display/owned-listings.php', 'display', '{content}');
        self::assertSame('owned_template', $r->targetTemplateKey);
    }

    public function testJoinedContentBlockIsNotImportable(): void
    {
        $r = $this->translate('templates/display/joined.php', 'display', '{if_listings}{content}{/if_listings}');
        self::assertFalse($r->importable);
        self::assertSame(['{/if_listings}', '{content}', '{if_listings}'], $r->unmappedTokens);
    }

    // -----------------------------------------------------------------------
    // Form templates
    // -----------------------------------------------------------------------

    /** @dataProvider formTemplates */
    public function testAFormTemplateWithoutTheFormIsAManualCopy(string $path): void
    {
        // Every token maps, but there's no form: saved, the page would have no fields
        // and no button.
        $r = $this->translate($path, 'display', '<h2>{title}</h2>');
        self::assertSame([], $r->unmappedTokens);
        self::assertFalse($r->importable);
        self::assertNotNull($r->manualOnlyReason);
        self::assertStringContainsString('no form', $r->manualOnlyReason);
    }

    /** @dataProvider formTemplates */
    public function testFormSuccessAndFormConditionsAreNotMapped(string $path): void
    {
        // Luster's form templates have no success or "form showing" condition.
        $r = $this->translate($path, 'display', '{if_success}Thanks!{/if_success}');
        self::assertSame(['{/if_success}', '{if_success}'], $r->unmappedTokens);
        self::assertFalse($r->importable);
    }

    /** @return array<string, array{string}> */
    public static function formTemplates(): array
    {
        return [
            'join'   => ['templates/display/join.php'],
            'update' => ['templates/display/update.php'],
            'reset'  => ['templates/display/lostpass.php'],
        ];
    }

    // -----------------------------------------------------------------------
    // Email templates
    // -----------------------------------------------------------------------

    public function testEmailJoinTranslatesName(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', 'Dear {name},');
        self::assertStringContainsString('{fan_name}', $r->translatedContent);
        self::assertStringNotContainsString('{name}', $r->translatedContent);
    }

    public function testEmailJoinTranslatesPassword(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', 'Your password: {password}');
        self::assertStringContainsString('{fan_password}', $r->translatedContent);
    }

    public function testEmailJoinTargetKey(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', 'Dear {name},');
        self::assertSame('email:join', $r->targetTemplateKey);
    }

    public function testEmailJoinImportableWhenMapped(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email',
            "Dear {name},\nYou joined {listing_title}.\n{owner_name}");
        self::assertTrue($r->importable);
    }

    public function testEmailApproveTargetKey(): void
    {
        $r = $this->translate('templates/email/approved.txt', 'email', 'Dear {name},');
        self::assertSame('email:approve', $r->targetTemplateKey);
    }

    public function testApprovalEmailWithoutTheSetPasswordLinkIsAManualCopy(): void
    {
        // Fanatically's shipped approved.txt. Every token maps, but there's no {reset_url},
        // and ApprovalEmails only makes a set-password link when the email has one, so a
        // fan who left the password box blank at join would never get in.
        $source = "Hello {name},\n\nYour membership to {listing_title} has been approved!\n\n"
            . "You can update your information at any time here:\n  {update_link}\n\n"
            . "{listing_title} is part of {collective_name}, maintained by {owner_name}.\n\n{owner_name}\n";
        $r = $this->translate('templates/email/approved.txt', 'email', $source);

        self::assertSame([], $r->unmappedTokens);
        self::assertFalse($r->importable);
        self::assertNotNull($r->manualOnlyReason);
        self::assertStringContainsString('{reset_url}', $r->manualOnlyReason);
    }

    public function testALusterTokenTypedIntoAFanaticallyEmailIsStillUnmapped(): void
    {
        // Fanatically has no {reset_url}, so it isn't in the map. A token passes only
        // through the map, never on its name, even one Luster fills.
        $r = $this->translate('templates/email/approved.txt', 'email', 'Hi {name}, set your password: {reset_url}');
        self::assertFalse($r->importable);
        self::assertSame(['{reset_url}'], $r->unmappedTokens);
    }

    public function testAdminNewMemberEmailUsesItsOwnMap(): void
    {
        // The map used to be filed under a type nothing resolves to, so none of these mapped.
        $r = $this->translate('templates/email/admin-new-member.txt', 'email',
            "New member for {listing_title}\nName: {name}\nEmail: {email}\nURL: {url}\nCountry: {country}");
        self::assertTrue($r->importable);
        self::assertSame(
            "New member for {listing_title}\nName: {fan_name}\nEmail: {fan_email}\nURL: {fan_url}\nCountry: {fan_country}",
            $r->translatedContent,
        );
    }

    public function testAdminNewMemberEmailStillRefusesTokensWithNoMatch(): void
    {
        $r = $this->translate('templates/email/admin-new-member.txt', 'email', "{name}\n{status_message}\n{admin_url}");
        self::assertSame(['{admin_url}', '{status_message}'], $r->unmappedTokens);
        self::assertFalse($r->importable);
    }

    public function testLostPasswordEmailIsManualOnlyEvenWhenEveryTokenIsKnown(): void
    {
        // Fanatically's shipped lost-password wording. Luster's reset email has no
        // password to give, so importing this would send "Your password is:" and nothing.
        $source = "Hi {name},\n\nYour password is: {password}\n\nUpdate at {update_link}\n{owner_name}";
        $r = $this->translate('templates/email/lostpassword.txt', 'email', $source);

        self::assertFalse($r->importable);
        self::assertNotNull($r->manualOnlyReason);
        self::assertSame('email:reset', $r->targetTemplateKey);
        self::assertSame($source, $r->translatedContent, 'Manual-only templates are shown untranslated');
        self::assertStringNotContainsString('{fan_password}', $r->translatedContent);
    }

    public function testOtherEmailsHaveNoManualOnlyReason(): void
    {
        $r = $this->translate('templates/email/join.txt', 'email', 'Dear {name},');
        self::assertNull($r->manualOnlyReason);
    }

    public function testEmailAdminNewMemberTargetKey(): void
    {
        $r = $this->translate('templates/email/admin-new-member.txt', 'email', '{name}');
        self::assertSame('email:notify_join', $r->targetTemplateKey);
    }

    // -----------------------------------------------------------------------
    // PHP detection
    // -----------------------------------------------------------------------

    public function testDetectsPhpOpenTag(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<?php echo "hi"; ?>');
        self::assertTrue($r->containsPhp);
        self::assertFalse($r->importable);
    }

    public function testDetectsShortEchoTag(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<?= $foo ?>');
        self::assertTrue($r->containsPhp);
        self::assertFalse($r->importable);
    }

    public function testDoesNotFlagXmlDeclaration(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '<?xml version="1.0"?><root/>');
        self::assertFalse($r->containsPhp);
    }

    // -----------------------------------------------------------------------
    // Unsupported structure detection
    // -----------------------------------------------------------------------

    public function testJoinFormWithFormTokenIsUnsupported(): void
    {
        $r = $this->translate('templates/display/join.php', 'display', '<div>{form}</div>');
        self::assertTrue($r->unsupportedStructure);
        self::assertFalse($r->importable);
    }

    public function testAffiliatesWithAffiliatesBlockIsUnsupported(): void
    {
        $r = $this->translate('templates/display/affiliates.php', 'display', '{affiliates}');
        self::assertTrue($r->unsupportedStructure);
        self::assertFalse($r->importable);
    }

    public function testCodesTitleIsTheSiteNameAndTheBuiltInOnlyTokensAreNotMapped(): void
    {
        // The real-database check found a saved codes template never gets {listing_title},
        // {listing_url} or {pagination}; only the built-in codes page does. Its title is
        // {site_name}.
        $r = $this->translate('templates/display/codes.php', 'display', '<h2>{title}</h2><a href="{listing_url}">x</a>{pagination}');
        self::assertStringContainsString('<h2>{site_name}</h2>', $r->translatedContent);
        self::assertSame(['{listing_url}', '{pagination}'], $r->unmappedTokens);
        self::assertFalse($r->importable);
    }

    public function testCodesWithCodesListIsUnsupported(): void
    {
        $r = $this->translate('templates/display/codes.php', 'display', '{codes_list}');
        self::assertTrue($r->unsupportedStructure);
        self::assertFalse($r->importable);
    }

    // -----------------------------------------------------------------------
    // Unknown path / no target key
    // -----------------------------------------------------------------------

    public function testUnknownPathIsNotImportable(): void
    {
        $r = $this->translate('some/unknown/path.php', 'display', '<p>Hello</p>');
        self::assertFalse($r->importable);
        self::assertNull($r->targetTemplateKey);
    }

    public function testMembersRowHasNullTargetKey(): void
    {
        $r = $this->translate('templates/display/members.php', 'display', '<tr></tr>');
        self::assertNull($r->targetTemplateKey);
        self::assertFalse($r->importable);
    }

    public function testHeadTemplateHasNullTargetKey(): void
    {
        $r = $this->translate('templates/display/head.php', 'display', '<link rel="stylesheet">');
        self::assertNull($r->targetTemplateKey);
        self::assertFalse($r->importable);
    }

    // -----------------------------------------------------------------------
    // Per-listing category
    // -----------------------------------------------------------------------

    public function testPerListingStatsIsImportable(): void
    {
        $r = $this->translate('listing-slug/templates/stats.php', 'per-listing', '{member_count}');
        self::assertSame('stats_template', $r->targetTemplateKey);
        self::assertStringContainsString('{stat_approved}', $r->translatedContent);
    }

    // -----------------------------------------------------------------------
    // TranslationResult value object
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Every map against what its destination fills
    // -----------------------------------------------------------------------

    public function testEveryMapIsForATypeWithADestination(): void
    {
        // A map filed under a type that resolves nowhere is never used (admin-new-member's was).
        foreach (FanaticallyTemplateTranslator::tokenMaps() as $type => $entry) {
            self::assertNotNull($entry['target'], "The {$type} map has no destination, so it's never used");
        }
    }

    public function testEveryDestinationHasAContract(): void
    {
        foreach (FanaticallyTemplateTranslator::targetKeys() as $key) {
            self::assertTrue(TemplateContracts::has($key), "{$key} has no contract, so nothing could be imported into it");
        }
    }

    public function testEveryMappedTokenIsOneItsDestinationFills(): void
    {
        foreach (FanaticallyTemplateTranslator::tokenMaps() as $type => $entry) {
            foreach ($entry['map'] as $source => $luster) {
                self::assertTrue(
                    TemplateContracts::accepts((string) $entry['target'], $luster),
                    "{$type}: {$source} maps to {$luster}, which {$entry['target']} doesn't fill",
                );
            }
        }
    }

    public function testEveryMappedTokenTranslatesOnItsOwn(): void
    {
        // Each source token, alone in a template, becomes exactly its Luster token. strtr()
        // does one pass; with str_replace() a value that's also a later key would change twice.
        foreach (FanaticallyTemplateTranslator::tokenMaps() as $type => $entry) {
            $path = self::pathFor($type);
            foreach ($entry['map'] as $source => $luster) {
                $r = $this->translate($path, str_starts_with($path, 'templates/email/') ? 'email' : 'display', '<' . $source . '>');
                self::assertSame('<' . $luster . '>', $r->translatedContent, "{$type}: {$source}");
            }
        }
    }

    private static function pathFor(string $type): string
    {
        $paths = [
            'stats' => 'templates/display/stats.php', 'collective_stats' => 'templates/display/collective-stats.php',
            'owned_listings' => 'templates/display/owned-listings.php', 'joined_listings' => 'templates/display/joined.php',
            'join_form' => 'templates/display/join.php', 'update_form' => 'templates/display/update.php',
            'reset_form' => 'templates/display/lostpass.php', 'affiliates' => 'templates/display/affiliates.php',
            'codes' => 'templates/display/codes.php', 'wishlist' => 'templates/display/wishlist.php',
            'email_join' => 'templates/email/join.txt', 'email_approve' => 'templates/email/approved.txt',
            'email_remove' => 'templates/email/removal.txt', 'email_update' => 'templates/email/update.txt',
            'email_admin_new_member' => 'templates/email/admin-new-member.txt',
            'email_code_approved' => 'templates/email/donor-code-approved.txt',
        ];
        self::assertArrayHasKey($type, $paths, "Add {$type}'s file to pathFor()");

        return $paths[$type];
    }

    public function testTranslationResultIsReadonly(): void
    {
        $r = $this->translate('templates/display/stats.php', 'display', '{member_count}');
        self::assertInstanceOf(TranslationResult::class, $r);
        self::assertIsString($r->translatedContent);
        self::assertIsArray($r->unmappedTokens);
        self::assertIsBool($r->containsPhp);
        self::assertIsBool($r->unsupportedStructure);
        self::assertIsBool($r->importable);
    }
}
