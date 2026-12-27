<?php

declare(strict_types=1);

namespace G\Translator\Tests\Io\Parser;

use G\Translator\Enum\Format;
use G\Translator\Enum\PluralCategory;
use G\Translator\Exception\Io\ParserException;
use G\Translator\Io\Parser\PoParser;
use G\Translator\Io\Source\FileSource;
use G\Translator\Io\Source\StringSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PoParser::class)]
final class PoParserTest extends TestCase
{
    private const string FIXTURE_PATH = __DIR__ . '/../../Fixtures/po/sample.po';

    public function testFormat(): void
    {
        self::assertSame(Format::PO, (new PoParser())->format());
    }

    public function testParseEmptySourceProducesEmptyBag(): void
    {
        $bag = (new PoParser())->parse(new StringSource(''), 'fr-FR');
        self::assertCount(0, $bag);
    }

    public function testParseSimpleSingularEntry(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgid "Hello"
            msgstr "Bonjour"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'fr-FR');

        self::assertCount(1, $bag);
        $entry = $bag->get('Hello');
        self::assertSame('Hello', $entry->id());
        self::assertSame('Bonjour', $entry->content());
        self::assertSame('messages', $entry->domain());
        self::assertNull($entry->context());
    }

    public function testParseMsgctxtDisambiguation(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgctxt "noun"
            msgid "Post"
            msgstr "Article"

            msgctxt "verb"
            msgid "Post"
            msgstr "Publier"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');

        self::assertCount(2, $bag);
        self::assertSame('Article', $bag->get('Post', context: 'noun')->content());
        self::assertSame('Publier', $bag->get('Post', context: 'verb')->content());
    }

    public function testParseMultilineString(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgid ""
            "Welcome to the dashboard.\n"
            "You have new notifications."
            msgstr ""
            "Bienvenue.\n"
            "Notifications."
            PO,
        );

        $bag = (new PoParser())->parse($source, 'fr-FR');

        $entry = $bag->all()[0];
        self::assertSame("Welcome to the dashboard.\nYou have new notifications.", $entry->id());
        self::assertSame("Bienvenue.\nNotifications.", $entry->content());
    }

    public function testParseEscapeSequences(): void
    {
        $source = new StringSource(
            'msgid "Quote: \"x\"\tand backslash: \\\\\nnewline"' . "\n" .
            'msgstr "ok"',
        );

        $bag = (new PoParser())->parse($source, 'en');
        $entry = $bag->all()[0];
        self::assertSame("Quote: \"x\"\tand backslash: \\\nnewline", $entry->id());
    }

    public function testParsePluralEntry(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgid ""
            msgstr ""
            "Plural-Forms: nplurals=2; plural=(n > 1);\n"

            msgid "One apple"
            msgid_plural "%d apples"
            msgstr[0] "Une pomme"
            msgstr[1] "%d pommes"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'fr-FR');

        $entry = $bag->get('One apple');
        $forms = $entry->pluralForms();
        self::assertSame('Une pomme', $forms[PluralCategory::ONE->value]);
        self::assertSame('%d pommes', $forms[PluralCategory::OTHER->value]);
        self::assertSame('%d apples', $entry->metadata()['msgid_plural']);
    }

    public function testParseRussianPlural3Forms(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgid ""
            msgstr ""
            "Plural-Forms: nplurals=3; plural=n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2;\n"

            msgid "%d item"
            msgid_plural "%d items"
            msgstr[0] "%d товар"
            msgstr[1] "%d товара"
            msgstr[2] "%d товаров"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'ru');
        $entry = $bag->get('%d item');
        $forms = $entry->pluralForms();

        // nplurals=3 maps to [ONE, FEW, OTHER]
        self::assertSame('%d товар', $forms[PluralCategory::ONE->value]);
        self::assertSame('%d товара', $forms[PluralCategory::FEW->value]);
        self::assertSame('%d товаров', $forms[PluralCategory::OTHER->value]);
    }

    public function testParseHeaderAttachedToEveryEntry(): void
    {
        $source = new FileSource(self::FIXTURE_PATH);
        $bag = (new PoParser())->parse($source, 'fr-FR');

        foreach ($bag as $entry) {
            $header = $entry->metadata()['po-header'] ?? null;
            self::assertIsArray($header);
            self::assertSame('fr_FR', $header['Language'] ?? null);
            self::assertSame('nplurals=2; plural=(n > 1);', $header['Plural-Forms'] ?? null);
        }
    }

    public function testParseAttachesAllCommentMetadata(): void
    {
        $source = new FileSource(self::FIXTURE_PATH);
        $bag = (new PoParser())->parse($source, 'fr-FR');

        $entry = $bag->get('Hello %name%');
        self::assertSame(["Greeting shown on the dashboard."], $entry->metadata()['comments']);
        self::assertSame(
            ["Placeholder %name% is the logged-in user's display name."],
            $entry->metadata()['extracted'],
        );
        self::assertSame(['src/Dashboard.php:42'], $entry->metadata()['references']);
    }

    public function testParseSplitsMultipleReferencesOnTwoLines(): void
    {
        $source = new FileSource(self::FIXTURE_PATH);
        $bag = (new PoParser())->parse($source, 'fr-FR');

        $entry = $bag->get('Post', context: 'noun');
        self::assertSame(
            ['src/Dashboard.php:18', 'src/Dashboard.php:33'],
            $entry->metadata()['references'],
        );
        self::assertSame(['fuzzy', 'php-format'], $entry->metadata()['flags']);
    }

    public function testParseFixtureHasAllExpectedEntries(): void
    {
        $source = new FileSource(self::FIXTURE_PATH);
        $bag = (new PoParser())->parse($source, 'fr-FR');

        // Header is NOT an entry; every other id from the fixture is.
        // Fixture has 6 real entries: "Hello %name%", two "Post" (noun/verb),
        // the multi-line "Welcome…", the plural "One apple", and the
        // escape-sequence entry.
        self::assertCount(6, $bag);
        self::assertTrue($bag->has('Hello %name%'));
        self::assertTrue($bag->has('Post', context: 'noun'));
        self::assertTrue($bag->has('Post', context: 'verb'));
        self::assertTrue($bag->has('One apple'));
    }

    public function testParseUnrecognizedLineThrows(): void
    {
        $source = new StringSource("msgid \"x\"\nrandom garbage line");
        $this->expectException(ParserException::class);
        (new PoParser())->parse($source, 'en');
    }

    public function testParseStandaloneContinuationWithoutDirectiveThrows(): void
    {
        $source = new StringSource("\"orphan\"");
        $this->expectException(ParserException::class);
        (new PoParser())->parse($source, 'en');
    }

    public function testParseRespectsCustomDomain(): void
    {
        $source = new StringSource("msgid \"x\"\nmsgstr \"y\"");
        $bag = (new PoParser())->parse($source, 'en', 'admin');

        self::assertSame('admin', $bag->all()[0]->domain());
    }

    public function testParseStripsUtf8Bom(): void
    {
        $source = new StringSource("\xEF\xBB\xBFmsgid \"x\"\nmsgstr \"y\"");
        $bag = (new PoParser())->parse($source, 'en');

        self::assertSame('x', $bag->all()[0]->id());
    }

    public function testParseEscapeSequenceCarriageReturn(): void
    {
        $source = new StringSource('msgid "x"' . "\n" . 'msgstr "line1\rline2"');
        $bag = (new PoParser())->parse($source, 'en');

        self::assertSame("line1\rline2", $bag->all()[0]->content());
    }

    public function testParsePreviousMsgidAndObsoleteCommentsAreIgnored(): void
    {
        $source = new StringSource(
            <<<'PO'
            #| msgid "previous"
            #~ obsolete entry
            msgid "x"
            msgstr "y"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');

        self::assertCount(1, $bag);
        $entry = $bag->all()[0];
        self::assertArrayNotHasKey('comments', $entry->metadata());
    }

    public function testParseEmptyReferenceAndFlagCommentsAreIgnored(): void
    {
        $source = new StringSource(
            <<<'PO'
            #:
            #,
            msgid "x"
            msgstr "y"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');
        $entry = $bag->all()[0];

        self::assertArrayNotHasKey('references', $entry->metadata());
        self::assertArrayNotHasKey('flags', $entry->metadata());
    }

    public function testParseCommentOnlyBlockIsSkipped(): void
    {
        // A comment-only block (no msgid/msgstr) parses to id === null
        // and is silently dropped.
        $source = new StringSource(
            <<<'PO'
            # standalone comment with no message

            msgid "real"
            msgstr "value"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');

        self::assertCount(1, $bag);
        self::assertSame('real', $bag->all()[0]->id());
    }

    public function testParseHeaderWithMalformedLines(): void
    {
        // Header has a line without `:` and a line with empty key —
        // both must be silently ignored by parseHeader().
        $source = new StringSource(
            <<<'PO'
            msgid ""
            msgstr ""
            "Language: fr_FR\n"
            "broken-line-without-colon\n"
            ": value-with-empty-key\n"

            msgid "x"
            msgstr "y"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'fr-FR');
        $header = $bag->all()[0]->metadata()['po-header'] ?? [];

        self::assertSame('fr_FR', $header['Language'] ?? null);
        self::assertArrayNotHasKey('', $header);
    }

    public function testNoPluralFormsHeaderFallsBackToDefaultNplurals(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgid ""
            msgstr ""
            "Language: en\n"

            msgid "One"
            msgid_plural "Many"
            msgstr[0] "One"
            msgstr[1] "Many"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');
        $entry = $bag->get('One');
        $forms = $entry->pluralForms();

        self::assertSame('One', $forms[PluralCategory::ONE->value]);
        self::assertSame('Many', $forms[PluralCategory::OTHER->value]);
    }

    public function testMalformedNpluralsExpressionFallsBackToDefault(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgid ""
            msgstr ""
            "Plural-Forms: garbage with no nplurals declaration\n"

            msgid "One"
            msgid_plural "Many"
            msgstr[0] "One"
            msgstr[1] "Many"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');
        $forms = $bag->get('One')->pluralForms();

        self::assertSame('One', $forms[PluralCategory::ONE->value]);
        self::assertSame('Many', $forms[PluralCategory::OTHER->value]);
    }

    public function testOutOfRangeNpluralsValueFallsBackToDefault(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgid ""
            msgstr ""
            "Plural-Forms: nplurals=0; plural=0;\n"

            msgid "One"
            msgid_plural "Many"
            msgstr[0] "One"
            msgstr[1] "Many"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');
        $forms = $bag->get('One')->pluralForms();

        self::assertSame('One', $forms[PluralCategory::ONE->value]);
        self::assertSame('Many', $forms[PluralCategory::OTHER->value]);
    }

    public function testEmptyPluralMsgstrsYieldNoPluralForms(): void
    {
        $source = new StringSource(
            <<<'PO'
            msgid "One"
            msgid_plural "Many"
            msgstr[0] ""
            msgstr[1] ""
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');
        $entry = $bag->get('One');

        self::assertSame([], $entry->pluralForms());
    }

    public function testParseMultilineMsgctxt(): void
    {
        // msgctxt followed by continuation lines exercises the
        // 'context' branch of appendContinuation().
        $source = new StringSource(
            <<<'PO'
            msgctxt ""
            "long-"
            "context"
            msgid "Post"
            msgstr "Article"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'en');

        self::assertSame('Article', $bag->get('Post', context: 'long-context')->content());
    }

    public function testParseMultilineMsgidPlural(): void
    {
        // msgid_plural followed by continuation lines exercises the
        // 'plural' branch of appendContinuation().
        $source = new StringSource(
            <<<'PO'
            msgid "One"
            msgid_plural ""
            "Several "
            "Items"
            msgstr[0] "Un"
            msgstr[1] "Plusieurs articles"
            PO,
        );

        $bag = (new PoParser())->parse($source, 'fr-FR');
        $entry = $bag->get('One');

        self::assertSame('Several Items', $entry->metadata()['msgid_plural']);
    }

    public function testParseUnknownEscapeSequencePreservesBackslash(): void
    {
        // \x is unknown — the default branch of unescape() emits the
        // backslash followed by the literal next character.
        $source = new StringSource('msgid "x"' . "\n" . 'msgstr "ab\\xcd"');

        $bag = (new PoParser())->parse($source, 'en');

        self::assertSame('ab\\xcd', $bag->all()[0]->content());
    }

    public function testEmptyMsgidWithContextRaisesException(): void
    {
        // msgid "" with a non-null context is NOT a header (isHeaderBlock
        // requires context to be null/empty) → buildEntry sees an empty id.
        $source = new StringSource(
            <<<'PO'
            msgctxt "ctx"
            msgid ""
            msgstr "value"
            PO,
        );

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('non-header entry with empty msgid');
        (new PoParser())->parse($source, 'en');
    }

    public function testBlankLinesMeanNothing(): void
    {
        $po = "msgid \"a\"\nmsgstr \"A\"\nmsgid \"b\"\nmsgstr \"B\"\n#, fuzzy\nmsgid \"c\"\n\nmsgstr \"C\"\n\n"
            . "# note\n\nmsgctxt \"x\"\nmsgid \"d\"\nmsgstr \"\"\n\n  \"D\"\nmsgctxt \"y\"\nmsgid \"d\"\nmsgstr \"E\"\n";
        $bag = (new PoParser())->parse(new StringSource($po), 'fr');

        self::assertCount(5, $bag);
        self::assertSame('A', $bag->get('a')->content());
        self::assertSame('B', $bag->get('b')->content());
        self::assertSame('C', $bag->get('c')->content());
        self::assertSame(['fuzzy'], $bag->get('c')->metadata()['flags']);
        self::assertSame('D', $bag->get('d', context: 'x')->content());
        self::assertSame(['note'], $bag->get('d', context: 'x')->metadata()['comments']);
        self::assertSame('E', $bag->get('d', context: 'y')->content());
    }

    public function testCommentsOfAnObsoleteEntryDoNotLeak(): void
    {
        $po = "#, fuzzy\n#~ msgid \"old\"\n#~ msgstr \"vieux\"\n\nmsgid \"a\"\nmsgstr \"A\"\n";

        self::assertSame([], (new PoParser())->parse(new StringSource($po), 'fr')->get('a')->metadata());
    }

    public function testTranslationWithoutMsgidIsRejected(): void
    {
        $this->expectException(ParserException::class);
        (new PoParser())->parse(new StringSource("msgstr \"lost\"\n"), 'fr');
    }

    public function testDeclaredCharsetIsConverted(): void
    {
        $po = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=ISO-8859-1\\n\"\n\nmsgid \"summer\"\nmsgstr \"\xE9t\xE9\"\n";
        $entry = (new PoParser())->parse(new StringSource($po), 'fr')->get('summer');

        self::assertSame('été', $entry->content());
        self::assertSame(['Content-Type' => 'text/plain; charset=UTF-8'], $entry->metadata()['po-header']);
    }

    public function testLongRunOfBlankLinesIsReadInLinearTime(): void
    {
        $start = hrtime(true);
        $bag = (new PoParser())->parse(new StringSource(str_repeat("\n", 200_000) . "msgid \"a\"\nmsgstr \"A\"\n"), 'fr');

        self::assertSame('A', $bag->get('a')->content());
        self::assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
    }

    public function testInvalidEncodingIsRejected(): void
    {
        $sources = [
            "msgid \"a\"\nmsgstr \"\xE9\"\n",
            "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=KLINGON-1\\n\"\n",
        ];
        foreach ($sources as $po) {
            try {
                (new PoParser())->parse(new StringSource($po), 'fr');
                self::fail('The encoding must be rejected.');
            } catch (ParserException $e) {
                self::assertMatchesRegularExpression('/UTF-8/', $e->getMessage());
            }
        }
    }

    public function testLongTextIsReadInLinearTime(): void
    {
        $po = "msgid \"a\"\nmsgstr \"\"\n" . str_repeat("\"0123456789\"\n", 200_000);
        $start = hrtime(true);
        $entry = (new PoParser())->parse(new StringSource($po), 'fr')->get('a');

        self::assertSame(2_000_000, strlen($entry->content()));
        self::assertLessThan(5.0, (hrtime(true) - $start) / 1e9, 'took 13 s when quadratic');
    }
}
