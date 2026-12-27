<?php

declare(strict_types=1);

namespace G\Translator\Io\Parser;

use DOMCharacterData;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMException;
use G\Translator\Bag\TranslationBag;
use G\Translator\Bag\TranslationBagInterface;
use G\Translator\Bag\TranslationEntry;
use G\Translator\Enum\Format;
use G\Translator\Exception\Io\ParserException;
use G\Translator\Io\Source\SourceInterface;

/**
 * `ParserInterface` implementation for XLIFF 1.2 and 2.0.
 *
 * Uses PHP's bundled `DOMDocument` (no `ext-xml` external
 * dependency required beyond what ships with every PHP build).
 * The XLIFF version is detected from the root element's
 * `version` attribute and the parser dispatches to the matching
 * walker.
 *
 * Supported XLIFF 1.2 nodes:
 *
 *   - `<xliff>` (root) — must declare `version="1.2"`.
 *   - `<file>` — one or more; the first one's `target-language` is
 *     informational only (the bag's locale comes from the
 *     `parse()` argument).
 *   - `<body>` containing `<trans-unit>` elements, also inside
 *     (nested) `<group>` elements.
 *   - `<trans-unit resname="..." id="...">` with `<source>` and
 *     `<target>` children. The entry id is `resname` (the resource
 *     name, as written by Symfony and most tools, whose `id` is often
 *     a hash or a number), else `id`.
 *   - `<note>` children captured as `metadata['notes']`.
 *
 * Supported XLIFF 2.0 nodes:
 *
 *   - `<xliff>` (root) — must declare `version="2.0"`.
 *   - `<file id="...">`.
 *   - `<unit name="..." id="...">` containing `<segment>` blocks,
 *     also inside (nested) `<group>` elements. The entry id is
 *     `name` (the resource name), else `id`.
 *   - `<segment>` and `<ignorable>` with `<source>` and `<target>`
 *     children, joined in order. A unit with a segment left to
 *     translate has an empty content.
 *   - `<notes>/<note>` captured as `metadata['notes']`.
 *
 * Limitations:
 *
 *   - Inline elements (`<g>`, `<x>`, `<bpt>`, `<ph>`, …) become
 *     text: their inner text, else, for an empty one, the original
 *     code it stands for (`equiv-text` in 1.2, `disp` or `equiv` in
 *     2.0), else the element itself (`<x id="INTERPOLATION"/>`).
 *     Written again, they are plain text.
 *   - The same id in two `<file>` elements is accepted when both
 *     hold the same translation; two different ones raise a
 *     `DuplicateEntryException`.
 *   - Plural-unit groups (`xliff:plural` in 1.2 extensions, the
 *     `xml:lang` / `nplural` constructs in 2.0) are NOT
 *     interpreted; the parser collects unit-level data only.
 *
 * A document type (`<!DOCTYPE`) is refused: XLIFF needs none, and it
 * is the way in for the XML entity attacks.
 *
 * The XLIFF version actually seen during parsing is preserved on
 * every entry under `metadata['xliff-version']`, and the source
 * language (`source-language` of the 1.2 `<file>`, `srcLang` of the
 * 2.0 root) under `metadata['xliff-source-language']`, so the
 * matching serializer can emit the same values on round-trip.
 */
final class XliffParser implements ParserInterface
{
    /**
     * @var non-empty-string Metadata key holding the source language of the file.
     */
    public const string SOURCE_LANGUAGE_METADATA = 'xliff-source-language';

    /**
     * @var non-empty-string Canonical version string for XLIFF 1.2.
     */
    public const string VERSION_1_2 = '1.2';

    /**
     * @var non-empty-string Canonical version string for XLIFF 2.0.
     */
    public const string VERSION_2_0 = '2.0';

