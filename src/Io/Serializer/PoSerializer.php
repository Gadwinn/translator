<?php

declare(strict_types=1);

namespace G\Translator\Io\Serializer;

use G\Translator\Bag\TranslationBagInterface;
use G\Translator\Bag\TranslationEntryInterface;
use G\Translator\Enum\Format;
use G\Translator\Enum\PluralCategory;
use G\Translator\Exception\Io\SerializerException;

/**
 * `SerializerInterface` implementation for GNU Gettext Portable
 * Object (`.po`) output.
 *
 * Mirrors the metadata schema documented on `PoParser`:
 *
 *   - `metadata['comments']`   → `#`  lines (translator comments).
 *   - `metadata['extracted']`  → `#.` lines (extracted comments).
 *   - `metadata['references']` → `#:` lines (one token per line).
 *   - `metadata['flags']`      → `#,` line (comma-joined tokens).
 *   - `metadata['po-header']`  → the empty-`msgid` header block.
 *
 * The header is the very first block: gettext refuses a file with
 * plural forms or non-ASCII texts without it. It is the one carried
 * by the entries (`po-header` metadata; if they carry distinct
 * headers, the first one encountered wins), else a minimal one is
 * generated. A missing or unreadable `Plural-Forms` is generated from
 * the locale of the bag as soon as an entry is plural.
 *
 * Output format choices:
 *
 *   - Single-line strings unless the value contains a newline;
 *     newlines trigger the `msgid ""\n"part 1\n"\n"part 2"`
 *     multi-line layout, with one logical line per `\n`. This is
 *     the convention used by Poedit, xgettext, and gettextize.
 *   - Plural forms are emitted in `nplurals` order, indexed by
 *     `msgstr[0]`, `msgstr[1]`, …: the entries read from a PO file
 *     map back through the same `GETTEXT_NPLURALS_TO_CATEGORIES`
 *     convention used by the parser, the others through the CLDR
 *     categories of the language (see `GettextPluralForms`). A form
 *     which has no place in the file raises a `SerializerException`:
 *     it is never dropped silently.
 *   - Two entries sharing a `msgctxt` and a `msgid` (same id in two
 *     domains) cannot both be written: `SerializerException`.
 *   - The line separator is `"\n"`; the file is plain UTF-8 with
 *     no BOM.
 */
final class PoSerializer implements SerializerInterface
{
    private const string PLURAL_FORMS = 'Plural-Forms';
    private const string PO_HEADER = 'po-header';
    private const string SOURCE_PLURAL = 'msgid_plural';

    /**
     * Form-index → PluralCategory mapping (same table as
     * `PoParser`).
     *
     * @var array<int, non-empty-list<PluralCategory>>
     */
    private const array GETTEXT_NPLURALS_TO_CATEGORIES = [
        1 => [PluralCategory::OTHER],
        2 => [PluralCategory::ONE, PluralCategory::OTHER],
        3 => [PluralCategory::ONE, PluralCategory::FEW, PluralCategory::OTHER],
        4 => [PluralCategory::ONE, PluralCategory::FEW, PluralCategory::MANY, PluralCategory::OTHER],
        5 => [
            PluralCategory::ONE,
            PluralCategory::TWO,
            PluralCategory::FEW,
            PluralCategory::MANY,
            PluralCategory::OTHER,
        ],
        6 => [
            PluralCategory::ZERO,
            PluralCategory::ONE,
            PluralCategory::TWO,
            PluralCategory::FEW,
            PluralCategory::MANY,
            PluralCategory::OTHER,
        ],
    ];

    public function serialize(
        TranslationBagInterface $bag,
        ?string $domain = null,
    ): string {
        $entries = $bag->all($domain);

        if ($entries === []) {
            return '';
        }
        $this->assertNoDuplicate($entries);

        $header = $this->extractHeader($entries) ?? $this->defaultHeader($bag->locale());
        $nplurals = $this->readNplurals($header);
        $rule = GettextPluralForms::forLocale($bag->locale(), $this->usedCategories($entries));
        if ($nplurals === null && $this->hasPlural($entries)) {
            $header[self::PLURAL_FORMS] = $rule->header();
        }

        $blocks = [$this->serializeHeader($header)];
        foreach ($entries as $entry) {
            $blocks[] = $this->serializeEntry($entry, $this->msgstrs($entry, $nplurals, $rule, $header));
        }

        // PO blocks MUST be separated by a blank line. `implode` with
        // `"\n\n"` inserts exactly one blank line between consecutive
        // blocks and a single trailing newline closes the file cleanly.
        return implode("\n\n", $blocks) . "\n";
    }

