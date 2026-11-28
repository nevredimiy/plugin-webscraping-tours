<?php

declare(strict_types=1);

namespace EventImporter\Sources\Support;

/**
 * Tiny path language for field maps (not full JSONPath):
 *   "a.b.c"              nested keys
 *   "items[0].name"      list index
 *   "category[].text"    collect from every list element (returns a list)
 *   "x|y|z"              first non-empty of several paths
 *   "https://site/{{slug}}"  template: {{path}} placeholders replaced with values
 * A map value may also be a JSON array of paths: their (list) results are merged.
 */
final class JsonPath
{
    /** @param array<mixed> $data */
    public static function get(array $data, mixed $expression): mixed
    {
        if (is_array($expression)) {
            $merged = [];
            foreach ($expression as $part) {
                $value  = self::get($data, $part);
                $merged = array_merge($merged, is_array($value) ? $value : ($value === null || $value === '' ? [] : [$value]));
            }
            return array_values(array_unique(array_map('strval', array_filter($merged, 'is_scalar'))));
        }

        $expression = trim((string) $expression);
        if ($expression === '') {
            return null;
        }

        if (str_contains($expression, '{{')) {
            return preg_replace_callback('/\{\{\s*([^}]+?)\s*\}\}/', static function (array $m) use ($data): string {
                $value = self::get($data, $m[1]);
                return is_scalar($value) ? rawurlencode((string) $value) : '';
            }, $expression);
        }

        foreach (explode('|', $expression) as $path) {
            $value = self::resolve($data, trim($path));
            if ($value !== null && $value !== '' && $value !== []) {
                return $value;
            }
        }

        return null;
    }

    public static function string(mixed $value): string
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param array<mixed> $data */
    private static function resolve(array $data, string $path): mixed
    {
        $current = $data;
        $segments = preg_split('/\.(?![^\[]*\])/', $path) ?: [];

        foreach ($segments as $index => $segment) {
            if (!preg_match('/^([^\[]*)((?:\[\d*\])*)$/', $segment, $m)) {
                return null;
            }
            if ($m[1] !== '') {
                if (!is_array($current) || !array_key_exists($m[1], $current)) {
                    return null;
                }
                $current = $current[$m[1]];
            }

            preg_match_all('/\[(\d*)\]/', $m[2], $brackets);
            foreach ($brackets[1] as $bracket) {
                if (!is_array($current)) {
                    return null;
                }
                if ($bracket === '') {
                    // Collect: apply the rest of the path to each element.
                    $rest = implode('.', array_slice($segments, $index + 1));
                    $out  = [];
                    foreach ($current as $item) {
                        $value = $rest === '' ? $item : (is_array($item) ? self::resolve($item, $rest) : null);
                        if (is_array($value)) {
                            array_push($out, ...array_values($value));
                        } elseif ($value !== null && $value !== '') {
                            $out[] = $value;
                        }
                    }
                    return $out;
                }
                $current = $current[(int) $bracket] ?? null;
            }
        }

        return $current;
    }
}
