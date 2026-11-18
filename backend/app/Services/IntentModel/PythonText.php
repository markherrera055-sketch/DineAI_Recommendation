<?php

namespace App\Services\IntentModel;

use InvalidArgumentException;
use Normalizer;

/**
 * Python 3 string and regular expression semantics, so the PHP port of the model's text
 * processing produces exactly the strings Python produced during training.
 *
 * - \w, \d and \b follow Python's Unicode tables, shipped in the model bundle (nlp.json),
 *   instead of the server's PCRE tables, which are often older (PCRE 10.42 disagrees with
 *   Python 3.13 on 5,010 \w code points).
 * - \s, str.split(), str.strip() and str.isspace() use Python's whitespace set.
 * - lower() and NFKC match Python on every code point (checked against Python 3.13 / Unicode 15.1).
 * - round() and the "g" format follow Python, not PHP (PHP 8.3's round() differs on ties).
 */
final class PythonText
{
    /** Python's str.isspace() / re \s for str patterns. */
    public const SPACE = '\t\n\x{0B}\f\r\x{1C}-\x{1F} \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    /** Bodies of character classes (no brackets), built from Python's code point ranges. */
    public readonly string $word;

    public readonly string $decimal;

    /** @var list<array{0: int, 1: int}> */
    private array $decimalRanges;

    /** @var array<string, string> translated pattern cache */
    private array $patterns = [];

    /**
     * @param  list<array{0: int, 1: int}>  $wordRanges
     * @param  list<array{0: int, 1: int}>  $decimalRanges
     */
    public function __construct(array $wordRanges, array $decimalRanges)
    {
        $this->word = self::classBody($wordRanges);
        $this->decimal = self::classBody($decimalRanges);
        $this->decimalRanges = $decimalRanges;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $ranges
     */
    private static function classBody(array $ranges): string
    {
        if ($ranges === []) {
            throw new InvalidArgumentException('Empty Unicode range table.');
        }

        $body = '';
        foreach ($ranges as $range) {
            if (! is_array($range) || count($range) !== 2 || ! is_int($range[0]) || ! is_int($range[1]) || $range[0] > $range[1] || $range[0] < 0 || $range[1] > 0x10FFFF) {
                throw new InvalidArgumentException('Malformed Unicode range table.');
            }
            $body .= $range[0] === $range[1] ? sprintf('\x{%X}', $range[0]) : sprintf('\x{%X}-\x{%X}', $range[0], $range[1]);
        }

        return $body;
    }

    // ------------------------------------------------------------------ strings

    /** Python str.lower(). */
    public static function lower(string $text): string
    {
        return mb_strtolower($text, 'UTF-8');
    }

    /** unicodedata.normalize("NFKC", text). Invalid UTF-8 is replaced first (a Python str is always valid). */
    public static function nfkc(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }
        $normalized = Normalizer::normalize($text, Normalizer::FORM_KC);

        return $normalized === false ? $text : $normalized;
    }

