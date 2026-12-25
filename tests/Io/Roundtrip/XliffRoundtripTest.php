<?php

declare(strict_types=1);

namespace G\Translator\Tests\Io\Roundtrip;

use G\Translator\Bag\TranslationBag;
use G\Translator\Bag\TranslationBagInterface;
use G\Translator\Bag\TranslationEntry;
use G\Translator\Exception\Bag\DuplicateEntryException;
use G\Translator\Exception\Io\ParserException;
use G\Translator\Exception\Io\SerializerException;
use G\Translator\Io\Parser\XliffParser;
use G\Translator\Io\Serializer\XliffSerializer;
use G\Translator\Io\Source\StringSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(XliffParser::class)]
#[CoversClass(XliffSerializer::class)]
final class XliffRoundtripTest extends TestCase
{
    private const string XLIFF_12 = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
          <file source-language="en" target-language="fr-FR" datatype="plaintext" original="messages">
            <body>
              <trans-unit id="hello">
                <source>Hello</source>
                <target>Bonjour</target>
                <note>Greeting on dashboard</note>
              </trans-unit>
              <trans-unit id="bye">
                <source>Goodbye</source>
                <target>Au revoir</target>
              </trans-unit>
            </body>
          </file>
        </xliff>
        XML;

    private const string XLIFF_20 = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <xliff version="2.0" xmlns="urn:oasis:names:tc:xliff:document:2.0" srcLang="en" trgLang="fr-FR">
          <file id="messages">
            <unit id="hello">
              <notes>
                <note>Greeting on dashboard</note>
              </notes>
              <segment>
                <source>Hello</source>
                <target>Bonjour</target>
              </segment>
            </unit>
            <unit id="bye">
              <segment>
                <source>Goodbye</source>
                <target>Au revoir</target>
              </segment>
            </unit>
          </file>
        </xliff>
        XML;

    public function testParse12(): void
    {
        $bag = (new XliffParser())->parse(new StringSource(self::XLIFF_12), 'fr-FR');

        self::assertCount(2, $bag);
        self::assertSame('Bonjour', $bag->get('hello')->content());
        self::assertSame('Au revoir', $bag->get('bye')->content());
        self::assertSame('1.2', $bag->get('hello')->metadata()['xliff-version']);
        self::assertSame(['Greeting on dashboard'], $bag->get('hello')->metadata()['notes']);
    }

    public function testParse20(): void
    {
        $bag = (new XliffParser())->parse(new StringSource(self::XLIFF_20), 'fr-FR');

        self::assertCount(2, $bag);
        self::assertSame('Bonjour', $bag->get('hello')->content());
        self::assertSame('2.0', $bag->get('hello')->metadata()['xliff-version']);
        self::assertSame(['Greeting on dashboard'], $bag->get('hello')->metadata()['notes']);
    }

    public function testRoundtrip12PreservesVersionAndNotes(): void
    {
        $bag1 = (new XliffParser())->parse(new StringSource(self::XLIFF_12), 'fr-FR');
        $serialized = (new XliffSerializer())->serialize($bag1);

        self::assertStringContainsString('version="1.2"', $serialized);
        self::assertStringContainsString('urn:oasis:names:tc:xliff:document:1.2', $serialized);

        $bag2 = (new XliffParser())->parse(new StringSource($serialized), 'fr-FR');
        self::assertSame($bag1->get('hello')->content(), $bag2->get('hello')->content());
        self::assertSame('1.2', $bag2->get('hello')->metadata()['xliff-version']);
        self::assertSame(['Greeting on dashboard'], $bag2->get('hello')->metadata()['notes']);
    }

    public function testRoundtrip20PreservesVersionAndNotes(): void
    {
        $bag1 = (new XliffParser())->parse(new StringSource(self::XLIFF_20), 'fr-FR');
        $serialized = (new XliffSerializer())->serialize($bag1);

        self::assertStringContainsString('version="2.0"', $serialized);
        self::assertStringContainsString('urn:oasis:names:tc:xliff:document:2.0', $serialized);

        $bag2 = (new XliffParser())->parse(new StringSource($serialized), 'fr-FR');
        self::assertSame($bag1->get('hello')->content(), $bag2->get('hello')->content());
        self::assertSame('2.0', $bag2->get('hello')->metadata()['xliff-version']);
    }

