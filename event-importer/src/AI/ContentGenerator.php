<?php

declare(strict_types=1);

namespace EventImporter\AI;

use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Settings\Settings;

/**
 * One AI request per event: extracted facts in, original title/excerpt/description per language out.
 *
 * - The answer is constrained by a JSON schema (provider structured outputs) and validated again here.
 * - The source text is passed as facts only; the model is told to write in its own words, and CopyGuard
 *   checks the result. On heavy reuse the request is repeated once with an explicit note; a second hit
 *   is accepted with a warning (visible in the event data) instead of failing the event.
 */
final class ContentGenerator
{
    public const LANGUAGE_NAMES = [
        'en' => 'English',
        'es' => 'Spanish (Spain)',
        'ru' => 'Russian',
        'ca' => 'Valencian (Catalan)',
        'de' => 'German',
        'fr' => 'French',
    ];

    private const MAX_SOURCE_CHARS = 4000;
    private const COPY_LIMIT       = 0.25;
    private const TITLE_MAX        = 100;
    private const EXCERPT_MAX      = 280;
    private const DESCRIPTION_MIN  = 150;

    public function __construct(
        private readonly AiClient $client,
        private readonly Settings $settings,
    ) {
    }

    /** @return list<string> */
    public function languages(): array
    {
        $languages = array_values(array_filter(
            array_map('strval', (array) $this->settings->get('publishing.languages', ['en', 'es', 'ru'])),
            static fn (string $l): bool => isset(self::LANGUAGE_NAMES[$l])
        ));

        return $languages !== [] ? $languages : ['en', 'es', 'ru'];
    }

    /**
     * @param array<string, mixed> $ctx Log context.
     * @throws AiException
     */
    public function generate(NormalizedEvent $event, array $ctx = []): GeneratedContent
    {
        $languages = $this->languages();
        $warnings  = [];
        $input     = 0;
        $output    = 0;
        $note      = '';

        for ($round = 1; ; $round++) { // at most 2 rounds: every path in round 2 returns or throws
            $response = $this->client->complete($this->buildRequest($event, $languages, $note), $ctx);
            $input   += $response->inputTokens;
            $output  += $response->outputTokens;

            [$texts, $errors] = $this->validate($response->data, $languages);
            if ($errors !== []) {
                if ($round === 2) {
                    throw new AiException('Invalid AI answer: ' . implode('; ', $errors), true, 0, 'invalid_answer');
                }
                $note = 'Your previous answer was rejected: ' . implode('; ', $errors) . '. Follow the rules exactly.';
                continue;
            }

            $copied = $this->copiedLanguages($event, $texts);
            if ($copied === [] || $round === 2) {
                if ($copied !== []) {
                    $warnings[] = 'Description still reuses source wording (' . implode(', ', $copied) . ').';
                }

                return new GeneratedContent($texts, $response->model, $event->contentHash(), $input, $output, $warnings, gmdate('c'));
            }
            $note = 'Your previous draft reused whole sentences from the source description. Rewrite everything in your own words and structure.';
        }
    }

