<?php

declare(strict_types=1);

namespace G\Translator\Bridge\Ai\Provider;

use SensitiveParameter;
use G\Translator\Bridge\Ai\AiProviderInterface;
use G\Translator\Bridge\Ai\Request\TranslationRequest;
use G\Translator\Bridge\Ai\Result\TranslationResult;
use G\Translator\Exception\Bridge\AiAuthenticationException;
use G\Translator\Exception\Bridge\AiProviderException;
use G\Translator\Exception\Bridge\AiRateLimitException;
use G\Translator\Http\Enum\HttpMethod;
use G\Translator\Http\HttpClientInterface;
use G\Translator\Http\HttpRequest;
use G\Translator\Http\HttpResponse;
use JsonException;

/**
 * `AiProviderInterface` implementation backed by the DeepL REST API.
 *
 * DeepL is a text-only translation API: it produces a single target
 * string per request. **Plural support is NOT possible**: DeepL has
 * no notion of the plural forms of a language, so a request carrying
 * a `sourcePluralText` is refused with an `AiProviderException`
 * (before anything is sent) rather than silently losing its forms.
 * Translate plural entries with a provider that supports them
 * (Claude, OpenAI).
 *
 * Endpoint selection:
 *
 *   - DeepL **Free** API keys end with `:fx`. By default the
 *     provider routes those keys to `https://api-free.deepl.com`.
 *   - Other keys use `https://api.deepl.com` (Pro).
 *   - The endpoint can be overridden explicitly via the constructor
 *     for testing or self-hosted proxies.
 *
 * ## Locale handling
 *
 * DeepL uses uppercase ISO 639-1 codes plus a few regional or script
 * variants (`EN-GB`, `PT-BR`, `ZH-HANS`…). The source language is
 * sent as a bare language; the target keeps a variant DeepL knows and
 * is reduced to its language otherwise (`fr-FR` → `FR`). Locales not
 * understood by DeepL produce an `AiProviderException` carrying the
 * upstream error message verbatim.
 *
 * ## Batch failure policy
 *
 * `translateBatch()` is **fail-fast**: any non-success response
 * propagates immediately. (DeepL also supports passing multiple
 * `text[]` strings per request — this provider does NOT batch
 * server-side, it issues one HTTP request per `TranslationRequest`
 * for simplicity and to keep error attribution clean.)
 */
final class DeeplProvider implements AiProviderInterface
{
    /**
     * @var non-empty-string Stable provider identifier.
     */
    public const string PROVIDER_NAME = 'deepl';

    /**
     * @var non-empty-string Default DeepL Free endpoint.
     */
    public const string FREE_ENDPOINT = 'https://api-free.deepl.com/v2/translate';

    /**
     * @var non-empty-string Default DeepL Pro endpoint.
     */
    public const string PRO_ENDPOINT = 'https://api.deepl.com/v2/translate';

    /**
     * @var non-empty-string Suffix marking a DeepL Free key.
     */
    private const string FREE_KEY_SUFFIX = ':fx';

    /**
     * @var list<non-empty-string> Target variants accepted by DeepL.
     */
    private const array TARGET_VARIANTS = ['EN-GB', 'EN-US', 'PT-BR', 'PT-PT', 'ZH-HANS', 'ZH-HANT', 'ES-419'];

    /**
     * @var array<non-empty-string, non-empty-string> Region tags mapped to the DeepL script variant.
     */
    private const array TARGET_ALIASES = [
        'ZH-CN' => 'ZH-HANS',
        'ZH-SG' => 'ZH-HANS',
        'ZH-TW' => 'ZH-HANT',
        'ZH-HK' => 'ZH-HANT',
        'ZH-MO' => 'ZH-HANT',
    ];

    /**
     * @var list<non-empty-string> Values of `formality` accepted by DeepL.
     */
    private const array FORMALITIES = ['default', 'more', 'less', 'prefer_more', 'prefer_less'];

    private const int HTTP_UNAUTHORIZED = 401;
    private const int HTTP_FORBIDDEN = 403;
    private const int HTTP_TOO_MANY_REQUESTS = 429;

    /**
     * Maximum length of an error-body excerpt embedded in thrown
     * `AiProviderException` messages — keeps stack traces readable
     * when the API returns a large HTML or JSON payload on failure.
     */
    private const int ERROR_SNIPPET_MAX_LENGTH = 240;

    private readonly string $effectiveEndpoint;

    /**
     * @param HttpClientInterface $http
     * @param non-empty-string $apiKey The DeepL Authentication Key.
     * @param non-empty-string|null $endpoint Explicit override; when
     *        omitted, the endpoint is derived from the key suffix.
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        #[SensitiveParameter]
        private readonly string $apiKey,
        ?string $endpoint = null,
    ) {
        $this->effectiveEndpoint = $endpoint ?? (
            str_ends_with($apiKey, self::FREE_KEY_SUFFIX)
                ? self::FREE_ENDPOINT
                : self::PRO_ENDPOINT
        );
    }

    public function name(): string
    {
        return self::PROVIDER_NAME;
    }

    public function translate(TranslationRequest $request): TranslationResult
    {
        $response = $this->http->send($this->buildHttpRequest($request));

        return $this->parseResponse($response, $request);
    }

    /**
     * @param array<array-key, TranslationRequest> $requests
     *
     * @return array<array-key, TranslationResult>
     */
    public function translateBatch(array $requests): array
    {
        if ($requests === []) {
            return [];
        }

        $httpRequests = [];
        foreach ($requests as $key => $request) {
            $httpRequests[$key] = $this->buildHttpRequest($request);
        }

        $responses = $this->http->sendMany($httpRequests);

        /** @var array<array-key, TranslationResult> $results */
        $results = [];
        foreach ($responses as $key => $response) {
            $results[$key] = $this->parseResponse($response, $requests[$key]);
        }

        return $results;
    }

