<?php

declare(strict_types=1);

namespace G\Translator\Runtime;

use G\Translator\Bag\TranslationEntryInterface;
use G\Translator\Enum\PluralCategory;
use G\Translator\Exception\Runtime\MissingTranslationException;
use G\Translator\Exception\Runtime\PluralResolutionException;
use G\Translator\Runtime\Placeholder\DefaultPlaceholderResolver;
use G\Translator\Runtime\Placeholder\PlaceholderResolverInterface;
use G\Translator\Runtime\Plural\CldrPluralResolver;
use G\Translator\Runtime\Plural\CompositePluralResolver;
use G\Translator\Runtime\Plural\GettextExpressionPluralResolver;
use G\Translator\Runtime\Plural\PluralResolverInterface;
use Stringable;

/**
 * Canonical implementation of `TranslatorInterface`.
 *
 * The translator is a thin orchestrator: it walks the locale chain
 * exposed by the injected `LocaleFallbackInterface`, queries the
 * `BagRegistryInterface` for each locale, picks plural forms via
 * the `PluralResolverInterface`, and hydrates the final string via
 * the `PlaceholderResolverInterface`. No translation logic lives
 * here that is not orchestration.
 *
 * Default dependencies (used when the constructor's optional
 * arguments are omitted):
 *   - `LocaleFallback` with primary `en`.
 *   - `CompositePluralResolver` wrapping a fresh
 *     `GettextExpressionPluralResolver` and `CldrPluralResolver`.
 *   - `DefaultPlaceholderResolver`.
 *
 * State carried by the translator (current locale, strict mode) is
 * intentionally explicit and observable through the public API.
 */
final class Translator implements TranslatorInterface
{
    /**
     * @var non-empty-string Sentinel placeholder name auto-injected
     *      by `plural()` when applicable.
     */
    private const string COUNT_PLACEHOLDER_KEY = 'count';

    /**
     * @var non-empty-string Default domain used by `trans()` and
     *      `plural()` when the caller omits the `$domain` argument.
     */
    private const string DEFAULT_DOMAIN = 'messages';

    /** Entry metadata written by the PO parser, see {@see poHeaderCategory()}. */
    private const string PO_HEADER_METADATA = 'po-header';
    private const string PO_PLURAL_FORMS = 'Plural-Forms';

    /** Flags written by the PO parser, see {@see candidates()}. */
    private const string PO_FLAGS_METADATA = 'flags';
    private const string PO_FUZZY = 'fuzzy';
    private bool $strict = false;

    private LocaleFallbackInterface $fallback;

    /** Evaluates the `Plural-Forms` headers of PO entries (parsed once each). */
    private readonly GettextExpressionPluralResolver $poHeaderRules;

    public function __construct(
        private readonly BagRegistryInterface $registry,
        ?LocaleFallbackInterface $fallback = null,
        private readonly PluralResolverInterface $pluralResolver = new CompositePluralResolver(
            new GettextExpressionPluralResolver(),
            new CldrPluralResolver(),
        ),
        private readonly PlaceholderResolverInterface $placeholderResolver = new DefaultPlaceholderResolver(),
    ) {
        $this->fallback = $fallback ?? new LocaleFallback();
        $this->poHeaderRules = new GettextExpressionPluralResolver();
    }

    /**
     * @param array<int|string, scalar|Stringable> $params
     */
    public function trans(
        string $id,
        string $domain = self::DEFAULT_DOMAIN,
        ?string $context = null,
        ?string $locale = null,
        array $params = [],
    ): string {
        foreach ($this->candidates($id, $domain, $context, $locale) as $entry) {
            if ($entry->content() !== '') {
                return $this->placeholderResolver->resolve($entry->content(), $params);
            }
        }

        if ($this->strict) {
            throw new MissingTranslationException(sprintf(
                'No translation found for id "%s" (domain "%s", context "%s") across the resolution chain.',
                $id,
                $domain,
                $context ?? '<none>',
            ));
        }

        return $this->placeholderResolver->resolve($id, $params);
    }

    /**
     * @param array<int|string, scalar|Stringable> $params
     */
    public function plural(
        string $id,
        string $plural,
        int $count,
        string $domain = self::DEFAULT_DOMAIN,
        ?string $context = null,
        ?string $locale = null,
        array $params = [],
    ): string {
        $effectiveLocale = $locale !== null
            ? LocaleNormalizer::normalize($locale)
            : $this->fallback->primary();

        foreach ($this->candidates($id, $domain, $context, $effectiveLocale) as $entryLocale => $entry) {
            $form = $this->selectPluralForm($entry, $count, $entryLocale);
            if ($form !== null) {
                $params = $this->injectCountIfNeeded($form, $count, $params);

                return $this->placeholderResolver->resolve($form, $params);
            }
        }

        if ($this->strict) {
            throw new MissingTranslationException(sprintf(
                'No plural translation found for id "%s" / plural "%s" (count %d, locale "%s").',
                $id,
                $plural,
                $count,
                $effectiveLocale,
            ));
        }

        $fallbackForm = $count === 1 ? $id : $plural;
        $params = $this->injectCountIfNeeded($fallbackForm, $count, $params);

        return $this->placeholderResolver->resolve($fallbackForm, $params);
    }

