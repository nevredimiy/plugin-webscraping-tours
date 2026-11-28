<?php
$p = EventImporter\Plugin::instance();
$posts = json_decode($p->events->find(3)['post_ids'], true);
// manual publish of EN by an editor
wp_update_post(['ID' => $posts['en'], 'post_status' => 'publish']);
echo "after publish: ", $p->events->find(3)['status'], " | ", get_permalink($posts['en']), "\n";
