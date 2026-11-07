<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Import\EnthusiastFieldMerge;
use Luster\Import\EnthusiastMembersTemplate;
use Luster\Models\AdditionalField;
use Luster\Models\Member;
use Luster\Support\MembersTemplateRenderer;
use Luster\Tests\Unit\Support\EnthusiastImportFixture;
use Luster\Tests\Unit\Support\TracingPdo;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * An imported Enthusiast member list template, translated per listing: a field's token
 * is worked out from the fields that listing really has, so $$fan_name$$ (the fan's
 * name) and a field called "name" can't both end up as {fan_name}, and a token uses the
 * field's spelling as Luster kept it.
 */
final class EnthusiastMembersTemplateTest extends TestCase
{
    use EnthusiastImportFixture;

    private const NEW_LISTING = ['import_owned_listings' => '1', 'import_settings' => '1'];

    // -----------------------------------------------------------------------
    // The translation on its own
    // -----------------------------------------------------------------------

    public function testOnTheEnthLayoutAPrefixedTokenIsTheField(): void
    {
        $out = EnthusiastMembersTemplate::translateFieldTokens('$$fan_additional_fave$$', 'enthusiast_enth', ['fave']);

        self::assertSame(['template' => '{fan_fave}', 'usesFields' => true], $out);
    }

    /** @return array<string, array{0: string}> */
    public static function builtInNames(): array
    {
        return ['name' => ['name'], 'url' => ['url'], 'country' => ['country'], 'added' => ['added']];
    }

    /** @dataProvider builtInNames */
    public function testAFieldWithABuiltInsNameGetsTheFieldToken(string $name): void
    {
        $out = EnthusiastMembersTemplate::translateFieldTokens('$$fan_additional_' . $name . '$$', 'enthusiast_enth', [$name]);

        self::assertSame(['template' => '{fan_field:' . $name . '}', 'usesFields' => true], $out);
    }

    public function testAnUnprefixedBuiltInNameIsNeverTheField(): void
    {
        // $$fan_added$$ isn't in the built-in table, so it reaches this step, and it's
        // still the member's join date, not the field called "added".
        $out = EnthusiastMembersTemplate::translateFieldTokens('$$fan_added$$ $$fan_Added$$', 'enthusiast_enth', ['added']);

        self::assertSame(['template' => '{fan_added} {fan_Added}', 'usesFields' => false], $out);
    }

    public function testOnTheBareLayoutTheFieldsOwnNameComesFirst(): void
    {
        $out = EnthusiastMembersTemplate::translateFieldTokens('$$fan_additional_x$$', 'enthusiast_unprefixed', ['x', 'additional_x']);

        self::assertSame('{fan_additional_x}', $out['template']);
    }

    public function testOnTheEnthLayoutThePrefixedFormComesFirst(): void
    {
        $out = EnthusiastMembersTemplate::translateFieldTokens(
            '$$fan_additional_x$$|$$fan_additional_additional_x$$',
            'enthusiast_enth',
            ['x', 'additional_x'],
        );

        self::assertSame('{fan_x}|{fan_additional_x}', $out['template']);
    }

    public function testEitherLayoutStillFindsATokenWrittenTheOtherWay(): void
    {
        self::assertSame('{fan_fave}', EnthusiastMembersTemplate::translateFieldTokens('$$fan_fave$$', 'enthusiast_enth', ['fave'])['template']);
        self::assertSame('{fan_fave}', EnthusiastMembersTemplate::translateFieldTokens('$$fan_additional_fave$$', 'enthusiast_unprefixed', ['fave'])['template']);
    }

    public function testATokenTakesTheSpellingTheListingKept(): void
    {
        $out = EnthusiastMembersTemplate::translateFieldTokens('$$fan_Fave$$ $$fan_additional_FAVE$$', 'enthusiast_unprefixed', ['fave']);

        self::assertSame(['template' => '{fan_fave} {fan_fave}', 'usesFields' => true], $out);
    }

    public function testATokenForAFieldTheListingDoesNotHaveIsTranslatedAsBefore(): void
    {
        $out = EnthusiastMembersTemplate::translateFieldTokens('$$fan_gone$$ $$fan_additional_gone$$', 'enthusiast_enth', ['fave']);

        self::assertSame(['template' => '{fan_gone} {fan_gone}', 'usesFields' => false], $out);
    }

    public function testAPrefixedBuiltInNameNeverBecomesTheMembersOwn(): void
    {
        $out = EnthusiastMembersTemplate::translateFieldTokens('$$fan_additional_name$$', 'enthusiast_enth', []);

        self::assertSame(['template' => '{fan_field:name}', 'usesFields' => false], $out);
    }