    /**
     * Python str.split() with no arguments.
     *
     * @return list<string>
     */
    public static function split(string $text): array
    {
        return preg_split('~['.self::SPACE.']+~u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** Python str.strip() with no arguments. */
    public static function strip(string $text): string
    {
        return (string) preg_replace('~^['.self::SPACE.']+|['.self::SPACE.']+$~u', '', $text);
    }

    /**
     * Python str.title(): a cased character after an uncased one is title-cased, every
     * other cased character is lowercased.
     */
    public static function title(string $text): string
    {
        $result = '';
        $previousCased = false;
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $result .= $previousCased ? mb_strtolower($char, 'UTF-8') : mb_convert_case($char, MB_CASE_TITLE, 'UTF-8');
            $previousCased = (bool) preg_match('/^[\p{Lu}\p{Ll}\p{Lt}]$/u', $char);
        }

        return $result;
    }

    /** Python len() of a str: code points. */
    public static function length(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /** True when every character is a Python decimal digit (str.isdigit() on \d+ tokens). */
    public function isDigits(string $text): bool
    {
        return $text !== '' && (bool) preg_match('~^['.$this->decimal.']+$~u', $text);
    }

    /**
     * Python float() of a \d+(\.\d+)? match: any Unicode decimal digit counts, by value.
     * Unicode assigns decimal digits in runs of ten starting at zero.
     */
    public function toFloat(string $number): float
    {
        $ascii = '';
        foreach (mb_str_split($number, 1, 'UTF-8') as $char) {
            if ($char === '.' || ($char >= '0' && $char <= '9')) {
                $ascii .= $char;

                continue;
            }
            $cp = mb_ord($char, 'UTF-8');
            foreach ($this->decimalRanges as [$start, $end]) {
                if ($cp >= $start && $cp <= $end) {
                    $ascii .= (string) (($cp - $start) % 10);

                    continue 2;
                }
            }
            throw new InvalidArgumentException('Not a decimal number.');
        }

        return (float) $ascii;
    }

    // ------------------------------------------------------------------ numbers

    /** Python round(value, digits): correctly rounded, ties to even on the exact binary value. */
    public static function round(float $value, int $digits): float
    {
        return (float) sprintf('%.'.$digits.'f', $value);
    }

    /** Python format(value, 'g') (six significant digits, trailing zeros removed). */
    public static function formatG(float $value): string
    {
        if (is_nan($value) || is_infinite($value)) {
            return is_nan($value) ? 'nan' : ($value > 0 ? 'inf' : '-inf');
        }
        if ($value == 0.0) {
            return (1 / $value) < 0 ? '-0' : '0';
        }

        [$mantissa, $exponent] = explode('e', sprintf('%.5e', $value));
        $exponent = (int) $exponent;
        if ($exponent < -4 || $exponent >= 6) {
            $mantissa = str_contains($mantissa, '.') ? rtrim(rtrim($mantissa, '0'), '.') : $mantissa;

            return $mantissa.'e'.($exponent < 0 ? '-' : '+').str_pad((string) abs($exponent), 2, '0', STR_PAD_LEFT);
        }

        $fixed = sprintf('%.'.max(0, 5 - $exponent).'f', $value);

        return str_contains($fixed, '.') ? rtrim(rtrim($fixed, '0'), '.') : $fixed;
    }

    // ------------------------------------------------------------------ regular expressions

    /**
     * Translate a Python regular expression (str pattern, no flags) into a PCRE pattern with
     * Python's \w, \W, \d, \D, \s, \S, \b and \B. Everything else is shared syntax.
     */
    public function regex(string $python): string
    {
        if (isset($this->patterns[$python])) {
            return $this->patterns[$python];
        }

        $w = $this->word;
        $s = self::SPACE;
        $d = $this->decimal;
        $boundary = "(?:(?<=[{$w}])(?![{$w}])|(?<![{$w}])(?=[{$w}]))";
        $notBoundary = "(?:(?<=[{$w}])(?=[{$w}])|(?<![{$w}])(?![{$w}]))";

        $out = '';
        $inClass = false;
        $classStart = 0;
        $length = strlen($python);
        for ($i = 0; $i < $length; $i++) {
            $char = $python[$i];

            if ($char === '\\') {
                if ($i + 1 >= $length) {
                    throw new InvalidArgumentException('Pattern ends with a backslash.');
                }
                $next = $python[++$i];
                $out .= match (true) {
                    $inClass && $next === 'w' => $w,
                    $inClass && $next === 'd' => $d,
                    $inClass && $next === 's' => $s,
                    $inClass && in_array($next, ['W', 'D', 'S', 'b', 'B'], true) => throw new InvalidArgumentException("\\{$next} inside a character class is not supported."),
                    $next === 'w' => "[{$w}]",
                    $next === 'W' => "[^{$w}]",
                    $next === 'd' => "[{$d}]",
                    $next === 'D' => "[^{$d}]",
                    $next === 's' => "[{$s}]",
                    $next === 'S' => "[^{$s}]",
                    $next === 'b' => $boundary,
                    $next === 'B' => $notBoundary,
                    $next === 'A' => '\A',
                    $next === 'Z' => '\z',
                    $next === '~' => '\~',
                    default => '\\'.$next,
                };

                continue;
            }

            if ($inClass) {
                // A ']' right after '[' or '[^' is literal, as in Python.
                if ($char === ']' && $i > $classStart) {
                    $inClass = false;
                }
                $out .= $char === '~' ? '\~' : $char;

                continue;
            }

            if ($char === '[') {
                $inClass = true;
                $classStart = $i + 1;
                if ($i + 1 < $length && $python[$i + 1] === '^') {
                    $out .= '[^';
                    $i++;
                    $classStart = $i + 1;

                    continue;
                }
            } elseif ($char === '(' && substr($python, $i, 3) === '(?P') {
                throw new InvalidArgumentException('Named groups are not supported.');
            } elseif ($char === '$') {
                // Python's $ (no MULTILINE) also matches before a final newline, like PCRE's default.
                $out .= '$';

                continue;
            }
            $out .= $char === '~' ? '\~' : $char;
        }

        if ($inClass) {
            throw new InvalidArgumentException('Unterminated character class.');
        }

        return $this->patterns[$python] = '~'.$out.'~u';
    }

    /** re.sub(pattern, replacement, text) with a PCRE replacement string ($1 for \1). */
    public function sub(string $pythonPattern, string $replacement, string $subject): string
    {
        return self::checked(preg_replace($this->regex($pythonPattern), $replacement, $subject));
    }

    /**
     * re.search(): the match groups (0 = whole match), or null.
     *
     * @return array<int, string>|null
     */
    public function search(string $pythonPattern, string $subject): ?array
    {
        $found = preg_match($this->regex($pythonPattern), $subject, $match);
        self::checked($found);

        return $found === 1 ? $match : null;
    }

    /**
     * re.findall() for a pattern with at most one group.
     *
     * @return list<string>
     */
    public function findAll(string $pythonPattern, string $subject, int $group = 0): array
    {
        self::checked(preg_match_all($this->regex($pythonPattern), $subject, $matches));

        return $matches[$group];
    }

    /**
     * Fail loudly on a PCRE error (backtrack limit, bad UTF-8) instead of returning a wrong answer.
     *
     * @template T
     *
     * @param  T  $result
     * @return T
     */
    public static function checked(mixed $result): mixed
    {
        if ($result === null || $result === false) {
            throw new \RuntimeException('Regular expression failed: '.preg_last_error_msg());
        }

        return $result;
    }

    /** re.escape() for a literal phrase used inside a translated pattern. */
    public static function escape(string $literal): string
    {
        return preg_quote($literal, '~');
    }
}
