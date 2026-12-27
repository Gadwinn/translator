<?php

declare(strict_types=1);

namespace G\Translator\Tests\Runtime;

use G\Translator\Bag\TranslationBag;
use G\Translator\Bag\TranslationEntry;
use G\Translator\Enum\PluralCategory;
use G\Translator\Exception\Runtime\MissingTranslationException;
use G\Translator\Exception\Runtime\PluralResolutionException;
use G\Translator\Io\Parser\PoParser;
use G\Translator\Io\Source\StringSource;
use G\Translator\Runtime\BagRegistry;
use G\Translator\Runtime\LocaleFallback;
use G\Translator\Runtime\Translator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Translator::class)]
final class TranslatorTest extends TestCase
{
    private BagRegistry $registry;
    private LocaleFallback $fallback;
    private Translator $translator;

    protected function setUp(): void
    {
        $this->registry = new BagRegistry();

        $french = new TranslationBag('fr-FR');
        $french->add(new TranslationEntry(id: 'Hello %name%', content: 'Bonjour %name%'));
        $french->add(new TranslationEntry(id: 'plain', content: 'simple'));
        $french->add(new TranslationEntry(id: 'Post', context: 'noun', content: 'Article'));
        $french->add(new TranslationEntry(id: 'Post', context: 'verb', content: 'Publier'));
        $french->add(new TranslationEntry(id: 'Welcome', domain: 'admin', content: 'Bienvenue admin'));
        $french->add(new TranslationEntry(
            id: 'One apple',
            content: 'One apple',
            pluralForms: [
                PluralCategory::ONE->value   => 'Une pomme',
                PluralCategory::OTHER->value => '{count} pommes',
            ],
        ));

        $english = new TranslationBag('en');
        $english->add(new TranslationEntry(id: 'fallback.only', content: 'EN fallback'));

        $this->registry->register('fr-FR', $french);
        $this->registry->register('en', $english);

        $this->fallback = new LocaleFallback('fr-FR');
        $this->fallback->setChain(['en']);

        $this->translator = new Translator($this->registry, $this->fallback);
    }

    public function testTransResolvesFromPrimaryLocale(): void
    {
        self::assertSame('simple', $this->translator->trans('plain'));
    }

    public function testTransHydratesPlaceholders(): void
    {
        self::assertSame(
            'Bonjour Alice',
            $this->translator->trans('Hello %name%', params: ['name' => 'Alice']),
        );
    }

    public function testTransDistinguishesContexts(): void
    {
        self::assertSame('Article', $this->translator->trans('Post', context: 'noun'));
        self::assertSame('Publier', $this->translator->trans('Post', context: 'verb'));
    }

    public function testTransRespectsDomain(): void
    {
        self::assertSame(
            'Bienvenue admin',
            $this->translator->trans('Welcome', domain: 'admin'),
        );
    }

    public function testTransFallsThroughChainToEnglish(): void
    {
        // 'fallback.only' exists in en bag but not in fr-FR bag.
        self::assertSame('EN fallback', $this->translator->trans('fallback.only'));
    }

    public function testTransReturnsIdInLenientModeWhenMissing(): void
    {
        self::assertSame('absent.key', $this->translator->trans('absent.key'));
    }

    public function testTransThrowsInStrictModeWhenMissing(): void
    {
        $this->translator->setStrict(true);
        self::assertTrue($this->translator->isStrict());

        $this->expectException(MissingTranslationException::class);
        $this->translator->trans('absent.key');
    }

    public function testTransLocaleOverrideUsesNewPrimary(): void
    {
        $bag = new TranslationBag('de');
        $bag->add(new TranslationEntry(id: 'hello', content: 'Hallo'));
        $this->registry->register('de', $bag);

        self::assertSame('Hallo', $this->translator->trans('hello', locale: 'de'));
    }

    public function testPluralPicksOneForCountOne(): void
    {
        self::assertSame(
            'Une pomme',
            $this->translator->plural('One apple', '%count% apples', 1),
        );
    }

    public function testPluralInjectsCountAutomatically(): void
    {
        self::assertSame(
            '5 pommes',
            $this->translator->plural('One apple', '%count% apples', 5),
        );
    }

    public function testPluralRespectsCallerProvidedCount(): void
    {
        // Caller-provided 'count' wins over auto-injection.
        self::assertSame(
            '5 000 pommes',
            $this->translator->plural(
                id:     'One apple',
                plural: '%count% apples',
                count:  5000,
                params: ['count' => '5 000'],
            ),
        );
    }

    public function testPluralFallbackUsesIdForCountOne(): void
    {
        $out = $this->translator->plural('singular id', '{count} plural id', 1);
        self::assertSame('singular id', $out);
    }

