<?php

declare(strict_types=1);

namespace EventImporter\Normalization;

/** Comparison keys: lowercase ASCII, no punctuation, single spaces. */
final class TextKey
{
    public static function make(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = remove_accents($text);
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace("/['’`´]/u", '', $text) ?? $text;        // l'Alfàs -> lalfas
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;

        return trim($text);
    }
}
