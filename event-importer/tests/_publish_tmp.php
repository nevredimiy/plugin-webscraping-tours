<?php
use EventImporter\AI\GeneratedContent;
use EventImporter\Normalization\NormalizedEvent;
global $wpdb;
$p = EventImporter\Plugin::instance();
$cat = fn ($slug) => get_term_by('slug', $slug, 'mec_category')->term_id;
$p->settings->update(['category_map' => ['Teatro' => $cat('theatre'), 'Festivales' => $cat('festivals'), 'Familiar' => $cat('family')]]);

$row = $p->events->find(3);
$e = NormalizedEvent::fromArray(json_decode($row['normalized_data'], true));
$texts = [
  'en' => ['title' => 'Festitíteres 2026: International Puppet Festival', 'excerpt' => 'Eight days of puppet theatre for families.', 'description' => "Para one EN.\n\nPara two EN."],
  'es' => ['title' => 'Festitíteres 2026: Festival Internacional de Títeres', 'excerpt' => 'Ocho días de títeres para toda la familia.', 'description' => "Párrafo uno ES.\n\nPárrafo dos ES."],
  'ru' => ['title' => 'Festitíteres 2026: фестиваль кукольного театра', 'excerpt' => 'Восемь дней кукольного театра для всей семьи.', 'description' => "Абзац один.\n\nАбзац два."],
];
$content = new GeneratedContent($texts, 'test', $e->contentHash());
$posts = $p->publisher->publish(3, $e, $content, []);
echo "posts: ", json_encode($posts), "\n";
foreach ($posts as $lang => $id) {
  $post = get_post($id);
  $cats = wp_get_object_terms($id, 'mec_category', ['fields' => 'slugs']);
  $loc  = wp_get_object_terms($id, 'mec_location', ['fields' => 'names']);
  $dates = $wpdb->get_row("SELECT dstart, dend FROM {$wpdb->prefix}mec_dates WHERE post_id=$id", ARRAY_A);
  printf("%s #%d %s lang=%s title=%s | cats=%s | loc=%s | allday=%s | dates=%s..%s | thumb=%d | excerpt=%s\n", $lang, $id, $post->post_status, pll_get_post_language($id), $post->post_title,
    implode(',', $cats), implode(',', $loc), get_post_meta($id, 'mec_allday', true), $dates['dstart'] ?? '-', $dates['dend'] ?? '-', get_post_thumbnail_id($id), mb_substr($post->post_excerpt, 0, 20));
}
echo "translations of en: ", json_encode(pll_get_post_translations($posts['en'])), "\n";

// human edit on ES, then republish with new texts
wp_update_post(['ID' => $posts['es'], 'post_title' => 'Título editado a mano']);
$texts['en']['title'] = 'Festitíteres 2026 (updated)';
$texts['es']['title'] = 'Título nuevo de la IA';
$again = $p->publisher->publish(3, $e, new GeneratedContent($texts, 'test', $e->contentHash()), $posts);
echo "same ids: ", $again === $posts ? 'yes' : 'no', " | en=", get_the_title($again['en']), " | es=", get_the_title($again['es']), "\n";
echo "attachments: ", count(get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => '_eia_banner_key', 'fields' => 'ids', 'numberposts' => -1])), "\n";
$p->events->update(3, ['post_ids' => $posts, 'status' => 'draft']);