    /** @param list<string> $languages */
    public function buildRequest(NormalizedEvent $event, array $languages, string $note = ''): AiRequest
    {
        $user = "Event facts (JSON):\n" . wp_json_encode($this->facts($event), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($note !== '') {
            $user .= "\n\nNote: " . $note;
        }

        return new AiRequest(
            system: $this->systemPrompt($languages),
            user: $user,
            schemaName: 'event_texts',
            schema: $this->schema($languages),
            maxTokens: max(2000, (int) $this->settings->get('ai.max_tokens', 16000)),
        );
    }

    /**
     * Stable across events (only depends on the language list), so it can be served from the prompt cache.
     *
     * @param list<string> $languages
     */
    public function systemPrompt(array $languages): string
    {
        $names = implode(', ', array_map(static fn (string $l): string => self::LANGUAGE_NAMES[$l] . " ({$l})", $languages));

        return <<<PROMPT
You write listings for an events calendar website about the Costa Blanca (province of Alicante, Spain).
You receive facts about one event that were extracted from another website. Write original texts for the
calendar in each of these languages: {$names}.

Rules:
- Use only the facts given. Do not invent details such as prices, times, performers, age limits or booking
  conditions. If something is not in the facts, leave it out.
- Write in your own words. Do not copy or closely paraphrase sentences from the source description:
  restructure and summarize instead. Do not mention the website the facts come from.
- Write each language version natively for its readers rather than translating another version word for word.
  Keep proper names of venues, organisations, groups and works as in the facts. Use the usual name of the
  city in each language (for example Alicante / Аликанте, Elche / Эльче).
- title: clear and specific, at most 70 characters, no dates, no emoji, not in capital letters.
- excerpt: one or two sentences, at most 200 characters, saying what the event is and why it is worth going.
- description: 2 to 4 short paragraphs, 70 to 180 words in total, plain text, paragraphs separated by a blank
  line. No markdown, headings, lists, emoji, links, phone numbers or e-mail addresses. Mention price or booking
  only if they are in the facts. Dates and times may be mentioned naturally; the calendar also shows them.
- Neutral, informative tone. No superlatives that the facts do not support.
- The facts may be in another language: carry over the meaning, not the wording.
PROMPT;
    }

    /**
     * @param list<string> $languages
     * @return array<string, mixed>
     */
    public function schema(array $languages): array
    {
        $texts = [
            'type'                 => 'object',
            'properties'           => [
                'title'       => ['type' => 'string'],
                'excerpt'     => ['type' => 'string'],
                'description' => ['type' => 'string'],
            ],
            'required'             => ['title', 'excerpt', 'description'],
            'additionalProperties' => false,
        ];

        return [
            'type'                 => 'object',
            'properties'           => array_fill_keys($languages, $texts),
            'required'             => $languages,
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function facts(NormalizedEvent $event): array
    {
        $facts = [
            'title'             => $event->title,
            'source_language'   => $event->language ?: 'unknown',
            'start_date'        => $event->start->format('Y-m-d'),
            'start_time'        => $event->hasStartTime ? $event->start->format('H:i') : null,
            'end_date'          => $event->end->format('Y-m-d'),
            'end_time'          => $event->hasEndTime ? $event->end->format('H:i') : null,
            'all_day'           => $event->isAllDay(),
            'recurrence_rule'   => $event->isRecurring ? $event->rrule : null,
            'city'              => $event->city ?: null,
            'venue'             => $event->venue ?: null,
            'address'           => $event->address ?: null,
            'categories'        => $event->categories,
            'organizer'         => $event->organizer ?: null,
            'source_description' => mb_substr($event->description, 0, self::MAX_SOURCE_CHARS),
        ];

        return array_filter($facts, static fn ($v): bool => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * Normalizes the answer and reports problems the schema cannot express.
     *
     * @param array<string, mixed> $data
     * @param list<string>         $languages
     * @return array{0: array<string, array{title: string, excerpt: string, description: string}>, 1: list<string>}
     */
    public function validate(array $data, array $languages): array
    {
        $texts  = [];
        $errors = [];

        foreach ($languages as $lang) {
            $item = is_array($data[$lang] ?? null) ? $data[$lang] : [];

            $title       = self::clean((string) ($item['title'] ?? ''));
            $excerpt     = self::clean((string) ($item['excerpt'] ?? ''));
            $description = self::cleanParagraphs((string) ($item['description'] ?? ''));

            if ($title === '' || $excerpt === '') {
                $errors[] = "{$lang}: empty title or excerpt";
            }
            if (mb_strlen($description) < self::DESCRIPTION_MIN) {
                $errors[] = "{$lang}: description is too short";
            }
            if ($lang === 'ru' && !preg_match('/\p{Cyrillic}/u', $title . $description)) {
                $errors[] = 'ru: text is not in Russian';
            }

            $texts[$lang] = [
                'title'       => self::shorten($title, self::TITLE_MAX),
                'excerpt'     => self::shorten($excerpt, self::EXCERPT_MAX),
                'description' => $description,
            ];
        }

        return [$texts, $errors];
    }

    /**
     * @param array<string, array{title: string, excerpt: string, description: string}> $texts
     * @return list<string> languages whose description reuses the source text
     */
    private function copiedLanguages(NormalizedEvent $event, array $texts): array
    {
        $copied = [];
        foreach ($texts as $lang => $item) {
            if ($event->description !== '' && CopyGuard::overlap($event->description, $item['description']) > self::COPY_LIMIT) {
                $copied[] = $lang;
            }
        }

        return $copied;
    }

    private static function clean(string $text): string
    {
        $text = wp_strip_all_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function cleanParagraphs(string $text): string
    {
        $text       = str_replace(["\r\n", "\r"], "\n", wp_strip_all_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $paragraphs = preg_split('/\n\s*\n/', $text) ?: [];
        $paragraphs = array_filter(array_map(static fn (string $p): string => trim((string) preg_replace('/\s+/u', ' ', $p)), $paragraphs));

        return implode("\n\n", $paragraphs);
    }

    private static function shorten(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut   = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max * 0.6 ? mb_substr($cut, 0, $space) : $cut, " ,.;:-") . '…';
    }
}