    public function testPluralFallbackUsesPluralForOtherCounts(): void
    {
        $out = $this->translator->plural('singular id', '{count} plural id', 5);
        self::assertSame('5 plural id', $out);
    }

    public function testPluralFallbackDoesNotInjectIntoPositional(): void
    {
        // Positional %d is NOT auto-filled: the caller must provide it.
        $out = $this->translator->plural('Singular %d', 'Plural %d', 5);
        // Auto-injection only targets %count% / {count}; '%d' is untouched.
        self::assertSame('Plural %d', $out);
    }

    public function testPluralFallbackInjectsIntoBraceCount(): void
    {
        $out = $this->translator->plural('one', '{count} items', 3);
        self::assertSame('3 items', $out);
    }

    public function testSetLocaleUpdatesUnderlyingFallback(): void
    {
        $this->translator->setLocale('en');
        self::assertSame('en', $this->translator->locale());
    }

    public function testStrictModeToggle(): void
    {
        self::assertFalse($this->translator->isStrict());
        $this->translator->setStrict(true);
        self::assertTrue($this->translator->isStrict());
        $this->translator->setStrict(false);
        self::assertFalse($this->translator->isStrict());
    }

    public function testEmptyTranslationFallsThroughTheChain(): void
    {
        $this->registry->get('fr-FR')->add(new TranslationEntry(id: 'Not yet', content: ''));
        $this->registry->get('fr-FR')->add(new TranslationEntry(id: 'Nowhere', content: ''));
        $this->registry->get('en')->add(new TranslationEntry(id: 'Not yet', content: 'EN value'));

        self::assertSame('EN value', $this->translator->trans('Not yet'));
        self::assertSame('Nowhere', $this->translator->trans('Nowhere'), 'the msgid, as gettext does');

        $this->translator->setStrict(true);
        $this->expectException(MissingTranslationException::class);
        $this->translator->trans('Nowhere');
    }

    public function testEmptyPluralFallsThroughTheChain(): void
    {
        $empty = [PluralCategory::ONE->value => '', PluralCategory::OTHER->value => ''];
        $this->registry->get('fr-FR')->add(new TranslationEntry(id: 'a day', pluralForms: $empty));
        $this->registry->get('en')->add(new TranslationEntry(
            id: 'a day',
            pluralForms: [PluralCategory::ONE->value => 'one day', PluralCategory::OTHER->value => '{count} days'],
        ));

        self::assertSame('3 days', $this->translator->plural('a day', 'days', 3));
        self::assertSame('0 days', $this->translator->plural('a day', 'days', 0), 'English rule, not the French one');
    }

    public function testFuzzyEntriesAreNotUsed(): void
    {
        $po = "#, fuzzy, c-format\nmsgid \"Delete\"\nmsgstr \"Enregistrer\"\n\nmsgid \"Save\"\nmsgstr \"Enregistrer\"\n";
        $registry = new BagRegistry();
        $registry->register('fr', (new PoParser())->parse(new StringSource($po), 'fr'));
        $translator = new Translator($registry, new LocaleFallback('fr'));

        self::assertSame('Delete', $translator->trans('Delete'));
        self::assertSame('Enregistrer', $translator->trans('Save'));
    }

    public function testPluralOfALanguageWithoutRule(): void
    {
        $bag = new TranslationBag('oc');
        $bag->add(new TranslationEntry(
            id: 'a day',
            pluralForms: [PluralCategory::ONE->value => 'un jorn', PluralCategory::OTHER->value => '{count} jorns'],
        ));
        $registry = new BagRegistry();
        $registry->register('oc', $bag);
        $translator = new Translator($registry, new LocaleFallback('oc'));

        self::assertSame('un jorn', $translator->plural('a day', 'days', 1));
        self::assertSame('2 jorns', $translator->plural('a day', 'days', 2));

        $translator->setStrict(true);
        $this->expectException(PluralResolutionException::class);
        $translator->plural('a day', 'days', 2);
    }

    public function testHostilePluralHeaderDoesNotBreakThePage(): void
    {
        $expressions = [
            '9223372036854775807+n',
            '(-9223372036854775807-1)/-n',
            '-(-9223372036854775807-n)',
            'n*9223372036854775807*2',
            implode('+', array_fill(0, 20000, 'n')),
            str_repeat('(', 20000) . 'n' . str_repeat(')', 20000),
        ];
        foreach ($expressions as $expression) {
            $po = 'msgid ""' . "\n" . 'msgstr "Plural-Forms: nplurals=2; plural=' . $expression . ';\\n"' . "\n\n"
                . 'msgid "a"' . "\n" . 'msgid_plural "b"' . "\n" . 'msgstr[0] "un"' . "\n" . 'msgstr[1] "deux"' . "\n";
            $registry = new BagRegistry();
            $registry->register('en', (new PoParser())->parse(new StringSource($po), 'en'));
            $translator = new Translator($registry, new LocaleFallback('en'));

            self::assertSame('un', $translator->plural('a', 'b', 1), substr($expression, 0, 40));
        }
    }