    /**
     * @var list<non-empty-string> Inline elements holding a text, of which only the text is kept.
     */
    private const array WRAPPERS = ['g', 'mrk', 'pc'];
    public function parse(
        SourceInterface $source,
        string $locale,
        string $domain = 'messages',
    ): TranslationBagInterface {
        $bag = new TranslationBag($locale);
        // Only what may precede the XML declaration by mistake: a wider trim
        // would cut the last byte of an UTF-16 file
        $content = ltrim($source->read(), " \t\r\n");
        if (trim($content) === '') {
            return $bag;
        }

        $doc = $this->loadXml($content, $source->identifier());
        $root = $doc->documentElement;
        if ($root === null || $root->localName !== 'xliff') {
            throw new ParserException(sprintf(
                'XLIFF source "%s": root element MUST be <xliff>.',
                $source->identifier(),
            ));
        }

        $version = $root->getAttribute('version');

        match ($version) {
            self::VERSION_1_2 => $this->walkXliff12($root, $bag, $domain, $source->identifier()),
            self::VERSION_2_0 => $this->walkXliff20($root, $bag, $domain, $source->identifier()),
            default => throw new ParserException(sprintf(
                'XLIFF source "%s": unsupported version "%s" (expected "1.2" or "2.0").',
                $source->identifier(),
                $version,
            )),
        };

        return $bag;
    }

    public function format(): Format
    {
        return Format::XLIFF;
    }

    /**
     * @param non-empty-string $sourceIdentifier
     */
    private function loadXml(string $content, string $sourceIdentifier): DOMDocument
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $errors = [];
        try {
            $loaded = $doc->loadXML($content, LIBXML_NONET);
            $errors = libxml_get_errors();
        } catch (DOMException $e) {
            throw new ParserException(sprintf(
                'XLIFF source "%s": %s',
                $sourceIdentifier,
                $e->getMessage(),
            ), 0, $e);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($loaded === false) {
            $message = $errors !== []
                ? sprintf('%s (line %d)', trim($errors[0]->message), $errors[0]->line)
                : 'invalid XML';
            throw new ParserException(sprintf(
                'XLIFF source "%s": %s',
                $sourceIdentifier,
                $message,
            ));
        }

        if ($doc->doctype !== null) {
            throw new ParserException(sprintf(
                'XLIFF source "%s": a document type (<!DOCTYPE) is not allowed.',
                $sourceIdentifier,
            ));
        }

        return $doc;
    }

    /**
     * @param non-empty-string $domain
     * @param non-empty-string $sourceIdentifier
     */
    private function walkXliff12(
        DOMElement $root,
        TranslationBag $bag,
        string $domain,
        string $sourceIdentifier,
    ): void {
        foreach ($this->childElements($root, 'file') as $file) {
            $sourceLanguage = $file->getAttribute('source-language');
            foreach ($this->childElements($file, 'body') as $body) {
                foreach ($this->units($body, 'trans-unit') as $unit) {
                    $entry = $this->buildEntryFromUnit12($unit, $domain, $sourceIdentifier, $sourceLanguage);
                    if ($entry !== null) {
                        $this->addEntry($bag, $entry);
                    }
                }
            }
        }
    }

    /**
     * @param non-empty-string $domain
     * @param non-empty-string $sourceIdentifier
     */
    private function walkXliff20(
        DOMElement $root,
        TranslationBag $bag,
        string $domain,
        string $sourceIdentifier,
    ): void {
        $sourceLanguage = $root->getAttribute('srcLang');
        foreach ($this->childElements($root, 'file') as $file) {
            foreach ($this->units($file, 'unit') as $unit) {
                $entry = $this->buildEntryFromUnit20($unit, $domain, $sourceIdentifier, $sourceLanguage);
                $this->addEntry($bag, $entry);
            }
        }
    }

    /**
     * @param non-empty-string $domain
     * @param non-empty-string $sourceIdentifier
     */
    private function buildEntryFromUnit12(
        DOMElement $unit,
        string $domain,
        string $sourceIdentifier,
        string $sourceLanguage,
    ): ?TranslationEntry {
        $id = $this->preferAttribute($unit, ['resname', 'id']);
        if ($id === null) {
            return null;
        }

        $source = $this->firstChildText($unit, 'source');
        $target = $this->firstChildText($unit, 'target');
        $notes = $this->collectNotes($unit);

        $metadata = [
            'xliff-version' => self::VERSION_1_2,
        ];
        if ($sourceLanguage !== '') {
            $metadata[self::SOURCE_LANGUAGE_METADATA] = $sourceLanguage;
        }
        if ($notes !== []) {
            $metadata['notes'] = $notes;
        }
        if ($source !== null && $source !== $id) {
            $metadata['source'] = $source;
        }

        if ($id === '') {
            throw new ParserException(sprintf(
                'XLIFF source "%s": <trans-unit> with empty id.',
                $sourceIdentifier,
            ));
        }

        return new TranslationEntry(
            id: $id,
            content: $target ?? '',
            domain: $domain,
            metadata: $metadata,
        );
    }

