<?php

declare(strict_types=1);

namespace G\Translator\Bridge\Ai\Request;

use G\Translator\Bridge\Ai\Enum\TranslationQuality;

/**
 * Immutable description of a single translation task to be
 * fulfilled by an `AiProviderInterface`.
 *
 * Carries everything a provider may need to produce a high-quality
 * translation: the source text, its language, the target language,
 * an optional disambiguation context, optional plural source form
 * (when relevant), free-form metadata for custom instructions, and
 * a declarative quality hint.
 *
 * Providers MAY ignore fields they cannot exploit (e.g., DeepL
 * largely ignores `context` while LLM providers use it heavily).
 * The caller-side contract remains uniform regardless.
 *
 * @see \G\Translator\Bridge\Ai\AiProviderInterface
 * @see \G\Translator\Bridge\Ai\Result\TranslationResult
 */
final readonly class TranslationRequest
{
    /**
     * @var non-empty-string Metadata key: level of formality.
     */
    public const string FORMALITY = 'formality';

    /**
     * @var non-empty-string Metadata key: keep the HTML tags as they are.
     */
    public const string PRESERVE_HTML = 'preserve_html';

    /**
     * @param non-empty-string $sourceText The source string to
     *        translate (typically the singular form when plurals
     *        are involved).
     * @param non-empty-string $sourceLocale The source locale in
     *        BCP-47 form (e.g., `en`, `en-US`).
     * @param non-empty-string $targetLocale The target locale in
     *        BCP-47 form (e.g., `fr-FR`, `pl-PL`).
     * @param non-empty-string|null $sourcePluralText Optional
     *        source string in plural form (`msgid_plural` in
     *        Gettext terms). When non-null, providers capable of
     *        handling plurals SHOULD return all CLDR plural
     *        variants of the target locale in
     *        `TranslationResult::$translatedPluralForms`.
     * @param non-empty-string|null $context Optional
     *        disambiguation context (e.g., "verb", "menu item",
     *        "user-facing button label"). Helps LLM providers
     *        produce semantically correct translations.
     * @param TranslationQuality $quality Declarative hint for the
     *        speed/quality/cost trade-off. Default:
     *        `TranslationQuality::STANDARD`.
     * @param array<non-empty-string, mixed> $metadata Free-form
     *        provider-specific instructions. The built-in providers
     *        read `formality` (string: any wording for Claude and
     *        OpenAI, such as "tu" or "formal"; a DeepL value such as
     *        `prefer_less` for DeepL) and `preserve_html` (bool: keep
     *        the HTML tags as they are). Other providers SHOULD
     *        document the keys they recognize. Unknown keys and
     *        values are ignored silently.
     */
    public function __construct(
        public string $sourceText,
        public string $sourceLocale,
        public string $targetLocale,
        public ?string $sourcePluralText = null,
        public ?string $context = null,
        public TranslationQuality $quality = TranslationQuality::STANDARD,
        public array $metadata = [],
    ) {
    }

    /**
     * Requested level of formality, null when it is not given.
     */
    public function formality(): ?string
    {
        $formality = $this->metadata[self::FORMALITY] ?? null;

        return is_string($formality) && $formality !== '' ? $formality : null;
    }

    /**
     * Whether the source holds HTML tags to keep as they are.
     */
    public function preservesHtml(): bool
    {
        return ($this->metadata[self::PRESERVE_HTML] ?? false) === true;
    }
}
