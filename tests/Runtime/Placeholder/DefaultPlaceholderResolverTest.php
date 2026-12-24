<?php

declare(strict_types=1);

namespace G\Translator\Tests\Runtime\Placeholder;

use G\Translator\Exception\Runtime\InvalidPlaceholderValueException;
use G\Translator\Runtime\Placeholder\DefaultPlaceholderResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Stringable;

#[CoversClass(DefaultPlaceholderResolver::class)]
final class DefaultPlaceholderResolverTest extends TestCase
{
    private DefaultPlaceholderResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new DefaultPlaceholderResolver();
    }

    public function testReturnsEmptyStringAsIs(): void
    {
        self::assertSame('', $this->resolver->resolve('', ['x' => 1]));
    }

    public function testNoPlaceholdersReturnsVerbatim(): void
    {
        self::assertSame('Hello world', $this->resolver->resolve('Hello world', []));
    }

    public function testPercentNamedSubstitution(): void
    {
        $out = $this->resolver->resolve('Hello %name%', ['name' => 'Alice']);
        self::assertSame('Hello Alice', $out);
    }

    public function testPercentNamedEscapeCollapsesAfterSubstitution(): void
    {
        $out = $this->resolver->resolve('Discount %%50 on %item%', ['item' => 'shoes']);
        self::assertSame('Discount %50 on shoes', $out);
    }

    public function testPercentNamedUnmatchedIsLeftUntouched(): void
    {
        $out = $this->resolver->resolve('Hello %unknown%', []);
        self::assertSame('Hello %unknown%', $out);
    }

    public function testBraceNamedSubstitution(): void
    {
        $out = $this->resolver->resolve('Hi {name}', ['name' => 'Alice']);
        self::assertSame('Hi Alice', $out);
    }

    public function testBraceNamedEscapeCollapsesAfterSubstitution(): void
    {
        $out = $this->resolver->resolve('Block {{name}} pattern in {file}', ['file' => 'log']);
        self::assertSame('Block {name} pattern in log', $out);
    }

    public function testSprintfSequentialPositional(): void
    {
        $out = $this->resolver->resolve('%s likes %s', ['Alice', 'apples']);
        self::assertSame('Alice likes apples', $out);
    }

    public function testSprintfIndexedPositional(): void
    {
        $out = $this->resolver->resolve('%2$s likes %1$s', ['apples', 'Alice']);
        self::assertSame('Alice likes apples', $out);
    }

    public function testSprintfPercentEscape(): void
    {
        $out = $this->resolver->resolve('100%% sure: %s', ['yes']);
        self::assertSame('100% sure: yes', $out);
    }

    public function testSprintfWinsOverNamedFamiliesWhenMixed(): void
    {
        // Mixing families is undefined behavior per the contract, but
        // the resolver MUST behave deterministically: sprintf wins.
        // `%name%` is left untouched because the active family is sprintf.
        $out = $this->resolver->resolve('Hello %s, today %name%', ['Alice']);
        self::assertSame('Hello Alice, today %name%', $out);
    }

    public function testIntScalarIsAccepted(): void
    {
        self::assertSame('42 apples', $this->resolver->resolve('%count% apples', ['count' => 42]));
    }

    public function testFloatScalarIsAccepted(): void
    {
        self::assertSame('1.5 apples', $this->resolver->resolve('%count% apples', ['count' => 1.5]));
    }

    public function testBoolScalarIsAccepted(): void
    {
        self::assertSame('Active: 1', $this->resolver->resolve('Active: %flag%', ['flag' => true]));
        self::assertSame('Active: 0', $this->resolver->resolve('Active: %flag%', ['flag' => false]));
    }

    public function testStringableValueIsAccepted(): void
    {
        $stringable = new class () implements Stringable {
            public function __toString(): string
            {
                return 'stringy';
            }
        };

        self::assertSame(
            'It is stringy',
            $this->resolver->resolve('It is %thing%', ['thing' => $stringable]),
        );
    }

    public function testNullValueThrowsInvalidPlaceholder(): void
    {
        $this->expectException(InvalidPlaceholderValueException::class);
$this->resolver->resolve('Hello %name%', ['name' => null]);
    }

    public function testArrayValueThrowsInvalidPlaceholder(): void
    {
        $this->expectException(InvalidPlaceholderValueException::class);
$this->resolver->resolve('Hello %name%', ['name' => ['nope']]);
    }

    public function testNonStringableObjectThrowsInvalidPlaceholder(): void
    {
        $this->expectException(InvalidPlaceholderValueException::class);
$this->resolver->resolve('Hello %name%', ['name' => new \stdClass()]);
    }

    public function testIdentifiersOutsidePlaceholderSyntaxAreNotTouched(): void
    {
        // `name` alone (no surrounding `%` or `{}`) is not a placeholder.
        $out = $this->resolver->resolve('name is name', ['name' => 'Alice']);
        self::assertSame('name is name', $out);
    }

    public function testSprintfMissingParamLeavesTokenUntouched(): void
    {
        $out = $this->resolver->resolve('%s and %s', ['Alice']);
        self::assertSame('Alice and %s', $out);
    }

    public function testBraceNamedUnmatchedIsLeftUntouched(): void
    {
        $out = $this->resolver->resolve('Hello {name}', []);
        self::assertSame('Hello {name}', $out);
    }

    public function testEscapesInsideSubstitutedValuesAreKept(): void
    {
        self::assertSame('Save 50%% now (100%)', $this->resolver->resolve('Save %rate% now (100%%)', ['rate' => '50%%']));
        self::assertSame('Code {{x}} in {braces}', $this->resolver->resolve('Code {code} in {{braces}}', ['code' => '{{x}}']));
        self::assertSame('50%% of 100%', $this->resolver->resolve('%s of 100%%', ['50%%']));
    }

    public function testSprintfEscapeIsNotReadAsAToken(): void
    {
        // "%%s" is a literal "%" followed by "s", as with sprintf().
        self::assertSame('100%s and Alice', $this->resolver->resolve('100%%s and %s', ['Alice']));
    }

    public function testSprintfTokensNextToAPercentSign(): void
    {
        self::assertSame('50%', $this->resolver->resolve('%d%%', [50]));
        self::assertSame('ab', $this->resolver->resolve('%s%s', ['a', 'b']));
        self::assertSame('800x600', $this->resolver->resolve('%dx%d', [800, 600]));
        self::assertSame('CPU: 9%', $this->resolver->resolve('%s: %d%%', ['CPU', 9]));
        self::assertSame('100%x', $this->resolver->resolve('100%%%s', ['x']));
        self::assertSame('EUR1.50', $this->resolver->resolve('%s%.2f', ['EUR', 1.5]));
        self::assertSame('a+3', $this->resolver->resolve('%s%+d', ['a', 3]));
        self::assertSame('ab  .', $this->resolver->resolve('%s%-3s.', ['a', 'b']));
    }

    public function testNamedAndPositionalParametersTogether(): void
    {
        self::assertSame('3 pommes pour Bob', $this->resolver->resolve('%count% pommes pour %s', ['Bob', 'count' => 3]));
        self::assertSame('%subject% pour Bob', $this->resolver->resolve('%subject% pour %s', ['Bob']));
    }

    public function testPercentSignInABraceMessage(): void
    {
        self::assertSame('5%discount', $this->resolver->resolve('{rate}%discount', ['rate' => 5]));
    }

    public function testHugeWidthOrPrecisionIsLeftUntouched(): void
    {
        foreach (['%2000000000s', '%99999999999s', '%1000d', '%.54f', '%1$1000s'] as $message) {
            self::assertSame($message, $this->resolver->resolve($message, ['1']));
        }
        self::assertSame('  1', $this->resolver->resolve('%3s', ['1']));
        self::assertSame('1.50', $this->resolver->resolve('%.2f', ['1.5']));
    }
}