    public function testEmptyBagSerializesAsValidXliffDocument(): void
    {
        $bag = new TranslationBag('fr-FR');
        $out = (new XliffSerializer())->serialize($bag);

        self::assertStringContainsString('<?xml', $out);
        self::assertStringContainsString('version="1.2"', $out, 'Default version is 1.2');
        // Output is parseable round-trip — even empty.
        $reparsed = (new XliffParser())->parse(new StringSource($out), 'fr-FR');
        self::assertCount(0, $reparsed);
    }

    public function testInvalidXmlIsRejected(): void
    {
        $this->expectException(ParserException::class);
        (new XliffParser())->parse(new StringSource('<not closed'), 'fr-FR');
    }

    public function testWrongRootElementIsRejected(): void
    {
        $this->expectException(ParserException::class);
        (new XliffParser())->parse(
            new StringSource('<?xml version="1.0"?><not-xliff/>'),
            'fr-FR',
        );
    }

    public function testUnsupportedVersionIsRejected(): void
    {
        $this->expectException(ParserException::class);
        (new XliffParser())->parse(
            new StringSource('<?xml version="1.0"?><xliff version="3.0"/>'),
            'fr-FR',
        );
    }

    public function testSerializerDefaultsToVersion12WhenNoMetadataPresent(): void
    {
        $bag = new TranslationBag('en');
        $bag->add(new TranslationEntry(id: 'hello', content: 'Hello'));

        $out = (new XliffSerializer())->serialize($bag);
        self::assertStringContainsString('version="1.2"', $out);
        self::assertStringContainsString('<trans-unit id="hello" resname="hello">', $out);
        self::assertStringContainsString('<source>hello</source>', $out);
        self::assertStringContainsString('<target>Hello</target>', $out);
    }

    public function testEmptyXliffContentReturnsEmptyBag(): void
    {
        $bag = (new XliffParser())->parse(new StringSource(''), 'fr-FR');
        self::assertCount(0, $bag);
    }

    public function testParserFormat(): void
    {
        self::assertSame(\G\Translator\Enum\Format::XLIFF, (new XliffParser())->format());
    }

    public function testSerializerFormat(): void
    {
        self::assertSame(\G\Translator\Enum\Format::XLIFF, (new XliffSerializer())->format());
    }

    public function testTransUnitWithoutIdOrResnameIsSkipped(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
              <file source-language="en" target-language="fr-FR" datatype="plaintext" original="messages">
                <body>
                  <trans-unit>
                    <source>No id here</source>
                    <target>Pas d'id</target>
                  </trans-unit>
                  <trans-unit id="hello">
                    <source>Hello</source>
                    <target>Bonjour</target>
                  </trans-unit>
                </body>
              </file>
            </xliff>
            XML;

        $bag = (new XliffParser())->parse(new StringSource($xml), 'fr-FR');
        self::assertCount(1, $bag);
        self::assertSame('Bonjour', $bag->get('hello')->content());
    }

    public function testXliff20UnitMissingIdThrows(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <xliff version="2.0" xmlns="urn:oasis:names:tc:xliff:document:2.0" srcLang="en" trgLang="fr-FR">
              <file id="messages">
                <unit>
                  <segment>
                    <source>Hello</source>
                    <target>Bonjour</target>
                  </segment>
                </unit>
              </file>
            </xliff>
            XML;

        $this->expectException(ParserException::class);
        (new XliffParser())->parse(new StringSource($xml), 'fr-FR');
    }

    public function testTransUnitWithoutSourceChildStillCreatesEntry(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
              <file source-language="en" target-language="fr-FR" datatype="plaintext" original="messages">
                <body>
                  <trans-unit id="hello">
                    <target>Bonjour</target>
                  </trans-unit>
                </body>
              </file>
            </xliff>
            XML;

        $bag = (new XliffParser())->parse(new StringSource($xml), 'fr-FR');
        self::assertCount(1, $bag);
        self::assertSame('Bonjour', $bag->get('hello')->content());
    }

