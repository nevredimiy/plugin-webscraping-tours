<?php
/**
 * Banner + MEC publishing checks. Included from tests/run.php ($check, $dt, $settings in scope).
 * The integration part needs MEC + Polylang and cleans up everything it creates.
 */

use EventImporter\AI\GeneratedContent;
use EventImporter\Banner\BannerGenerator;
use EventImporter\Banner\DateLabel;
use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Plugin;
use EventImporter\Publishing\MecPublisher;
use EventImporter\Settings\Settings;

if (!isset($check)) {
    exit(1);
}

// ---------------------------------------------------------------- date labels
$check('date: single day + time (en)', DateLabel::range($dt('2026-12-05 19:30'), $dt('2026-12-05 21:00'), true, 'en'), '5 December 2026, 19:30');
$check('date: same month (es)', DateLabel::range($dt('2026-12-01 00:00'), $dt('2026-12-08 23:59'), false, 'es'), '1–8 de diciembre de 2026');
$check('date: same month (ru)', DateLabel::range($dt('2026-12-01 00:00'), $dt('2026-12-08 23:59'), false, 'ru'), '1–8 декабря 2026');
$check('date: across months (en)', DateLabel::range($dt('2026-11-28 00:00'), $dt('2026-12-03 23:59'), false, 'en'), '28 November – 3 December 2026');
$check('date: across years (es)', DateLabel::range($dt('2026-12-28 00:00'), $dt('2027-01-03 23:59'), false, 'es'), '28 de diciembre de 2026 – 3 de enero de 2027');
$check('city: ru name / fallback', [DateLabel::city('Alicante', 'ru'), DateLabel::city('Orxeta', 'ru'), DateLabel::city('Alicante', 'en')], ['Аликанте', 'Orxeta', 'Alicante']);

// ---------------------------------------------------------------- banner rendering
$pubEvent = new NormalizedEvent('t', 'x1', 'https://example.test/e', 'Concierto de Navidad', 'concierto navidad', 'Texto.',
    $dt('2026-12-20 20:00'), $dt('2026-12-20 22:00'), true, true, false, null, 'Alicante', 'alicante', 'ADDA Auditorio',
    'Paseo Campoamor, 03010 Alicante', 38.35, -0.48, ['Música'], [], 'Ayuntamiento', '', 'es');
if (BannerGenerator::isSupported()) {
    $bannerSettings = static fn () => ['banner' => ['width' => 800, 'height' => 420]];
    add_filter('pre_option_' . Settings::OPTION, $bannerSettings);
    $jpeg = (new BannerGenerator(new Settings()))->render(str_repeat('Очень длинный заголовок события ', 6), $pubEvent, 'ru');
    remove_filter('pre_option_' . Settings::OPTION, $bannerSettings);
    $info = getimagesizefromstring($jpeg);
    $check('banner: size from settings, JPEG', [$info[0] ?? 0, $info[1] ?? 0, $info['mime'] ?? ''], [800, 420, 'image/jpeg']);
}

// ---------------------------------------------------------------- MEC publishing (integration)
if (!MecPublisher::isAvailable() || !function_exists('pll_get_post_translations')) {
    WP_CLI::log('MEC or Polylang not active: publishing integration checks skipped.');
    return;
}

$plugin   = Plugin::instance();
$texts    = [
    'en' => ['title' => 'Christmas Concert', 'excerpt' => 'Carols by the city choir.', 'description' => "First paragraph.\n\nSecond paragraph."],
    'es' => ['title' => 'Concierto de Navidad', 'excerpt' => 'Villancicos del coro municipal.', 'description' => "Primer párrafo.\n\nSegundo párrafo."],
    'ru' => ['title' => 'Рождественский концерт', 'excerpt' => 'Рождественские песни городского хора.', 'description' => "Первый абзац.\n\nВторой абзац."],
];
$fakeId  = 999000 + random_int(1, 999);
$created = [];
try {
    $posts   = $plugin->publisher->publish($fakeId, $pubEvent, new GeneratedContent($texts, 'test', $pubEvent->contentHash()), []);
    $created = array_values($posts);
    global $wpdb;

    $check('publish: three posts', array_keys($posts), ['en', 'es', 'ru']);
    $check('publish: linked translations', pll_get_post_translations($posts['en']), $posts);
    $check('publish: languages', array_map('pll_get_post_language', $posts), ['en' => 'en', 'es' => 'es', 'ru' => 'ru']);
    $check('publish: drafts by default', array_values(array_unique(array_map('get_post_status', $posts))), ['draft']);
    $check('publish: MEC date row', $wpdb->get_row($wpdb->prepare("SELECT dstart, dend FROM {$wpdb->prefix}mec_dates WHERE post_id = %d", $posts['es']), ARRAY_A), ['dstart' => '2026-12-20', 'dend' => '2026-12-20']);
    $check('publish: MEC time meta (20:00-22:00)', [get_post_meta($posts['es'], 'mec_start_day_seconds', true), get_post_meta($posts['es'], 'mec_end_day_seconds', true)], ['72000', '79200']);
    $check('publish: location term with coordinates', [wp_get_object_terms($posts['ru'], 'mec_location', ['fields' => 'names']), get_term_meta((int) get_post_meta($posts['ru'], 'mec_location_id', true), 'latitude', true)], [['ADDA Auditorio'], '38.35']);
    $check('publish: content paragraphs + excerpt', [get_post($posts['en'])->post_content, get_post($posts['ru'])->post_excerpt], ["<p>First paragraph.</p>\n\n<p>Second paragraph.</p>", 'Рождественские песни городского хора.']);
    $check('publish: banner set', array_map(static fn (int $id): bool => BannerGenerator::isPluginBanner((int) get_post_thumbnail_id($id)), $posts), ['en' => true, 'es' => true, 'ru' => true]);

    // Human edit on ES is kept; EN gets the new AI title; the replaced EN banner is deleted.
    wp_update_post(['ID' => $posts['es'], 'post_title' => 'Editado a mano']);
    $oldBanner = (int) get_post_thumbnail_id($posts['en']);
    $texts['en']['title'] = 'Christmas Concert 2026';
    $texts['es']['title'] = 'Concierto (IA)';
    $again = $plugin->publisher->publish($fakeId, $pubEvent, new GeneratedContent($texts, 'test', $pubEvent->contentHash()), $posts);
    $check('update: same posts', $again, $posts);
    $check('update: human title kept, AI title applied', [get_the_title($posts['es']), get_the_title($posts['en'])], ['Editado a mano', 'Christmas Concert 2026']);
    $check('update: old banner removed', get_post($oldBanner), null);
} finally {
    foreach ($created as $postId) {
        $thumb = (int) get_post_thumbnail_id($postId);
        if ($thumb > 0) {
            wp_delete_attachment($thumb, true);
        }
        wp_delete_post($postId, true);
    }
    foreach (['ADDA Auditorio' => 'mec_location', 'Ayuntamiento' => 'mec_organizer'] as $name => $tax) {
        $term = get_term_by('name', $name, $tax);
        if ($term instanceof WP_Term && $term->count === 0) {
            wp_delete_term($term->term_id, $tax);
        }
    }
}