    /**
     * @param non-empty-string $domain
     * @param non-empty-string $sourceIdentifier
     */
    private function buildEntryFromUnit20(
        DOMElement $unit,
        string $domain,
        string $sourceIdentifier,
        string $sourceLanguage,
    ): TranslationEntry {
        $id = $this->preferAttribute($unit, ['name', 'id']) ?? '';
        if ($id === '') {
            throw new ParserException(sprintf(
                'XLIFF source "%s": <unit> missing id attribute.',
                $sourceIdentifier,
            ));
        }

        [$source, $target] = $this->joinSegments($unit);
        $notes = [];
        foreach ($this->childElements($unit, 'notes') as $notesNode) {
            $notes = array_merge($notes, $this->collectNotes($notesNode));
        }

        $metadata = [
            'xliff-version' => self::VERSION_2_0,
        ];
        if ($sourceLanguage !== '') {
            $metadata[self::SOURCE_LANGUAGE_METADATA] = $sourceLanguage;
        }
        if ($notes !== []) {
            $metadata['notes'] = $notes;
        }
        if ($source !== null && $source !== $id) {
            $metadata['source'] = $source;
        }

        return new TranslationEntry(
            id: $id,
            content: $target ?? '',
            domain: $domain,
            metadata: $metadata,
        );
    }

    /**
     * Texts of the segments of a 2.0 unit, joined. The target is null
     * as long as one segment is not translated: half a sentence is not a
     * translation.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function joinSegments(DOMElement $unit): array
    {
        $source = null;
        $target = '';
        foreach ($unit->childNodes as $node) {
            if (!$node instanceof DOMElement || !in_array($node->localName, ['segment', 'ignorable'], true)) {
                continue;
            }

            $text = $this->firstChildText($node, 'source');
            if ($text !== null) {
                $source .= $text;
            }

            // The text between two segments may be given once, in the source
            $translated = $this->firstChildText($node, 'target')
                ?? ($node->localName === 'ignorable' ? $text : null);
            if ($translated === '' && trim((string) $text) !== '') {
                $translated = null;
            }
            $target = $target === null || $translated === null ? null : $target . $translated;
        }

        return [$source, $target];
    }

    /**
     * The same resource may be listed by several `<file>` elements.
     */
    private function addEntry(TranslationBag $bag, TranslationEntry $entry): void
    {
        $existing = $bag->find($entry->id(), $entry->domain());
        if ($existing === null || $existing->content() !== $entry->content()) {
            $bag->add($entry);
        }
    }

    /**
     * Units of a container, including those of its nested groups.
     *
     * @return iterable<DOMElement>
     */
    private function units(DOMElement $parent, string $localName): iterable
    {
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->localName === $localName) {
                yield $node;
            } elseif ($node->localName === 'group') {
                yield from $this->units($node, $localName);
            }
        }
    }

    /**
     * @return iterable<DOMElement>
     */
    private function childElements(DOMElement $parent, string $localName): iterable
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $localName) {
                yield $node;
            }
        }
    }

    private function firstChildText(DOMElement $parent, string $localName): ?string
    {
        foreach ($this->childElements($parent, $localName) as $node) {
            return $this->textOf($node);
        }

        return null;
    }

    private function textOf(DOMElement $element): string
    {
        $text = '';
        foreach ($element->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $text .= $node->hasChildNodes() || in_array($node->localName, self::WRAPPERS, true)
                    ? $this->textOf($node)
                    : $this->preferAttribute($node, ['equiv-text', 'disp', 'equiv'])
                        ?? (string) $element->ownerDocument?->saveXML($node);
            } elseif ($node instanceof DOMCharacterData && !$node instanceof DOMComment) {
                $text .= $node->data;
            }
        }

        return $text;
    }

    /**
     * @return list<non-empty-string>
     */
    private function collectNotes(DOMElement $parent): array
    {
        $notes = [];
        foreach ($this->childElements($parent, 'note') as $node) {
            $text = trim($node->textContent);
            if ($text !== '') {
                $notes[] = $text;
            }
        }

        return $notes;
    }

    /**
     * @param list<non-empty-string> $names
     */
    private function preferAttribute(DOMElement $element, array $names): ?string
    {
        foreach ($names as $name) {
            $value = $element->getAttribute($name);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
