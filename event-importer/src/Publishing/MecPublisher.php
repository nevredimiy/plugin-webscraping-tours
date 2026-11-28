<?php

declare(strict_types=1);

namespace EventImporter\Publishing;

use EventImporter\AI\GeneratedContent;
use EventImporter\Banner\BannerGenerator;
use EventImporter\Logging\Logger;
use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Settings\Settings;
use RuntimeException;
use Throwable;

/**
 * Creates / updates one MEC event post per language and links them as translations.
 *
 * Studied against MEC Lite 6.5.6 sources (wordpress.org SVN); verify against the client's MEC version:
 *  - posts are saved with MEC's own API, MEC_main::save_event() — the same call MEC's importers use.
 *    It writes the mec_* post meta AND MEC's tables (mec_events, mec_dates), which the calendar views query;
 *    writing post meta alone would leave the event invisible in calendars;
 *  - non-repeating event: repeat_status 0, finish = end date; times as 12h + AM/PM;
 *  - location / organizer are taxonomy terms (mec_location, mec_organizer) + mec_location_id / mec_organizer_id
 *    meta; ID 1 means "none". Locations are created here rather than with MEC_main::save_location(), which
 *    geocodes unknown addresses through Google and a plain-HTTP third-party service (up to 20 s per call).
 *
 * Human edits are kept: if the title or content of an existing post differs from what the plugin wrote last
 * time, only dates, place, categories and image are updated.
 */
final class MecPublisher
{
    public const POST_TYPE     = 'mec-events';
    private const NONE         = 1;
    private const META_EVENT   = 'eia_event_id';
    private const META_HASH    = '_eia_written_hash';

    public function __construct(
        private readonly Settings $settings,
        private readonly TranslationLinker $linker,
        private readonly CategoryMapper $categories,
        private readonly BannerGenerator $banners,
        private readonly Logger $logger,
    ) {
    }

    public static function isAvailable(): bool
    {
        return class_exists('MEC') && post_type_exists(self::POST_TYPE) && method_exists(self::mec(), 'save_event');
    }

    /** @return list<string> Languages that will be published. */
    public function languages(GeneratedContent $content): array
    {
        $wanted = array_values(array_intersect(
            array_map('strval', (array) $this->settings->get('publishing.languages', [])),
            $this->linker->languages()
        ));
        if (!$this->linker instanceof NullLinker && $wanted !== []) {
            return array_values(array_filter($wanted, static fn (string $l): bool => isset($content->texts[$l])));
        }

        // Single-language site: publish the site language if we have texts for it, else the first one we have.
        $site = $this->linker->defaultLanguage();

        return [isset($content->texts[$site]) ? $site : (string) array_key_first($content->texts)];
    }

