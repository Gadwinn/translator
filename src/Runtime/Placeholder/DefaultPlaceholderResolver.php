<?php

declare(strict_types=1);

namespace G\Translator\Runtime\Placeholder;

use G\Translator\Exception\Runtime\InvalidPlaceholderValueException;
use Stringable;

/**
 * Canonical implementation of `PlaceholderResolverInterface`.
 *
 * Supports the four placeholder families documented on the
 * interface. The tokens replaced are chosen by the PARAMETERS given,
 * in a single pass over the message:
 *
 *   - string keys replace the named tokens (`%name%`, `{name}`);
 *   - integer keys replace the sprintf tokens (`%s`, `%1$s`...).
 *
 * This is what tells `%d%%` (a number followed by a percent sign)
 * from a `%d%` placeholder named "d", or `%dx%d` from `%dx%`.
 *
 * ## Percent or brace
 *
 * The contract forbids mixing families in one string. When it happens
 * anyway, only one kind of token is replaced: the percent ones when
 * the parameters fill at least one of them, else the brace ones. A
 * `{name}` in a `%name%` message (and the reverse) is left untouched.
 *
 * ## Tokens left as they are
 *
 * A token without a matching parameter, and a sprintf token with a
 * width over 999 or a precision over 53 (the PHP maximum): the message
 * comes from a translation file, which must not be able to make
 * `sprintf()` allocate gigabytes.
 *
 * ## Escape semantics
 *
 * Escapes are resolved in the same pass as the tokens: `%%` gives `%`
 * in a message holding percent tokens, `{{` gives `{` and `}}` gives
 * `}` in a message holding brace tokens. A message without any token is
 * returned verbatim. A substituted value is never scanned again, so a
 * value containing `%`, `%%` or `{{` is inserted exactly as given and
 * cannot produce a new token.
 *
 * ## HTML
 *
 * Values are inserted as given, without any escaping: escape the
 * translated string (or the values, when the translation itself holds
 * HTML) before printing it in a page.
 *
 * ## Strict value policy
 *
 * Every value referenced by an active placeholder MUST be either
 * `scalar` (string, int, float, bool) or implement `Stringable`.
 * `null`, arrays, plain objects, and resources are rejected with
 * `InvalidPlaceholderValueException`. The translator does NOT
 * silently coerce them to `''`, because that masks upstream bugs
 * (typically: an unassigned variable being passed in).
 */
final class DefaultPlaceholderResolver implements PlaceholderResolverInterface
{
    /**
     * @var non-empty-string An sprintf token without its leading `%`:
     *      index, flags with width and precision, conversion. The
     *      lookahead leaves alone a `%name%` missing from the parameters
     *      (`%subject%`), unless its last `%` opens another token
     *      (`%d%%`, `%s%s`, `%dx%d`, `%s%.2f`).
     */
    private const string SPRINTF_TOKEN = '(?:(\d+)\$)?([+\-]?\d{0,3}(?:\.(?:5[0-3]|[0-4]?\d))?)([sdfxXobeucg])'
        . '(?!\w*%(?![%+\-.\dsdfxXobeucg]))';
    /**
     * @var non-empty-string Name of a named placeholder.
     */
    private const string NAME = '[A-Za-z_][A-Za-z0-9_]*';

    /**
     * @var non-empty-string Whether a message holds a percent token (escapes are skipped).
     */
    private const string PERCENT_DETECTION_REGEX = '/%%(*SKIP)(*FAIL)|%(?:' . self::NAME . '%|'
        . self::SPRINTF_TOKEN . ')/';

    /**
     * @var non-empty-string Whether a message holds a brace token.
     */
    private const string BRACE_DETECTION_REGEX = '/(?<![\{\}])\{' . self::NAME . '\}/';

    /**
     * @var non-empty-string Regex matching `{name}` placeholders OR
     *      the `{{` / `}}` escapes.
     */
    private const string BRACE_REGEX = '/\{\{|\}\}|\{(' . self::NAME . ')\}/';

    /**
     * @param array<int|string, scalar|Stringable> $params
     */
    public function resolve(string $message, array $params): string
    {
        $hasPercent = str_contains($message, '%');
        if (!$hasPercent && !str_contains($message, '{')) {
            return $message;
        }

        if ($hasPercent) {
            $filled = 0;
            $resolved = $this->applyPercent($message, $params, $filled);
            if ($filled > 0) {
                return $resolved;
            }
        }

        if (preg_match(self::BRACE_DETECTION_REGEX, $message) === 1) {
            return $this->applyBrace($message, $params);
        }

        return $hasPercent && preg_match(self::PERCENT_DETECTION_REGEX, $message) === 1
            ? $this->applyPercent($message, $params)
            : $message;
    }

    /**
     * @param array<int|string, scalar|Stringable> $params
     * @param int $filled Number of tokens replaced by a value.
     */
    private function applyPercent(string $message, array $params, int &$filled = 0): string
    {
        $autoIndex = 0;

        return preg_replace_callback(
            $this->percentRegex($params),
            function (array $match) use ($params, &$autoIndex, &$filled): string {
                $token = $match[0];
                // Escapes are resolved here, never after the substitution:
                // a "%%" inside a substituted value must stay as it is.
                if ($token === '%%') {
                    return '%';
                }

                $name = $match[1] ?? '';
                if ($name !== '') {
                    $filled++;

                    return $this->coerceToString($params[$name], $token);
                }

                $index = $match[2] ?? '';
                $key = $index !== '' ? (int) $index - 1 : $autoIndex++;
                if (!array_key_exists($key, $params)) {
                    return $token;
                }
                $filled++;

                return sprintf(
                    '%' . ($match[3] ?? '') . ($match[4] ?? ''),
                    $this->coerceToString($params[$key], $token),
                );
            },
            $message,
        ) ?? $message;
    }

    /**
     * Matches `%%`, then the names given in the parameters, then the
     * sprintf tokens when a parameter has an integer key.
     *
     * @param array<int|string, scalar|Stringable> $params
     *
     * @return non-empty-string
     */
    private function percentRegex(array $params): string
    {
        $names = [];
        $positional = false;
        foreach ($params as $key => $_) {
            if (is_int($key)) {
                $positional = true;
            } elseif (preg_match('/^' . self::NAME . '$/D', $key) === 1) {
                $names[] = $key;
            }
        }

        // "(*FAIL)" keeps the group numbers when an alternative is not wanted
        return '/%%|%(?:(' . ($names !== [] ? implode('|', $names) : '(*FAIL)') . ')%|'
            . ($positional ? '' : '(*FAIL)') . self::SPRINTF_TOKEN . ')/';
    }

    /**
     * @param array<int|string, scalar|Stringable> $params
     */
    private function applyBrace(string $message, array $params): string
    {
        return preg_replace_callback(
            self::BRACE_REGEX,
            function (array $match) use ($params): string {
                $token = $match[0];
                if ($token === '{{' || $token === '}}') {
                    return $token[0];
                }

                $name = $match[1] ?? '';

                return array_key_exists($name, $params)
                    ? $this->coerceToString($params[$name], $token)
                    : $token;
            },
            $message,
        ) ?? $message;
    }

    private function coerceToString(mixed $value, string $token): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        throw new InvalidPlaceholderValueException(sprintf(
            'Placeholder "%s" requires a scalar or Stringable value; got %s.',
            $token,
            get_debug_type($value),
        ));
    }
}