    public function testFanEmailCountsWhenTheListingHasAFieldCalledEmail(): void
    {
        $tpl = '<span>{fan_name}: {fan_email}</span>';

        self::assertTrue(EnthusiastMembersTemplate::translateFieldTokens($tpl, 'enthusiast_enth', ['email'])['usesFields']);
        self::assertFalse(EnthusiastMembersTemplate::translateFieldTokens($tpl, 'enthusiast_enth', ['Email'])['usesFields'], '{fan_Email} is that field\'s token');
        self::assertFalse(EnthusiastMembersTemplate::translateFieldTokens($tpl, 'enthusiast_enth', ['fave'])['usesFields']);
        self::assertFalse(EnthusiastMembersTemplate::translateFieldTokens('<span>{fan_name}</span>', 'enthusiast_enth', ['email'])['usesFields']);
    }

    public function testEverythingElseIsLeftAlone(): void
    {
        $tpl = '{fan_name} $$stat_unknown$$ $$fan_$$ $fan_fave$ <b>$$fan_fave</b>';

        self::assertSame(['template' => $tpl, 'usesFields' => false], EnthusiastMembersTemplate::translateFieldTokens($tpl, 'enthusiast_enth', ['fave']));
    }

    // -----------------------------------------------------------------------
    // Through the real import
    // -----------------------------------------------------------------------

    public function testTheFansNameAndAFieldCalledNameStayApart(): void
    {
        $src = $this->enthSource('name,Their name,text,0', ['additional_name'], '$$fan_name$$ ($$fan_additional_name$$)');
        $tgt = $this->targetDb();

        $this->runImport($src, $tgt, self::NEW_LISTING);

        self::assertSame('{fan_name} ({fan_field:name})', $this->membersTemplate($tgt));
    }

    public function testTheStandardTemplateIsNotKeptJustForAFieldCalledName(): void
    {
        $src = $this->enthSource('name,Their name,text,0', ['additional_name'], '$$fan_name$$ $$fan_email_generic$$ - $$fan_url_generic$$');
        $tgt = $this->targetDb();

        $this->runImport($src, $tgt, self::NEW_LISTING);

        self::assertNull($this->membersTemplate($tgt), "Luster's own member list is used instead");
    }

    public function testATemplateWhoseOnlyFieldTokenIsAFieldCalledEmailIsKept(): void
    {
        $src = $this->enthSource('email,Email field,text,0', ['additional_email'], '<span>$$fan_name$$: $$fan_email$$</span>');
        $tgt = $this->targetDb();
        $this->addFan($src, 'fl_members', ['email' => 'real@address.test', 'name' => 'Ann', 'pending' => 0, 'additional_email' => 'typed answer']);

        $result = $this->runImport($src, $tgt, self::NEW_LISTING + ['import_members' => '1']);

        $template = $this->membersTemplate($tgt);
        self::assertSame('<span>{fan_name}: {fan_email}</span>', $template);
        self::assertSame([], $this->row($result, 'Listing settings')['warnings']);

        // And it shows what the fan typed, never their address.
        $fields = array_map(
            static fn(array $d): AdditionalField => new AdditionalField((string) $d['name'], (string) ($d['label'] ?? ''), 'text', false),
            EnthusiastFieldMerge::parseStored((string) $tgt->query('SELECT additional FROM owned')->fetchColumn()),
        );
        $member = Member::fromRow($tgt->query('SELECT * FROM fl_members')->fetch(PDO::FETCH_ASSOC));
        $html   = MembersTemplateRenderer::render((string) $template, [$member], $fields, '', 1);

        self::assertSame('<span>Ann: typed answer</span>', $html);
    }

