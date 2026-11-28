<?php

declare(strict_types=1);

namespace EventImporter\Publishing;

/**
 * Multilingual plugin adapter: language of a post, linking posts as translations, term translations.
 * Implementations: PolylangLinker, WpmlLinker, NullLinker (single-language site).
 */
interface TranslationLinker
{
    public function name(): string;

    /**
     * Language slugs configured on the site (e.g. en, es, ru).
     *
     * @return list<string>
     */
    public function languages(): array;

    public function defaultLanguage(): string;

    /** Must be called right after the post is created, before terms are assigned. */
    public function setPostLanguage(int $postId, string $lang): void;

    /** @param array<string, int> $posts language => post ID */
    public function linkPosts(array $posts): void;

    /** Term ID of the translation of $termId in $lang, or null if there is none. */
    public function translateTerm(int $termId, string $taxonomy, string $lang): ?int;

    /**
     * Problems that prevent correct multilingual publishing (shown in the admin).
     *
     * @return list<string>
     */
    public function problems(string $postType, string $taxonomy): array;
}
