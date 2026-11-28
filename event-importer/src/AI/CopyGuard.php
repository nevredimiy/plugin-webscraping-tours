<?php

declare(strict_types=1);

namespace EventImporter\AI;

use EventImporter\Normalization\TextKey;

/**
 * Detects text reused from the source: share of the generated text's 5-word sequences
 * that also occur in the source text (same language only; translations never match).
 */
final class CopyGuard
{
    private const SHINGLE = 5;

    /** 0.0 (original) .. 1.0 (fully copied). */
    public static function overlap(string $source, string $generated): float
    {
        $generatedShingles = self::shingles($generated);
        if ($generatedShingles === []) {
            return 0.0;
        }
        $sourceShingles = array_flip(self::shingles($source));
        $hits = 0;
        foreach ($generatedShingles as $shingle) {
            if (isset($sourceShingles[$shingle])) {
                $hits++;
            }
        }

        return $hits / count($generatedShingles);
    }

    /** @return list<string> */
    private static function shingles(string $text): array
    {
        $words = array_values(array_filter(explode(' ', TextKey::make($text))));
        $out   = [];
        for ($i = 0, $n = count($words) - self::SHINGLE; $i <= $n; $i++) {
            $out[] = implode(' ', array_slice($words, $i, self::SHINGLE));
        }

        return array_values(array_unique($out));
    }
}
