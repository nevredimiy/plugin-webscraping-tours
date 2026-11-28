<?php

declare(strict_types=1);

namespace EventImporter\Publishing;

/**
 * WPML through its documented hooks (wpml_* filters/actions).
 * NOT TESTED: WPML is commercial and not installed in the dev environment. Verify on a WPML site before use.
 */
final class WpmlLinker implements TranslationLinker
{
    private const POST_TYPE = 'mec-events';

    public static function isAvailable(): bool
    {
        return defined('ICL_SITEPRESS_VERSION') && has_filter('wpml_active_languages');
    }

    public function name(): string
    {
        return 'WPML';
    }

    public function languages(): array
    {
        $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);

        return is_array($languages) ? array_values(array_map('strval', array_keys($languages))) : [];
    }

    public function defaultLanguage(): string
    {
        return (string) apply_filters('wpml_default_language', null);
    }

    public function setPostLanguage(int $postId, string $lang): void
    {
        do_action('wpml_set_element_language_details', [
            'element_id'    => $postId,
            'element_type'  => 'post_' . self::POST_TYPE,
            'trid'          => false,
            'language_code' => $lang,
        ]);
    }

    public function linkPosts(array $posts): void
    {
        if (count($posts) < 2) {
            return;
        }
        $default = $this->defaultLanguage();
        $source  = $posts[$default] ?? reset($posts);
        $trid    = apply_filters('wpml_element_trid', null, $source, 'post_' . self::POST_TYPE);
        $srcLang = (string) array_search($source, $posts, true);

        foreach ($posts as $lang => $postId) {
            if ($postId === $source) {
                continue;
            }
            do_action('wpml_set_element_language_details', [
                'element_id'           => $postId,
                'element_type'         => 'post_' . self::POST_TYPE,
                'trid'                 => $trid,
                'language_code'        => $lang,
                'source_language_code' => $srcLang,
            ]);
        }
    }

    public function translateTerm(int $termId, string $taxonomy, string $lang): ?int
    {
        $translated = apply_filters('wpml_object_id', $termId, $taxonomy, false, $lang);

        return $translated ? (int) $translated : null;
    }

    public function problems(string $postType, string $taxonomy): array
    {
        return ['WPML support is untested: check the result on a staging copy first.'];
    }
}