    /**
     * @param array<string, int> $existing language => post ID from earlier runs
     * @return array<string, int> language => post ID
     */
    public function publish(int $eventId, NormalizedEvent $event, GeneratedContent $content, array $existing): array
    {
        if (!self::isAvailable()) {
            throw new RuntimeException('Modern Events Calendar is not active.');
        }

        $languages = $this->languages($content);
        if ($languages === []) {
            throw new RuntimeException('No language to publish (check Publishing → languages and the multilingual plugin).');
        }

        $locationId  = $this->location($event);
        $organizerId = $this->organizer($event);
        $mode        = $this->settings->get('publishing.mode') === Settings::PUBLISH_PUBLISH ? 'publish' : 'draft';
        $author      = $this->author();
        $posts       = [];

        foreach ($languages as $lang) {
            $texts  = $content->texts[$lang];
            $postId = isset($existing[$lang]) && get_post($existing[$lang]) instanceof \WP_Post ? (int) $existing[$lang] : null;
            $post   = $postId !== null ? get_post($postId) : null;

            $title   = $texts['title'];
            $body    = $this->content($texts['description']);
            $excerpt = $texts['excerpt'];
            $status  = $post !== null ? $post->post_status : $mode; // never (un)publish an existing post

            // Keep texts edited by a human after our last write.
            $edited = $post !== null && get_post_meta($postId, self::META_HASH, true) !== self::hash($post->post_title, $post->post_content);
            if ($edited) {
                $title   = $post->post_title;
                $body    = $post->post_content;
                $excerpt = $post->post_excerpt;
            }

            $savedId = (int) self::mec()->save_event($this->mecArgs($event, $title, $body, $status, $locationId, $organizerId, $eventId, $lang), $postId);
            if ($savedId <= 0) {
                throw new RuntimeException("MEC could not save the {$lang} post.");
            }

            $update = ['ID' => $savedId, 'post_excerpt' => $excerpt];
            if ($post === null) {
                $update['post_author'] = $author;
            }
            wp_update_post(wp_slash($update));

            $this->linker->setPostLanguage($savedId, $lang);

            wp_set_object_terms($savedId, $locationId > self::NONE ? [$locationId] : [], 'mec_location');
            wp_set_object_terms($savedId, $organizerId > self::NONE ? [$organizerId] : [], 'mec_organizer');
            wp_set_object_terms($savedId, $this->categories->termIds($event->categories, $lang, $this->linker), CategoryMapper::TAXONOMY);

            if ($this->settings->get('banner.enabled') && BannerGenerator::isSupported()) {
                try {
                    // The banner shows the final title (a human-edited one included).
                    $this->setBanner($savedId, $this->banners->attachment($eventId, $lang, $title, $event, $savedId));
                } catch (Throwable $e) {
                    // A missing image must not block publishing.
                    $this->logger->warning('Banner failed for event #{event_id} ({lang}): {message}', ['event_id' => $eventId, 'lang' => $lang, 'message' => $e->getMessage()]);
                }
            }

            $saved = get_post($savedId);
            if ($saved instanceof \WP_Post) {
                update_post_meta($savedId, self::META_HASH, self::hash($saved->post_title, $saved->post_content));
            }
            $posts[$lang] = $savedId;
        }

        $this->linker->linkPosts($posts);

        return $posts;
    }

    /** Sets the featured image; a previous banner made by the plugin is deleted (custom images are kept). */
    private function setBanner(int $postId, int $attachmentId): void
    {
        $old = (int) get_post_thumbnail_id($postId);
        set_post_thumbnail($postId, $attachmentId);
        if ($old > 0 && $old !== $attachmentId && BannerGenerator::isPluginBanner($old)) {
            wp_delete_attachment($old, true);
        }
    }

    /** @return list<string> */
    public function problems(): array
    {
        $problems = self::isAvailable() ? [] : ['Modern Events Calendar is not active: events stay "generated" until it is.'];

        return array_merge($problems, $this->linker->problems(self::POST_TYPE, CategoryMapper::TAXONOMY));
    }

    public static function eventIdOfPost(int $postId): int
    {
        return (int) get_post_meta($postId, self::META_EVENT, true);
    }

