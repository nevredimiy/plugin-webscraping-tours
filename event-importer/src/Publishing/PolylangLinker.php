<?php

declare(strict_types=1);

namespace EventImporter\Publishing;

/** Polylang public API (pll_* functions). */
final class PolylangLinker implements TranslationLinker
{
    public static function isAvailable(): bool
    {
        return function_exists('pll_set_post_language') && function_exists('pll_save_post_translations');
    }

    public function name(): string
    {
        return 'Polylang';
    }

    public function languages(): array
    {
        $list = pll_languages_list(['fields' => 'slug']);

        return array_values(array_map('strval', is_array($list) ? $list : []));
    }

    public function defaultLanguage(): string
    {
        return (string) pll_default_language();
    }

    public function setPostLanguage(int $postId, string $lang): void
    {
        pll_set_post_language($postId, $lang);
    }

    public function linkPosts(array $posts): void
    {
        if (count($posts) > 1) {
            pll_save_post_translations($posts);
        }
    }

    public function translateTerm(int $termId, string $taxonomy, string $lang): ?int
    {
        if (!function_exists('pll_is_translated_taxonomy') || !pll_is_translated_taxonomy($taxonomy)) {
            return $termId; // not translated: the same term is shared by all languages
        }
        $translated = pll_get_term($termId, $lang);

        return $translated ? (int) $translated : null;
    }

    public function problems(string $postType, string $taxonomy): array
    {
        $problems = [];
        if (function_exists('pll_is_translated_post_type') && !pll_is_translated_post_type($postType)) {
            $problems[] = sprintf('Polylang: post type "%s" is not translatable (Languages → Settings → Custom post types).', $postType);
        }
        if (function_exists('pll_is_translated_taxonomy') && !pll_is_translated_taxonomy($taxonomy)) {
            $problems[] = sprintf('Polylang: taxonomy "%s" is not translatable; one set of categories is used for all languages.', $taxonomy);
        }

        return $problems;
    }
}
