<?php
// Signatures of third-party plugin APIs used by Event Importer. Static analysis only, never loaded at runtime.

class MEC
{
    /** @return object */
    public static function getInstance(string $file, string $class_name = ''): object
    {
        return new stdClass();
    }
}

/** @return array<int, mixed>|false */
function pll_languages_list(array $args = []) {}
/** @return string|false */
function pll_default_language(string $field = 'slug') {}
function pll_set_post_language(int $post_id, string $lang): bool {}
/** @param array<string, int> $arr */
function pll_save_post_translations(array $arr): array {}
/** @return int|false|null */
function pll_get_term(int $term_id, ?string $lang = null) {}
function pll_is_translated_taxonomy(string $tax): bool {}
function pll_is_translated_post_type(string $post_type): bool {}
