<?php

declare(strict_types=1);

namespace Clogd\Extension;

/**
 * Scans directive text for separators outside [ ], { } and " ", and strips comment lines.
 */
final class Scanner
{
    /** @return list<string> trimmed parts; empty parts kept */
    public static function split(string $s, string $separator): array
    {
        if ($separator !== '' && self::flat($s)) {
            return array_map(trim(...), explode($separator, $s));
        }
        $parts = [];
        $start = 0;
        foreach (self::topLevel($s) as $i => $top) {
            if ($top && $s[$i] === $separator) {
                $parts[] = trim(substr($s, $start, $i - $start));
                $start = $i + 1;
            }
        }
        $parts[] = trim(substr($s, $start));

        return $parts;
    }

    /** @return list<string> non-empty trimmed parts */
    public static function list(string $s, string $separator = ','): array
    {
        return array_values(array_filter(self::split($s, $separator), static fn(string $p): bool => $p !== ''));
    }

    public static function first(string $s, string $char): ?int
    {
        if (self::flat($s)) {
            $i = strpos($s, $char);
            return $i === false ? null : $i;
        }
        foreach (self::topLevel($s) as $i => $top) {
            if ($top && $s[$i] === $char) {
                return $i;
            }
        }
        return null;
    }

    public static function last(string $s, string $char): ?int
    {
        if (self::flat($s)) {
            $i = strrpos($s, $char);
            return $i === false ? null : $i;
        }
        $found = null;
        foreach (self::topLevel($s) as $i => $top) {
            if ($top && $s[$i] === $char) {
                $found = $i;
            }
        }
        return $found;
    }

    /** Returns the text outside brackets and quotes. */
    public static function outside(string $s): string
    {
        if (self::flat($s)) {
            return $s;
        }
        $out = '';
        foreach (self::topLevel($s) as $i => $top) {
            if ($top) {
                $out .= $s[$i];
            }
        }
        return $out;
    }

    /**
     * Returns the offset of the start of a target's last block.
     *
     * That is the "[" or "{" that matches a final "]" or "}".
     */
    public static function blockStart(string $s): ?int
    {
        if (!str_ends_with($s, ']') && !str_ends_with($s, '}')) {
            return null;
        }
        $stack = [];
        $quoted = false;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($quoted && $c === '\\') {
                $i++; // skip the escaped character
            } elseif ($c === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && ($c === '[' || $c === '{')) {
                $stack[] = $i;
            } elseif (!$quoted && ($c === ']' || $c === '}') && $stack !== []) {
                $open = array_pop($stack);
                if ($i === $n - 1) {
                    return ($s[$open] === '[') === ($c === ']') ? $open : null;
                }
            }
        }
        return null;
    }

    public static function balanced(string $s): bool
    {
        if (self::flat($s)) {
            return true;
        }
        $stack = [];
        $quoted = false;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($quoted && $c === '\\') {
                $i++; // skip the escaped character
            } elseif ($c === '"') {
                $quoted = !$quoted;
            } elseif ($quoted) {
                continue;
            } elseif ($c === '[' || $c === '{') {
                $stack[] = $c;
            } elseif ($c === ']' || $c === '}') {
                if (array_pop($stack) !== ($c === ']' ? '[' : '{')) {
                    return false;
                }
            }
        }
        return !$quoted && $stack === [];
    }

    /**
     * Returns the offset of the quote that closes the one at $open; null when unclosed.
     *
     * Escaped quotes are skipped.
     */
    public static function closingQuote(string $s, int $open): ?int
    {
        for ($i = $open + 1, $n = strlen($s); $i < $n; $i++) {
            if ($s[$i] === '\\') {
                $i++;
            } elseif ($s[$i] === '"') {
                return $i;
            }
        }
        return null;
    }

    /** Strips the quotes and turns \" into " and \\ into \; other backslashes stay. Unquoted text is returned as it is. */
    public static function unquote(string $s): string
    {
        $s = trim($s);
        if (strlen($s) < 2 || $s[0] !== '"' || $s[-1] !== '"') {
            return $s;
        }
        return preg_replace('/\\\\(["\\\\])/', '$1', substr($s, 1, -1)) ?? substr($s, 1, -1);
    }

    /** Drops lines whose first non-whitespace character is "#". */
    public static function stripComments(string $s): string
    {
        if (!str_contains($s, '#')) {
            return $s; // the usual case: no comment lines to drop
        }
        $lines = preg_split('/\R/', $s) ?: [$s];
        return implode("\n", array_filter($lines, static fn(string $l): bool => !str_starts_with(ltrim($l), '#')));
    }

    /**
     * Whether $s has no brackets or quotes: then every byte is top level, and the string functions do the
     * work of the byte loops. Most directives are like that.
     */
    private static function flat(string $s): bool
    {
        return strpbrk($s, '"[]{}') === false;
    }

    /** @return array<int, bool> per byte: outside brackets and quotes */
    private static function topLevel(string $s): array
    {
        $mask = [];
        $depth = 0;
        $quoted = false;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($quoted && $c === '\\' && $i + 1 < $n) {
                $mask[$i] = $mask[$i + 1] = false; // an escape inside quotes
                $i++;
            } elseif ($c === '"') {
                $quoted = !$quoted;
                $mask[$i] = false;
            } elseif (!$quoted && ($c === '[' || $c === '{')) {
                $depth++;
                $mask[$i] = false;
            } elseif (!$quoted && ($c === ']' || $c === '}') && $depth > 0) {
                $depth--;
                $mask[$i] = false;
            } else {
                $mask[$i] = !$quoted && $depth === 0;
            }
        }
        return $mask;
    }
}