    public function testResnameIsTheKeyInXliff12(): void
    {
        // Symfony writes a hash as id and the message key as resname
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
              <file source-language="en" target-language="fr" datatype="plaintext" original="messages">
                <body>
                  <trans-unit id="a1b2c3" resname="app.title">
                    <source>app.title</source>
                    <target>Titre</target>
                  </trans-unit>
                </body>
              </file>
            </xliff>
            XML;

        $bag = (new XliffParser())->parse(new StringSource($xml), 'fr');
        self::assertSame('Titre', $bag->get('app.title')->content());
    }

    public function testNameIsTheKeyInXliff20(): void
    {
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <xliff version="2.0" xmlns="urn:oasis:names:tc:xliff:document:2.0" srcLang="en" trgLang="fr">
              <file id="messages">
                <unit id="u1" name="Hello world">
                  <segment>
                    <source>Hello world</source>
                    <target>Bonjour le monde</target>
                  </segment>
                </unit>
              </file>
            </xliff>
            XML;

        $bag = (new XliffParser())->parse(new StringSource($xml), 'fr');
        self::assertSame('Bonjour le monde', $bag->get('Hello world')->content());
    }

    public function testXliff20UnitIdIsAValidNmtoken(): void
    {
        $bag = new TranslationBag('fr');
        $bag->add(new TranslationEntry(
            id: 'Hello world',
            content: 'Bonjour le monde',
            metadata: ['xliff-version' => XliffParser::VERSION_2_0],
        ));

        $out = (new XliffSerializer())->serialize($bag);
        self::assertMatchesRegularExpression('/<unit id="u[0-9a-f]{32}" name="Hello world">/', $out);

        $reparsed = (new XliffParser())->parse(new StringSource($out), 'fr');
        self::assertSame('Bonjour le monde', $reparsed->get('Hello world')->content());
    }

    public function testFileIsNamedAfterTheDomain(): void
    {
        $bag = new TranslationBag('fr');
        $bag->add(new TranslationEntry(id: 'hello', content: 'Bonjour', domain: 'validators'));

        $out = (new XliffSerializer())->serialize($bag, 'validators');
        self::assertStringContainsString('original="validators"', $out);
    }

    public function testDuplicateIdsAreRejected(): void
    {
        $bag = new TranslationBag('fr');
        $bag->add(new TranslationEntry(id: 'open', content: 'Ouvrir', context: 'verb'));
        $bag->add(new TranslationEntry(id: 'open', content: 'Ouvert', context: 'adjective'));

        $this->expectException(SerializerException::class);
        (new XliffSerializer())->serialize($bag);
    }

    public function testForbiddenControlCharactersAreRejected(): void
    {
        $bag = new TranslationBag('fr');
        $bag->add(new TranslationEntry(id: 'k', content: "bell\x07"));

        $this->expectException(SerializerException::class);
        (new XliffSerializer())->serialize($bag);
    }

    public function testSourceLanguageIsKeptOnRoundtrip(): void
    {
        $xml12 = str_replace('source-language="en"', 'source-language="fr-FR"', self::XLIFF_12);
        $xml20 = str_replace('srcLang="en"', 'srcLang="de"', self::XLIFF_20);

        $out12 = (new XliffSerializer())->serialize((new XliffParser())->parse(new StringSource($xml12), 'es'));
        $out20 = (new XliffSerializer())->serialize((new XliffParser())->parse(new StringSource($xml20), 'es'));

        self::assertStringContainsString('source-language="fr-FR"', $out12);
        self::assertStringContainsString('srcLang="de"', $out20);
    }

    public function testSourceLanguageGivenToTheSerializerWins(): void
    {
        $bag = (new XliffParser())->parse(new StringSource(self::XLIFF_12), 'fr-FR');

        $out = (new XliffSerializer(sourceLocale: 'it'))->serialize($bag);
        self::assertStringContainsString('source-language="it"', $out);
    }

    public function testSourceLanguageDefaultsToEnglish(): void
    {
        $bag = new TranslationBag('fr');
        $bag->add(new TranslationEntry(id: 'hello', content: 'Bonjour'));

        self::assertStringContainsString('source-language="en"', (new XliffSerializer())->serialize($bag));
    }

    private static function parse12(string $body): TranslationBagInterface
    {
        return (new XliffParser())->parse(new StringSource('<xliff version="1.2">' . $body . '</xliff>'), 'fr');
    }