    /**
     * @throws AiProviderException When the request carries a plural source.
     */
    private function buildHttpRequest(TranslationRequest $request): HttpRequest
    {
        if ($request->sourcePluralText !== null) {
            throw new AiProviderException(sprintf(
                'DeepL cannot translate plural forms (source "%s"); use a provider that supports them.',
                $request->sourceText,
            ));
        }

        $payload = [
            'text'        => [$request->sourceText],
            'target_lang' => $this->toDeeplTarget($request->targetLocale),
            'source_lang' => $this->toDeeplSource($request->sourceLocale),
        ];
        if ($request->context !== null) {
            // Read by DeepL to disambiguate, neither translated nor billed
            $payload['context'] = $request->context;
        }
        if (in_array($request->formality(), self::FORMALITIES, true)) {
            $payload['formality'] = $request->formality();
        }
        if ($request->preservesHtml()) {
            $payload['tag_handling'] = 'html';
        }
        return new HttpRequest(
            method: HttpMethod::POST,
            url: $this->effectiveEndpoint,
            headers: [
                'authorization' => 'DeepL-Auth-Key ' . $this->apiKey,
                'content-type'  => 'application/json',
            ],
            body: $this->encodeJson($payload),
        );
    }

    /**
     * Source languages are bare languages for DeepL (`EN`, never `EN-US`).
     */
    private function toDeeplSource(string $locale): string
    {
        return strtoupper(explode('-', str_replace('_', '-', $locale))[0]);
    }

    /**
     * Target languages: the regional or script variants DeepL knows
     * (`EN-GB`, `PT-BR`, `ZH-HANS`…), else the bare language (`fr-FR`
     * becomes `FR`, which DeepL accepts where it rejects `FR-FR`).
     */
    private function toDeeplTarget(string $locale): string
    {
        $tag = strtoupper(str_replace('_', '-', $locale));
        $tag = self::TARGET_ALIASES[$tag] ?? $tag;

        return in_array($tag, self::TARGET_VARIANTS, true) ? $tag : explode('-', $tag)[0];
    }

    private function parseResponse(HttpResponse $response, TranslationRequest $request): TranslationResult
    {
        $this->assertSuccessful($response);

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new AiProviderException(
                'DeepL returned a body that is not valid JSON: ' . $e->getMessage(),
                0,
                $e,
            );
        }

        if (!is_array($decoded) || !isset($decoded['translations']) || !is_array($decoded['translations'])) {
            throw new AiProviderException('DeepL response is missing the "translations" array.');
        }

        $first = $decoded['translations'][0] ?? null;
        if (!is_array($first) || !isset($first['text']) || !is_string($first['text'])) {
            throw new AiProviderException('DeepL response has no "text" field on the first translation.');
        }
        if (trim($first['text']) === '' && trim($request->sourceText) !== '') {
            throw new AiProviderException('DeepL returned an empty translation.');
        }
        $metadata = [];
        if (isset($first['detected_source_language']) && is_string($first['detected_source_language'])) {
            $metadata['detected_source_language'] = $first['detected_source_language'];
        }

        return new TranslationResult(
            translatedText: $first['text'],
            translatedPluralForms: [],
            metadata: $metadata,
        );
    }

    private function assertSuccessful(HttpResponse $response): void
    {
        if ($response->isSuccessful()) {
            return;
        }
        if (in_array($response->statusCode, [self::HTTP_UNAUTHORIZED, self::HTTP_FORBIDDEN], true)) {
            throw new AiAuthenticationException(sprintf(
                'DeepL rejected the credentials (HTTP %d). Body: %s',
                $response->statusCode,
                $this->snippet($response->body),
            ));
        }
        if ($response->statusCode === self::HTTP_TOO_MANY_REQUESTS) {
            throw new AiRateLimitException(sprintf(
                'DeepL rate limit hit (HTTP 429). Body: %s',
                $this->snippet($response->body),
            ));
        }

        throw new AiProviderException(sprintf(
            'DeepL returned HTTP %d. Body: %s',
            $response->statusCode,
            $this->snippet($response->body),
        ));
    }

    /**
     * @throws AiProviderException When the value is not valid UTF-8.
     */
    private function encodeJson(mixed $value): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new AiProviderException(
                'Cannot encode the DeepL request as JSON: ' . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    private function snippet(string $body): string
    {
        if (strlen($body) <= self::ERROR_SNIPPET_MAX_LENGTH) {
            return $body;
        }

        return mb_strcut($body, 0, self::ERROR_SNIPPET_MAX_LENGTH, 'UTF-8') . '...';
    }
}