    public function testPluralLocaleOverride(): void
    {
        $bag = new TranslationBag('de');
        $bag->add(new TranslationEntry(
            id: 'item',
            content: 'item',
            pluralForms: [
                PluralCategory::ONE->value   => 'ein Element',
                PluralCategory::OTHER->value => '{count} Elemente',
            ],
        ));
        $this->registry->register('de', $bag);

        $out = $this->translator->plural('item', '{count} items', 1, locale: 'de');
        self::assertSame('ein Element', $out);
    }

    public function testPluralThrowsInStrictModeWithUnmatchedForms(): void
    {
        $french = $this->registry->get('fr-FR');
        $french->add(new TranslationEntry(
            id: 'empty.other',
            content: 'empty.other',
            pluralForms: [PluralCategory::OTHER->value => ''],  // other present but empty
        ));

        $this->translator->setStrict(true);
        $this->expectException(MissingTranslationException::class);
        // count=1 → ONE for French, not in forms; OTHER present but empty → null → strict throws
        $this->translator->plural('empty.other', '{count} elements', 1);
    }

    public function testTransSkipsUnregisteredLocaleInChain(): void
    {
        // 'zz' is a valid locale format but has no bag registered
        $fallback = new LocaleFallback('zz');
        $fallback->setChain(['fr-FR']);
        $translator = new Translator($this->registry, $fallback);

        // findEntry tries 'zz' first (bag=null → continue), then 'fr-FR' (found)
        self::assertSame('simple', $translator->trans('plain'));
    }

    public function testPluralUsesTheRulesOfTheLocaleTheEntryWasFoundIn(): void
    {
        // Only English knows this message: French puts 0 in "one", English in "other".
        $english = $this->registry->find('en');
        self::assertNotNull($english);
        $english->add(new TranslationEntry(
            id: 'One file',
            content: 'One file',
            pluralForms: [
                PluralCategory::ONE->value   => 'One file',
                PluralCategory::OTHER->value => '{count} files',
            ],
        ));

        self::assertSame('0 files', $this->translator->plural('One file', '{count} files', 0));
        self::assertSame('One file', $this->translator->plural('One file', '{count} files', 1));
    }

    public function testPluralFollowsThePluralFormsHeaderOfAPoFile(): void
    {
        // Slovenian has four forms in gettext order one, two, few, other;
        // the CLDR rules alone would pick the wrong msgstr for 2.
        $po = <<<'PO'
            msgid ""
            msgstr ""
            "Plural-Forms: nplurals=4; plural=(n%100==1 ? 0 : n%100==2 ? 1 : n%100==3 || n%100==4 ? 2 : 3);\n"

            msgid "One file"
            msgid_plural "%count% files"
            msgstr[0] "%count% datoteka"
            msgstr[1] "%count% datoteki"
            msgstr[2] "%count% datoteke"
            msgstr[3] "%count% datotek"
            PO;

        $registry = new BagRegistry();
        $registry->register('sl', (new PoParser())->parse(new StringSource($po, extension: 'po'), 'sl'));
        $translator = new Translator($registry, new LocaleFallback('sl'));

        self::assertSame('1 datoteka', $translator->plural('One file', '%count% files', 1));
        self::assertSame('2 datoteki', $translator->plural('One file', '%count% files', 2));
        self::assertSame('3 datoteke', $translator->plural('One file', '%count% files', 3));
        self::assertSame('5 datotek', $translator->plural('One file', '%count% files', 5));
    }

    public function testPluralUsesContentWhenNoFormsAreDefined(): void
    {
        // 'plain' entry has content='simple' and no plural forms
        $out = $this->translator->plural('plain', 'simples', 1);
        self::assertSame('simple', $out);
    }

    public function testPluralFallsBackToOtherWhenCategoryFormMissing(): void
    {
        $french = $this->registry->get('fr-FR');
        $french->add(new TranslationEntry(
            id: 'other.only',
            content: 'other.only',
            pluralForms: [PluralCategory::OTHER->value => '{count} éléments'],
        ));

        // count=1 → French resolves to ONE, absent from forms → falls back to OTHER
        $out = $this->translator->plural('other.only', '{count} elements', 1);
        self::assertSame('1 éléments', $out);
    }
}