    public function testATemplateWithARealFieldTokenIsStillKept(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon', [
            'additional' => 'fave', 'listtemplate' => '$$fan_name$$ likes $$fan_fave$$',
        ], ['fave']);

        $this->runImport($src, $tgt, self::NEW_LISTING);

        self::assertSame('{fan_name} likes {fan_fave}', $this->membersTemplate($tgt));
    }

    public function testAListingWithNoFieldsKeepsNoTemplate(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon', ['listtemplate' => '$$fan_name$$ $$fan_fave$$'], []);

        $this->runImport($src, $tgt, self::NEW_LISTING);

        self::assertNull($this->membersTemplate($tgt));
    }

    public function testOnTheBareLayoutAFieldCalledAdditionalSomethingKeepsItsName(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon', [
            'additional' => 'additional_x', 'listtemplate' => '$$fan_additional_x$$',
        ], ['additional_x']);

        $this->runImport($src, $tgt, self::NEW_LISTING);

        self::assertSame('{fan_additional_x}', $this->membersTemplate($tgt));
    }

    public function testASourceFieldInOtherCapitalsUsesTheListingsSpelling(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon', [
            'additional' => 'Fave', 'listtemplate' => '$$fan_name$$: $$fan_Fave$$',
        ], ['Fave']);
        $this->addTargetListing($tgt, 9, 'moon', 'http://a.test/moon', ['additional' => 'fave'], ['fave']);

        $this->runImport($src, $tgt, ['conflict_strategy' => 'overwrite'] + self::NEW_LISTING);

        self::assertSame('fave', $tgt->query('SELECT additional FROM owned WHERE listingid = 9')->fetchColumn(), 'the listing kept its spelling');
        self::assertSame('{fan_name}: {fan_fave}', $this->membersTemplate($tgt));
    }

    public function testOnTheEnthLayoutTooAMergedFieldUsesTheListingsSpelling(): void
    {
        $src = $this->enthSource('Fave,Fave,text,0', ['additional_Fave'], '$$fan_additional_Fave$$');
        $tgt = $this->targetDb();
        $this->addTargetListing($tgt, 9, 'fl_members', 'http://a.test/moon', ['additional' => 'fave'], ['fave']);

        $this->runImport($src, $tgt, ['conflict_strategy' => 'overwrite'] + self::NEW_LISTING);

        self::assertSame('{fan_fave}', $this->membersTemplate($tgt));
    }

    public function testAFieldOnlyTheSourceHasDoesNotKeepATemplate(): void
    {
        // Settings only, so the listing's fields aren't touched, and {fan_era} would only
        // ever show as text on it.
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon', [
            'additional' => 'era', 'listtemplate' => '$$fan_name$$ $$fan_era$$',
        ], ['era']);
        $this->addTargetListing($tgt, 9, 'moon', 'http://a.test/moon', ['additional' => 'fave'], ['fave']);

        $this->runImport($src, $tgt, ['conflict_strategy' => 'overwrite', 'import_settings' => '1']);

        self::assertNull($this->membersTemplate($tgt));
    }

    public function testIfTheListingsFieldsCannotBeReadTheSourcesStandIn(): void
    {
        $src = $this->sourceDb();
        $tgt = $this->targetDb();
        $this->addSourceListing($src, 1, 'moon', 'http://a.test/moon', [
            'additional' => 'fave', 'listtemplate' => '$$fan_fave$$',
        ], ['fave']);
        $this->addTargetListing($tgt, 9, 'moon', 'http://a.test/moon', ['additional' => 'fave'], ['fave']);
        $tgt->failOn = '/^SELECT additional FROM owned WHERE listingid/';

        $result = $this->runImport($src, $tgt, ['conflict_strategy' => 'overwrite', 'import_settings' => '1']);

        self::assertNotEmpty($tgt->statementsMatching('/^SELECT additional FROM owned WHERE listingid/'), 'the read was really tried');
        self::assertSame([], $this->row($result, 'Listing settings')['errors']);
        self::assertSame('{fan_fave}', $this->membersTemplate($tgt));
    }

    // -----------------------------------------------------------------------

    /** @param list<string> $columns */
    private function enthSource(string $info, array $columns, string $template): TracingPdo
    {
        $src = $this->sourceDb();
        $src->exec("CREATE TABLE enth_fanlistings (id INTEGER PRIMARY KEY, dbprefix TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', subject TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', catid TEXT NOT NULL DEFAULT '', additional_info TEXT NOT NULL DEFAULT '', listtemplate TEXT NULL, trouble INTEGER NOT NULL DEFAULT 0, upcoming INTEGER NOT NULL DEFAULT 0)");
        $src->prepare("INSERT INTO enth_fanlistings (id, dbprefix, name, url, additional_info, listtemplate) VALUES (1, 'fl_', 'Listing', 'http://a.test/moon', :i, :t)")
            ->execute(['i' => $info, 't' => $template]);
        $cols = '';
        foreach ($columns as $column) {
            $cols .= ", `{$column}` TEXT NULL";
        }
        $src->exec("CREATE TABLE fl_members (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', country TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '', password TEXT NOT NULL DEFAULT '', added TEXT NULL, pending INTEGER NOT NULL DEFAULT 0{$cols})");
        return $src;
    }

    private function membersTemplate(PDO $tgt): ?string
    {
        $value = $tgt->query('SELECT members_template FROM lstr_fanlisting_settings')->fetchColumn();
        self::assertNotFalse($value, 'the settings row was saved');
        return $value === null ? null : (string) $value;
    }
}
