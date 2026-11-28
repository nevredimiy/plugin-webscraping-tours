<?php

declare(strict_types=1);

namespace EventImporter\Dedup;

use EventImporter\Normalization\TextKey;

/**
 * 0..100 similarity of two event titles (or venue names), word based.
 *
 * 1. Titles are reduced to meaningful words: accents/punctuation removed, stop words (es/ca/en), years,
 *    numbers, roman numerals and edition words dropped, naive plural stemming, and city names removed
 *    (the city is compared separately; "... de Alicante" must not make titles look alike).
 * 2. Words match fuzzily: equal; or 5+ letters with similar_text >= 85% (typos); or a common prefix of
 *    5+ letters covering 70% of the shorter word (mercado/mercadillo, exposicion/exposicione).
 * 3. coverage(A) = share of A's words found in B. Score = 35% * min(coverage) + 65% * max(coverage):
 *    a title that is a fuller version of the other still scores high ("Festitíteres" vs
 *    "Festitíteres. 39º Festival Internacional de Títeres"), while one different key word lowers it
 *    ("Exposición Permanente MARQ" vs "... MACA" = 67, i.e. review, not duplicate).
 *    One-word titles are damped (x0.8): "Concierto" is contained in every concert title.
 *
 * Whole-string metrics (similar_text/levenshtein over the title) are deliberately not used: two
 * substitutions turn "Exposición Permanente MARQ" into "... MACA" and would score 92%.
 */
final class TitleSimilarity
{
    private const STOP_WORDS = [
        // es
        'a', 'al', 'con', 'de', 'del', 'el', 'en', 'la', 'las', 'lo', 'los', 'para', 'por', 'un', 'una', 'unos', 'unas', 'y', 'e', 'o', 'u', 'su', 'sus',
        // ca / valencià
        'als', 'amb', 'els', 'i', 'les', 'per', 'd', 'l', 'n', 's',
        // en
        'an', 'and', 'at', 'by', 'for', 'from', 'in', 'of', 'on', 'or', 'the', 'to', 'with',
        // edition noise
        'edicion', 'edicio', 'edition', 'ed', 'aniversario', 'anniversary', 'th', 'nd', 'rd', 'st',
    ];

    private const ROMAN      = '/^(?=[ivxlc]+$)c{0,3}(xc|xl|l?x{0,3})(ix|iv|v?i{0,3})$/';
    private const WORD_MATCH = 85.0;

    /** @var array<string, list<string>> */
    private array $cache = [];

    /** @var list<string> City name keys, longest first. */
    private array $cityKeys;

    /** @param list<string> $cityKeys TextKey'd city names to remove from titles. */
    public function __construct(array $cityKeys = [])
    {
        usort($cityKeys, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->cityKeys = $cityKeys;
    }

    public function score(string $a, string $b): int
    {
        $ta = $this->tokens($a);
        $tb = $this->tokens($b);

        if ($ta === [] || $tb === []) {
            // Nothing meaningful left (e.g. the title is just a city name): compare raw keys.
            $ka = TextKey::make($a);
            $kb = TextKey::make($b);
            if ($ka === '' || $kb === '') {
                return 0;
            }
            similar_text($ka, $kb, $percent);
            return (int) round($percent);
        }

        $sa = implode(' ', $ta);
        $sb = implode(' ', $tb);
        if ($sa === $sb) {
            return 100;
        }

        $ua   = array_values(array_unique($ta));
        $ub   = array_values(array_unique($tb));
        $covA = $this->coverage($ua, $ub);
        $covB = $this->coverage($ub, $ua);

        $score = (0.35 * min($covA, $covB) + 0.65 * max($covA, $covB)) * 100;
        if (min(count($ua), count($ub)) === 1) {
            $score *= 0.8;
        }

        return (int) round(min(100, $score));
    }

    /** @return list<string> */
    public function tokens(string $text): array
    {
        if (isset($this->cache[$text])) {
            return $this->cache[$text];
        }

        $key = ' ' . TextKey::make($text) . ' ';
        foreach ($this->cityKeys as $city) {
            if (str_contains($key, ' ' . $city . ' ')) {
                $key = str_replace(' ' . $city . ' ', ' ', $key);
            }
        }

        $tokens = [];
        foreach (explode(' ', trim($key)) as $word) {
            if ($word === '' || in_array($word, self::STOP_WORDS, true) || ctype_digit($word)
                || preg_match('/^\d+(o|a|e|er|th|st|nd|rd)$/', $word) || preg_match(self::ROMAN, $word)) {
                continue;
            }
            if (strlen($word) > 4 && str_ends_with($word, 's')) {
                $word = substr($word, 0, -1); // visitas -> visita, markets -> market
            }
            $tokens[] = $word;
        }

        if (count($this->cache) > 2000) {
            $this->cache = [];
        }

        return $this->cache[$text] = $tokens;
    }

    private function commonPrefix(string $a, string $b): string
    {
        $length = min(strlen($a), strlen($b));
        $i      = 0;
        while ($i < $length && $a[$i] === $b[$i]) {
            $i++;
        }

        return substr($a, 0, $i);
    }

    /**
     * Share of $from words that have a (fuzzy) match in $in.
     *
     * @param list<string> $from
     * @param list<string> $in
     */
    private function coverage(array $from, array $in): float
    {
        $matched = 0;
        foreach ($from as $word) {
            foreach ($in as $other) {
                if ($word === $other) {
                    $matched++;
                    continue 2;
                }
                if (strlen($word) >= 5 && strlen($other) >= 5) {
                    $prefix = strlen((string) $this->commonPrefix($word, $other));
                    similar_text($word, $other, $percent);
                    if ($percent >= self::WORD_MATCH || ($prefix >= 5 && $prefix >= 0.7 * min(strlen($word), strlen($other)))) {
                        $matched++;
                        continue 2;
                    }
                }
            }
        }

        return $from === [] ? 0.0 : $matched / count($from);
    }
}
