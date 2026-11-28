<?php
/**
 * Dev content bootstrap. Run via: bin/wp eval-file /eia-bin/setup-content.php
 * Idempotent: safe to run multiple times.
 *
 * - Polylang: languages en (default), es, ru; mec-events + mec_category translatable.
 * - MEC: a few test categories in three languages, linked as translations.
 */

if (!defined('WP_CLI') || !WP_CLI) {
    exit(1);
}

$languages = [
    ['locale' => 'en_US', 'slug' => 'en', 'name' => 'English', 'flag' => 'gb', 'term_group' => 0],
    ['locale' => 'es_ES', 'slug' => 'es', 'name' => 'Español', 'flag' => 'es', 'term_group' => 1],
    ['locale' => 'ru_RU', 'slug' => 'ru', 'name' => 'Русский', 'flag' => 'ru', 'term_group' => 2],
];

// [en, es, ru]
$categories = [
    ['Concerts', 'Conciertos', 'Концерты'],
    ['Festivals', 'Fiestas y festivales', 'Фестивали'],
    ['Exhibitions', 'Exposiciones', 'Выставки'],
    ['Theatre', 'Teatro', 'Театр'],
    ['Sports', 'Deportes', 'Спорт'],
    ['Family', 'Familiar', 'Для всей семьи'],
    ['Gastronomy', 'Gastronomía', 'Гастрономия'],
    ['Guided tours', 'Visitas guiadas', 'Экскурсии'],
];

$mecActive = post_type_exists('mec-events') && taxonomy_exists('mec_category');

// ---------------------------------------------------------------- Polylang
if (!function_exists('PLL') || !PLL() || !isset(PLL()->model->languages)) {
    WP_CLI::error('Polylang is not active or its API is not available (expected Polylang 3.7+).');
}

$pll = PLL();
foreach ($languages as $lang) {
    if ($pll->model->get_language($lang['slug'])) {
        WP_CLI::log("Language {$lang['slug']}: exists");
        continue;
    }
    $result = $pll->model->languages->add($lang);
    if (is_wp_error($result)) {
        WP_CLI::error("Language {$lang['slug']}: " . $result->get_error_message());
    }
    WP_CLI::success("Language {$lang['slug']}: added");
}

$errors = $pll->options->set('default_lang', 'en');
if ($mecActive) {
    $postTypes  = array_unique(array_merge((array) $pll->options->get('post_types'), ['mec-events']));
    $taxonomies = array_unique(array_merge((array) $pll->options->get('taxonomies'), ['mec_category']));
    $errors->merge_from($pll->options->set('post_types', array_values($postTypes)));
    $errors->merge_from($pll->options->set('taxonomies', array_values($taxonomies)));
}
if ($errors->has_errors()) {
    WP_CLI::warning('Polylang options: ' . implode('; ', $errors->get_error_messages()));
}
$pll->options->save();
WP_CLI::log('Polylang options: post_types=' . implode(',', (array) $pll->options->get('post_types'))
    . ' taxonomies=' . implode(',', (array) $pll->options->get('taxonomies')));

// Assign default language to content created before Polylang languages existed.
$pll->model->set_language_in_mass();

// ---------------------------------------------------------------- MEC categories
if (!$mecActive) {
    WP_CLI::warning('MEC is not active: skipping mec_category test terms.');
    return;
}

$langSlugs = array_column($languages, 'slug');
foreach ($categories as $names) {
    $baseSlug     = sanitize_title($names[0]);
    $translations = [];

    foreach ($langSlugs as $i => $lang) {
        $slug = $lang === 'en' ? $baseSlug : "{$baseSlug}-{$lang}";
        $term = get_term_by('slug', $slug, 'mec_category');

        if (!$term) {
            $created = wp_insert_term($names[$i], 'mec_category', ['slug' => $slug]);
            if (is_wp_error($created)) {
                WP_CLI::warning("Category {$slug}: " . $created->get_error_message());
                continue;
            }
            $termId = (int) $created['term_id'];
            WP_CLI::log("Category {$slug}: created");
        } else {
            $termId = (int) $term->term_id;
        }

        pll_set_term_language($termId, $lang);
        $translations[$lang] = $termId;
    }

    pll_save_term_translations($translations);
}

WP_CLI::success('Test content is ready.');
