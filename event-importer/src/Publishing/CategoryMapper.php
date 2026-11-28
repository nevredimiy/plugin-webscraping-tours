<?php

declare(strict_types=1);

namespace EventImporter\Publishing;

use EventImporter\Database\Schema;
use EventImporter\Domain\EventStatus;
use EventImporter\Normalization\TextKey;
use EventImporter\Settings\Settings;

/**
 * Source category names -> MEC category terms, using the "category_map" setting
 * ({"source name": term ID in the site's default language}). Applied at publishing time,
 * so changing the map affects the next publish/update without re-collecting.
 */
final class CategoryMapper
{
    public const TAXONOMY = 'mec_category';

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * @param list<string> $categories Source category names.
     * @return list<int> Term IDs in the default language.
     */
    public function defaultTermIds(array $categories): array
    {
        $map = $this->settings->get('category_map', []);
        if (!is_array($map) || $map === []) {
            return [];
        }

        $byKey = [];
        foreach ($map as $name => $ids) {
            $byKey[TextKey::make((string) $name)] = array_map('intval', (array) $ids);
        }

        $out = [];
        foreach ($categories as $category) {
            foreach ($byKey[TextKey::make($category)] ?? [] as $id) {
                if ($id > 0) {
                    $out[] = $id;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param list<string> $categories
     * @return list<int> Term IDs for $lang (missing translations are skipped).
     */
    public function termIds(array $categories, string $lang, TranslationLinker $linker): array
    {
        $out = [];
        foreach ($this->defaultTermIds($categories) as $id) {
            $translated = $linker->translateTerm($id, self::TAXONOMY, $lang);
            if ($translated !== null && $translated > 0) {
                $out[] = $translated;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Distinct source categories of usable events, most frequent first (for the mapping screen).
     *
     * @return array<string, array{count: int, sources: list<string>}>
     */
    public function sourceCategories(): array
    {
        global $wpdb;
        $table    = Schema::eventsTable();
        $statuses = [EventStatus::Ready->value, EventStatus::Generated->value, EventStatus::Draft->value, EventStatus::Published->value, EventStatus::Review->value];
        $in       = implode(',', array_fill(0, count($statuses), '%s'));
        $rows     = $wpdb->get_results($wpdb->prepare("SELECT source_id, normalized_data FROM {$table} WHERE status IN ({$in})", $statuses), ARRAY_A);

        $out = [];
        foreach ((array) $rows as $row) {
            $data = json_decode((string) $row['normalized_data'], true);
            foreach ((array) ($data['categories'] ?? []) as $category) {
                $category = trim((string) $category);
                if ($category === '') {
                    continue;
                }
                $out[$category]['count'] = ($out[$category]['count'] ?? 0) + 1;
                $out[$category]['sources'][] = (string) $row['source_id'];
            }
        }
        foreach ($out as &$item) {
            $item['sources'] = array_values(array_unique($item['sources']));
        }
        unset($item);
        uasort($out, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return $out;
    }
}