    private static function parse20(string $body): TranslationBagInterface
    {
        return (new XliffParser())->parse(new StringSource('<xliff version="2.0">' . $body . '</xliff>'), 'fr');
    }

    public function testUnitsInsideGroups(): void
    {
        $unit = '<trans-unit id="%1$s"><target>%1$s</target></trans-unit>';
        $bag = self::parse12('<file><body>' . sprintf($unit, 'a') . '<group>' . sprintf($unit, 'b')
            . '<group>' . sprintf($unit, 'c') . '</group></group></body></file>');
        self::assertCount(3, $bag);

        $bag = self::parse20('<file id="f"><group id="g"><group id="h"><unit id="d"><segment><source>D</source>'
            . '<target>dé</target></segment></unit></group></group></file>');
        self::assertSame('dé', $bag->get('d')->content());
    }

    public function testSegmentsAreJoined(): void
    {
        $bag = self::parse20('<file id="f"><unit id="a"><segment><source>One.</source><target>Un.</target></segment>'
            . '<ignorable><source> </source></ignorable>'
            . '<segment><source>Two.</source><target>Deux.</target></segment></unit>'
            . '<unit id="b"><segment><source>One. </source><target>Un. </target></segment>'
            . '<segment><source>Two.</source></segment></unit></file>');

        self::assertSame('Un. Deux.', $bag->get('a')->content());
        self::assertSame('One. Two.', $bag->get('a')->metadata()['source']);
        self::assertSame('', $bag->get('b')->content(), 'half a sentence is not a translation');
        self::assertSame('One. Two.', $bag->get('b')->metadata()['source']);
    }

    public function testInlineElementsAreNotLost(): void
    {
        $bag = self::parse12('<file><body><trans-unit id="a"><target>Salut <x id="INTERPOLATION"/> '
            . '<x id="N" equiv-text="{{ n }}"/> <g id="1">gras<!-- no --></g><![CDATA[ & ]]>!</target></trans-unit>'
            . '</body></file>');

        self::assertSame('Salut <x id="INTERPOLATION"/> {{ n }} gras & !', $bag->get('a')->content());
    }

    public function testEmptyWrapperIsEmpty(): void
    {
        $bag = self::parse12('<file><body><trans-unit id="a"><target>Salut<g id="1"/><mrk mtype="seg"></mrk>!</target>'
            . '</trans-unit></body></file>');

        self::assertSame('Salut!', $bag->get('a')->content());
    }

    public function testSameIdInTwoFiles(): void
    {
        $file = '<file><body><trans-unit id="ok"><target>%s</target></trans-unit></body></file>';
        self::assertCount(1, self::parse12(sprintf($file, 'OK') . sprintf($file, 'OK')));

        $this->expectException(DuplicateEntryException::class);
        self::parse12(sprintf($file, 'OK') . sprintf($file, 'Valider'));
    }

    public function testDocumentTypeIsRejected(): void
    {
        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('DOCTYPE');
        (new XliffParser())->parse(
            new StringSource('<!DOCTYPE x [<!ENTITY e "boom">]><xliff version="1.2"/>'),
            'fr',
        );
    }

    public function testXmlErrorIsExplained(): void
    {
        $this->expectException(ParserException::class);
        $this->expectExceptionMessageMatches('/mismatch.*line 2/');
        (new XliffParser())->parse(new StringSource("<xliff version=\"1.2\">\n</file>"), 'fr');
    }

    public function testUtf16File(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-16"?><xliff version="1.2"><file><body><trans-unit id="a">'
            . '<target>été</target></trans-unit></body></file></xliff>' . "\n";
        $utf16 = "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');

        self::assertSame('été', (new XliffParser())->parse(new StringSource($utf16), 'fr')->get('a')->content());
    }

    public function testInvalidUtf8AndNonCharactersAreRejected(): void
    {
        foreach (["\xE9t\xE9", "a\u{FFFE}"] as $content) {
            $bag = new TranslationBag('fr');
            $bag->add(new TranslationEntry(id: 'k', content: $content));
            try {
                (new XliffSerializer())->serialize($bag);
                self::fail('The file would not be readable.');
            } catch (SerializerException $e) {
                self::assertStringContainsString('"k"', $e->getMessage());
            }
        }
    }
}