    public function format(): Format
    {
        return Format::PO;
    }

    /**
     * @param list<TranslationEntryInterface> $entries
     *
     * @throws SerializerException
     */
    private function assertNoDuplicate(array $entries): void
    {
        $seen = [];
        foreach ($entries as $entry) {
            $context = $entry->context() ?? '';
            if (isset($seen[$context][$entry->id()])) {
                throw new SerializerException(sprintf(
                    'PO cannot hold two entries with the msgid "%s" and the same context (different domains): '
                    . 'serialize one domain at a time.',
                    $entry->id(),
                ));
            }
            $seen[$context][$entry->id()] = true;
        }
    }

    /**
     * @param list<TranslationEntryInterface> $entries
     *
     * @return array<non-empty-string, string>|null
     */
    private function extractHeader(array $entries): ?array
    {
        foreach ($entries as $entry) {
            $header = $entry->metadata()[self::PO_HEADER] ?? null;
            if (is_array($header) && $header !== []) {
                /** @var array<non-empty-string, string> $header */
                return $header;
            }
        }

        return null;
    }

    /**
     * @return array<non-empty-string, string>
     */
    private function defaultHeader(string $locale): array
    {
        return [
            'Language' => str_replace('-', '_', $locale),
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
        ];
    }

    /**
     * Number of forms of a header, null when it is missing, unreadable
     * or out of the supported range.
     *
     * @param array<non-empty-string, string> $header
     */
    private function readNplurals(array $header): ?int
    {
        if (preg_match('/nplurals\s*=\s*(\d+)/', $header[self::PLURAL_FORMS] ?? '', $match) !== 1) {
            return null;
        }

        $value = (int) $match[1];

        return isset(self::GETTEXT_NPLURALS_TO_CATEGORIES[$value]) ? $value : null;
    }

