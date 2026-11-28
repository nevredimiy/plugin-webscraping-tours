<?php

declare(strict_types=1);

namespace EventImporter\Publishing;

/** Single-language site: only the site language is published, nothing to link. */
final class NullLinker implements TranslationLinker
{
    public function name(): string
    {
        return 'none';
    }

    public function languages(): array
    {
        return [$this->defaultLanguage()];
    }

    public function defaultLanguage(): string
    {
        return substr((string) get_locale(), 0, 2) ?: 'en';
    }

    public function setPostLanguage(int $postId, string $lang): void
    {
    }

    public function linkPosts(array $posts): void
    {
    }

    public function translateTerm(int $termId, string $taxonomy, string $lang): int
    {
        return $termId;
    }

    public function problems(string $postType, string $taxonomy): array
    {
        return ['No multilingual plugin (Polylang or WPML): only the site language is published.'];
    }

    /** Picks the adapter for the active multilingual plugin. */
    public static function detect(): TranslationLinker
    {
        if (PolylangLinker::isAvailable()) {
            return new PolylangLinker();
        }
        if (WpmlLinker::isAvailable()) {
            return new WpmlLinker();
        }

        return new self();
    }
}
