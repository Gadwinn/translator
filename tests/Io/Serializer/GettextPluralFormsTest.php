<?php

declare(strict_types=1);

namespace G\Translator\Tests\Io\Serializer;

use G\Translator\Io\Serializer\GettextPluralForms;
use G\Translator\Runtime\Plural\Gettext\ExpressionParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks the header written for each language against the categories
 * computed from the CLDR `plurals.xml` file.
 */
#[CoversClass(GettextPluralForms::class)]
final class GettextPluralFormsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<int>, list<string>}>
     */
    public static function cldrLocales(): iterable
    {
        /** @var array{samples: list<int>, expected: list<string>, locales: array<string, int>} $data */
        $data = json_decode(
            (string) file_get_contents(__DIR__ . '/../../Fixtures/cldr-integer-plurals.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach ($data['locales'] as $locale => $signature) {
            yield $locale => [$locale, $data['samples'], explode(' ', $data['expected'][$signature])];
        }
    }

    /**
     * @param list<int> $samples
     * @param list<string> $expected
     */
    #[DataProvider('cldrLocales')]
    public function testHeaderMatchesCldr(string $locale, array $samples, array $expected): void
    {
        $forms = GettextPluralForms::forLocale($locale, ['many']);
        self::assertTrue($forms->known);
        self::assertSame(1, preg_match('/^nplurals=(\d); plural=(.+);$/', $forms->header(), $match));
        self::assertCount((int) $match[1], $forms->categories);

        $expression = ExpressionParser::parse($match[2]);
        $actual = array_map(static fn (int $n): string => $forms->categories[$expression->evaluate($n)], $samples);
        self::assertSame($expected, $actual);
    }

    public function testShortRuleWithoutTheManyForm(): void
    {
        self::assertSame('nplurals=2; plural=(n > 1);', GettextPluralForms::forLocale('fr_CA')->header());
        self::assertSame('nplurals=2; plural=(n != 1);', GettextPluralForms::forLocale('pt_PT')->header());
        self::assertSame(['one', 'many', 'other'], GettextPluralForms::forLocale('es', ['many'])->categories);
    }

    public function testUnknownLanguage(): void
    {
        $forms = GettextPluralForms::forLocale('oc');
        self::assertFalse($forms->known);
        self::assertSame('nplurals=2; plural=(n != 1);', $forms->header());
    }

    public function testMatchesIgnoresSpacingAndParentheses(): void
    {
        self::assertTrue(GettextPluralForms::forLocale('fr')->matches('nplurals=2; plural=n>1;'));
        self::assertFalse(GettextPluralForms::forLocale('fr')->matches('nplurals=2; plural=n!=1;'));
    }
}