    public function setLocale(string $locale): void
    {
        $this->fallback->setPrimary($locale);
    }

    public function locale(): string
    {
        return $this->fallback->primary();
    }

    public function setStrict(bool $enabled): void
    {
        $this->strict = $enabled;
    }

    public function isStrict(): bool
    {
        return $this->strict;
    }

    /**
     * Walks the resolution chain and yields the entries found, keyed by
     * the locale of their bag: a plural form must be selected with the
     * rules of that locale, not those of the requested one (an English
     * fallback entry has no "one" form for 0, which French puts in "one").
     *
     * An entry flagged `fuzzy` is skipped: its translation is a guess
     * waiting for a review, which gettext does not use either.
     *
     * @param non-empty-string $id
     * @param non-empty-string $domain
     * @param non-empty-string|null $context
     * @param non-empty-string|null $locale Explicit override; when
     *        non-null, replaces the configured primary while
     *        preserving the explicit chain and auto-parent setting.
     *
     * @return iterable<non-empty-string, TranslationEntryInterface>
     */
    private function candidates(
        string $id,
        string $domain,
        ?string $context,
        ?string $locale,
    ): iterable {
        foreach ($this->resolveChain($locale) as $candidate) {
            $entry = $this->registry->find($candidate)?->find($id, $domain, $context);
            if ($entry !== null && !$this->isFuzzy($entry)) {
                yield $candidate => $entry;
            }
        }
    }

    private function isFuzzy(TranslationEntryInterface $entry): bool
    {
        $flags = $entry->metadata()[self::PO_FLAGS_METADATA] ?? null;

        return is_array($flags) && in_array(self::PO_FUZZY, $flags, true);
    }

    /**
     * @param non-empty-string|null $locale
     *
     * @return non-empty-list<non-empty-string>
     */
    private function resolveChain(?string $locale): array
    {
        if ($locale === null || $locale === $this->fallback->primary()) {
            return $this->fallback->chain();
        }

        $override = clone $this->fallback;
        $override->setPrimary($locale);

        return $override->chain();
    }

    /**
     * @param non-empty-string $locale
     */
    private function selectPluralForm(
        TranslationEntryInterface $entry,
        int $count,
        string $locale,
    ): ?string {
        $forms = $entry->pluralForms();
        if ($forms === []) {
            return $entry->content() !== '' ? $entry->content() : null;
        }

        $category = $this->poHeaderCategory($entry, $count) ?? $this->resolveCategory($count, $locale);
        $key = $category->value;
        if (isset($forms[$key]) && $forms[$key] !== '') {
            return $forms[$key];
        }

        $otherKey = PluralCategory::OTHER->value;
        if (isset($forms[$otherKey]) && $forms[$otherKey] !== '') {
            return $forms[$otherKey];
        }

        return null;
    }

    /**
     * A language without a known rule must not break the page: outside
     * strict mode it follows the most common one (1, else the rest).
     *
     * @param non-empty-string $locale
     *
     * @throws PluralResolutionException In strict mode.
     */
    private function resolveCategory(int $count, string $locale): PluralCategory
    {
        try {
            return $this->pluralResolver->resolve($count, $locale);
        } catch (PluralResolutionException $e) {
            if ($this->strict) {
                throw $e;
            }

            return $count === 1 ? PluralCategory::ONE : PluralCategory::OTHER;
        }
    }

    /**
     * The category given by the `Plural-Forms` header of the PO file the
     * entry comes from, when it carries one: the forms of that file are
     * indexed by its own expression, which is the only reliable mapping
     * for languages whose gettext order differs from the CLDR one.
     * Null (use the configured resolver) without a usable header.
     */
    private function poHeaderCategory(TranslationEntryInterface $entry, int $count): ?PluralCategory
    {
        $header = $entry->metadata()[self::PO_HEADER_METADATA] ?? null;
        $pluralForms = is_array($header) ? ($header[self::PO_PLURAL_FORMS] ?? null) : null;
        if (!is_string($pluralForms) || $pluralForms === '') {
            return null;
        }

        try {
            return $this->poHeaderRules->resolveHeader($pluralForms, $count);
        } catch (PluralResolutionException) {
            return null;
        }
    }

    /**
     * Auto-injects the count into the `'count'` key of `$params`
     * when (and only when) the resolved content references it via
     * a named placeholder syntax (`{count}` or `%count%`) AND the
     * caller has not already provided a `'count'` key.
     *
     * Positional placeholders (`%s`, `%d`, `%N$d`) are intentionally
     * NEVER auto-filled: their indices would collide with
     * caller-provided positional values.
     *
     * @param array<int|string, scalar|Stringable> $params
     *
     * @return array<int|string, scalar|Stringable>
     */
    private function injectCountIfNeeded(string $content, int $count, array $params): array
    {
        if (array_key_exists(self::COUNT_PLACEHOLDER_KEY, $params)) {
            return $params;
        }

        if (
            str_contains($content, '{' . self::COUNT_PLACEHOLDER_KEY . '}')
            || str_contains($content, '%' . self::COUNT_PLACEHOLDER_KEY . '%')
        ) {
            $params[self::COUNT_PLACEHOLDER_KEY] = $count;
        }

        return $params;
    }
}