    /** @return array<string, mixed> Arguments for MEC_main::save_event(). */
    private function mecArgs(NormalizedEvent $e, string $title, string $content, string $status, int $locationId, int $organizerId, int $eventId, string $lang): array
    {
        $allDay = $e->isAllDay();
        // All-day events: MEC hides the times; keep the full day range.
        $start = $allDay ? $e->start->setTime(0, 0) : $e->start;
        $end   = $allDay ? $e->end->setTime(23, 59) : $e->end;
        [$sh, $sm, $sa] = self::twelveHour($start);
        [$eh, $em, $ea] = self::twelveHour($end);
        $hideEnd = !$allDay && !$e->hasEndTime ? 1 : 0;

        $meta = [
            'mec_source'           => 'event-importer',
            self::META_EVENT       => $eventId,
            'eia_source'           => $e->sourceId,
            'eia_lang'             => $lang,
            'mec_dont_show_map'    => $e->lat !== null ? 0 : 1,
            'mec_allday'           => $allDay ? 1 : 0,
            'mec_hide_time'        => 0,
            'mec_hide_end_time'    => $hideEnd,
            'mec_comment'          => '',
            'mec_repeat'           => ['status' => 0, 'type' => '', 'interval' => null, 'end' => 'never', 'end_at_date' => null, 'end_at_occurrences' => null],
            'mec_repeat_end'       => 'never',
        ];
        if ($this->settings->get('publishing.link_source') && $e->url !== '') {
            $meta['mec_more_info']        = esc_url_raw($e->url);
            $meta['mec_more_info_title']  = (string) $this->settings->get('publishing.link_title', '');
            $meta['mec_more_info_target'] = '_blank';
        }

        return [
            'title'              => $title,
            'content'            => $content,
            'status'             => $status,
            'location_id'        => $locationId,
            'organizer_id'       => $organizerId,
            'date'               => [
                'start'         => ['date' => $start->format('Y-m-d'), 'hour' => $sh, 'minutes' => $sm, 'ampm' => $sa],
                'end'           => ['date' => $end->format('Y-m-d'), 'hour' => $eh, 'minutes' => $em, 'ampm' => $ea],
                'repeat'        => [],
                'allday'        => $allDay ? 1 : 0,
                'comment'       => '',
                'hide_time'     => 0,
                'hide_end_time' => $hideEnd,
            ],
            'start'              => $start->format('Y-m-d'),
            'start_time_hour'    => $sh,
            'start_time_minutes' => $sm,
            'start_time_ampm'    => $sa,
            'end'                => $end->format('Y-m-d'),
            'end_time_hour'      => $eh,
            'end_time_minutes'   => $em,
            'end_time_ampm'      => $ea,
            'allday'             => $allDay ? 1 : 0,
            'repeat_status'      => 0,
            'repeat_type'        => '',
            'interval'           => null,
            'finish'             => $end->format('Y-m-d'),
            'meta'               => $meta,
        ];
    }

    /** Finds or creates the mec_location term (no geocoding). */
    private function location(NormalizedEvent $e): int
    {
        $name    = $e->venue !== '' ? $e->venue : ($e->address !== '' ? $e->address : $e->city);
        $address = trim(implode(', ', array_unique(array_filter([$e->address, $e->city]))));
        if (trim($name) === '') {
            return self::NONE;
        }
        $name = mb_substr($name, 0, 190);

        $term = get_term_by('name', $name, 'mec_location');
        if ($term instanceof \WP_Term) {
            $id = (int) $term->term_id;
        } else {
            $created = wp_insert_term($name, 'mec_location');
            if (is_wp_error($created)) {
                $this->logger->warning('Location "{name}" not created: {message}', ['name' => $name, 'message' => $created->get_error_message()]);
                return self::NONE;
            }
            $id = (int) $created['term_id'];
            update_term_meta($id, 'address', $address);
            update_term_meta($id, 'url', '');
        }

        // Fill coordinates when we know them and the term has none.
        if ($e->lat !== null && $e->lon !== null && !(float) get_term_meta($id, 'latitude', true)) {
            update_term_meta($id, 'latitude', (string) $e->lat);
            update_term_meta($id, 'longitude', (string) $e->lon);
        }

        return $id;
    }

    private function organizer(NormalizedEvent $e): int
    {
        if (trim($e->organizer) === '') {
            return self::NONE;
        }
        $id = self::mec()->save_organizer(['name' => mb_substr(trim($e->organizer), 0, 190), 'email' => $e->organizerEmail]);

        return $id ? (int) $id : self::NONE;
    }

    private function author(): int
    {
        $id = (int) $this->settings->get('publishing.author_id');
        if ($id > 0 && get_userdata($id)) {
            return $id;
        }
        $admins = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID']);

        return (int) ($admins[0] ?? 0);
    }

    private function content(string $description): string
    {
        $paragraphs = array_filter(array_map('trim', preg_split('/\n\s*\n/', $description) ?: []));

        return implode("\n\n", array_map(static fn (string $p): string => '<p>' . esc_html($p) . '</p>', $paragraphs));
    }

    /** @return array{0: int, 1: string, 2: string} [hour 1-12, minutes "00"-"59", "AM"|"PM"] */
    private static function twelveHour(\DateTimeImmutable $time): array
    {
        return [(int) $time->format('g'), $time->format('i'), $time->format('A')];
    }

    private static function hash(string $title, string $content): string
    {
        return md5($title . "\n" . $content);
    }

    /** @return object MEC_main */
    private static function mec(): object
    {
        return \MEC::getInstance('app.libraries.main');
    }
}