    /**
     * @param list<TranslationEntryInterface> $entries
     */
    private function hasPlural(array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($this->isPlural($entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An untranslated plural entry has no form, but keeps its `msgid_plural`.
     */
    private function isPlural(TranslationEntryInterface $entry): bool
    {
        return $entry->pluralForms() !== [] || ($entry->metadata()[self::SOURCE_PLURAL] ?? '') !== '';
    }

    /**
     * @param list<TranslationEntryInterface> $entries
     *
     * @return list<string>
     */
    private function usedCategories(array $entries): array
    {
        $used = [];
        foreach ($entries as $entry) {
            $used += array_filter($entry->pluralForms(), static fn (string $form): bool => $form !== '');
        }

        return array_keys($used);
    }

    /**
     * Values of `msgstr[0]`, `msgstr[1]`…, or null for an entry without plural.
     *
     * @param array<non-empty-string, string> $header
     *
     * @return non-empty-list<string>|null
     *
     * @throws SerializerException When a form has no index in the file.
     */
    private function msgstrs(
        TranslationEntryInterface $entry,
        ?int $nplurals,
        GettextPluralForms $rule,
        array $header,
    ): ?array {
        if (!$this->isPlural($entry)) {
            return null;
        }

        $fromPo = isset($entry->metadata()[self::PO_HEADER]);
        if ($nplurals === null || (!$fromPo && $rule->matches($header[self::PLURAL_FORMS] ?? ''))) {
            $categories = $rule->categories;
        } else {
            $categories = array_map(
                static fn (PluralCategory $category): string => $category->value,
                self::GETTEXT_NPLURALS_TO_CATEGORIES[$nplurals],
            );
        }

        $forms = $entry->pluralForms();
        foreach (array_diff(array_keys($forms), $categories) as $category) {
            // A category the language never uses for a whole number (the
            // "many" of the Czech fractions) is not a loss
            $used = !$rule->known || in_array($category, $rule->categories, true);
            if ($used && $forms[$category] !== '') {
                throw new SerializerException(sprintf(
                    'The "%s" form of the entry "%s" has no index in the Plural-Forms "%s" of the PO file.',
                    $category,
                    $entry->id(),
                    $header[self::PLURAL_FORMS] ?? '',
                ));
            }
        }

        $default = $forms[PluralCategory::OTHER->value] ?? $entry->content();

        return array_map(static fn (string $category): string => $forms[$category] ?? $default, $categories);
    }

    /**
     * @param array<non-empty-string, string> $header
     */
    private function serializeHeader(array $header): string
    {
        $lines = ['msgid ""'];

        $headerBody = '';
        foreach ($header as $name => $value) {
            $headerBody .= $name . ': ' . $value . "\n";
        }

        $lines[] = 'msgstr ""';
        foreach ($this->splitForOutput($headerBody) as $piece) {
            $lines[] = '"' . $this->escape($piece) . '"';
        }

        return implode("\n", $lines);
    }

    /**
     * @param non-empty-list<string>|null $msgstrs Plural forms, null without plural.
     */
    private function serializeEntry(TranslationEntryInterface $entry, ?array $msgstrs): string
    {
        $metadata = $entry->metadata();
        $lines = [];

        $this->appendCommentLines(
            $lines,
            '# ',
            $this->stringListMetadata($metadata, 'comments'),
        );
        $this->appendCommentLines(
            $lines,
            '#. ',
            $this->stringListMetadata($metadata, 'extracted'),
        );
        $this->appendCommentLines(
            $lines,
            '#: ',
            $this->stringListMetadata($metadata, 'references'),
        );

        $flags = $this->stringListMetadata($metadata, 'flags');
        if ($flags !== []) {
            $this->appendCommentLines($lines, '#, ', [implode(', ', $flags)]);
        }

        $context = $entry->context();
        if ($context !== null) {
            $lines[] = $this->serializeString('msgctxt', $context);
        }

        $lines[] = $this->serializeString('msgid', $entry->id());

        if ($msgstrs === null) {
            $lines[] = $this->serializeString('msgstr', $entry->content());
            return implode("\n", $lines);
        }

        $sourcePlural = $this->extractSourcePlural($entry);
        $lines[] = $this->serializeString('msgid_plural', $sourcePlural);

        foreach ($msgstrs as $index => $value) {
            $lines[] = $this->serializeString(sprintf('msgstr[%d]', $index), $value);
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<string> $lines
     * @param list<non-empty-string> $values
     *
     * @param-out list<string> $lines
     */
    private function appendCommentLines(array &$lines, string $prefix, array $values): void
    {
        // A comment spanning several lines gets the prefix on each of them
        foreach ($values as $value) {
            foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $value)) as $line) {
                $lines[] = rtrim($prefix . $line);
            }
        }
    }

    /**
     * @param array<non-empty-string, mixed> $metadata
     * @param non-empty-string $key
     *
     * @return list<non-empty-string>
     */
    private function stringListMetadata(array $metadata, string $key): array
    {
        $value = $metadata[$key] ?? null;
        if (!is_array($value)) {
            return [];
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }

    private function extractSourcePlural(TranslationEntryInterface $entry): string
    {
        $metadata = $entry->metadata();
        $candidate = $metadata[self::SOURCE_PLURAL] ?? null;
        if (is_string($candidate) && $candidate !== '') {
            return $candidate;
        }

        // Fallback when the bag was assembled without preserving the
        // source plural form: reuse the singular id. The result still
        // round-trips through this parser/serializer pair.
        return $entry->id();
    }

    private function serializeString(string $directive, string $value): string
    {
        if (!str_contains($value, "\n")) {
            return $directive . ' "' . $this->escape($value) . '"';
        }

        $lines = [$directive . ' ""'];
        foreach ($this->splitForOutput($value) as $piece) {
            $lines[] = '"' . $this->escape($piece) . '"';
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string> Pieces ending with `\n` except possibly
     *         the last one (which can be empty).
     */
    private function splitForOutput(string $value): array
    {
        $pieces = explode("\n", $value);
        $result = [];
        $lastIndex = count($pieces) - 1;
        foreach ($pieces as $index => $piece) {
            if ($index === $lastIndex) {
                if ($piece !== '') {
                    $result[] = $piece;
                }
                continue;
            }
            $result[] = $piece . "\n";
        }

        return $result;
    }

    private function escape(string $value): string
    {
        $result = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            $result .= match ($char) {
                '\\' => '\\\\',
                '"'  => '\\"',
                "\n" => '\\n',
                "\t" => '\\t',
                "\r" => '\\r',
                default => $char,
            };
        }

        return $result;
    }
}
