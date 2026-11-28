<?php

declare(strict_types=1);

namespace EventImporter\Normalization;

use DateTimeImmutable;

/**
 * Event facts in a uniform shape: Europe/Madrid times, canonical city, mapped categories.
 * This is what deduplication, the AI prompt and MEC publishing work with.
 *
 * $end is inclusive; when $hasEndTime is false it is set to 23:59:59 of the last day.
 */
final class NormalizedEvent
{
    /**
     * @param list<string> $categories     Source category names.
     * @param list<int>    $mecCategoryIds Mapped MEC category term IDs.
     */
    public function __construct(
        public readonly string $sourceId,
        public readonly string $externalId,
        public readonly string $url,
        public readonly string $title,
        public readonly string $titleKey,
        public readonly string $description,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly bool $hasStartTime,
        public readonly bool $hasEndTime,
        public readonly bool $isRecurring,
        public readonly ?string $rrule,
        public readonly string $city,
        public readonly string $cityKey,
        public readonly string $venue,
        public readonly string $address,
        public readonly ?float $lat,
        public readonly ?float $lon,
        public readonly array $categories,
        public readonly array $mecCategoryIds,
        public readonly string $organizer,
        public readonly string $organizerEmail,
        public readonly string $language,
    ) {
    }

    /**
     * Inverse of toArray() (normalized_data column).
     *
     * @param array<string, mixed> $d
     */
    public static function fromArray(array $d): self
    {
        $tz = new \DateTimeZone((string) ($d['timezone'] ?? Normalizer::TIMEZONE));

        return new self(
            sourceId: (string) ($d['sourceId'] ?? ''),
            externalId: (string) ($d['externalId'] ?? ''),
            url: (string) ($d['url'] ?? ''),
            title: (string) ($d['title'] ?? ''),
            titleKey: (string) ($d['titleKey'] ?? ''),
            description: (string) ($d['description'] ?? ''),
            start: new DateTimeImmutable((string) ($d['start'] ?? 'now'), $tz),
            end: new DateTimeImmutable((string) ($d['end'] ?? $d['start'] ?? 'now'), $tz),
            hasStartTime: (bool) ($d['hasStartTime'] ?? false),
            hasEndTime: (bool) ($d['hasEndTime'] ?? false),
            isRecurring: (bool) ($d['isRecurring'] ?? false),
            rrule: isset($d['rrule']) ? (string) $d['rrule'] : null,
            city: (string) ($d['city'] ?? ''),
            cityKey: (string) ($d['cityKey'] ?? ''),
            venue: (string) ($d['venue'] ?? ''),
            address: (string) ($d['address'] ?? ''),
            lat: isset($d['lat']) ? (float) $d['lat'] : null,
            lon: isset($d['lon']) ? (float) $d['lon'] : null,
            categories: array_values(array_map('strval', (array) ($d['categories'] ?? []))),
            mecCategoryIds: array_values(array_map('intval', (array) ($d['mecCategoryIds'] ?? []))),
            organizer: (string) ($d['organizer'] ?? ''),
            organizerEmail: (string) ($d['organizerEmail'] ?? ''),
            language: (string) ($d['language'] ?? ''),
        );
    }

    public function isAllDay(): bool
    {
        return !$this->hasStartTime;
    }

    public function isMultiDay(): bool
    {
        return $this->start->format('Y-m-d') !== $this->end->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $vars          = get_object_vars($this);
        $vars['start'] = $this->start->format('Y-m-d H:i:s');
        $vars['end']   = $this->end->format('Y-m-d H:i:s');
        $vars['timezone'] = $this->start->getTimezone()->getName();

        return $vars;
    }

    /** Stable hash of the facts: changes here mean the published event must be updated. */
    public function contentHash(): string
    {
        $facts = $this->toArray();
        unset($facts['mecCategoryIds']);

        return sha1((string) wp_json_encode($facts));
    }
}
