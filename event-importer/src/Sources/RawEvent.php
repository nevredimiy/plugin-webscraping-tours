<?php

declare(strict_types=1);

namespace EventImporter\Sources;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Facts extracted from a source, before normalization.
 *
 * Dates carry their own timezone (as given by the source); the Normalizer converts them.
 * $end is inclusive. For recurring events $start/$end describe the first occurrence and $rrule the rule.
 */
final class RawEvent
{
    /**
     * @param list<string>         $categories Source category names.
     * @param list<string>         $exdates    Excluded occurrence dates, Y-m-d.
     * @param array<string, mixed> $extra      Adapter-specific leftovers (kept for debugging).
     */
    public function __construct(
        public readonly string $externalId,
        public readonly string $url,
        public readonly string $title,
        public readonly string $description = '',
        public readonly ?DateTimeImmutable $start = null,
        public readonly ?DateTimeImmutable $end = null,
        public readonly bool $hasStartTime = true,
        public readonly bool $hasEndTime = true,
        public readonly ?string $rrule = null,
        public readonly array $exdates = [],
        public readonly string $venue = '',
        public readonly string $address = '',
        public readonly string $city = '',
        public readonly ?float $lat = null,
        public readonly ?float $lon = null,
        public readonly array $categories = [],
        public readonly string $organizer = '',
        public readonly string $organizerEmail = '',
        public readonly string $imageUrl = '',
        public readonly string $language = '',
        public readonly array $extra = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $vars = get_object_vars($this);
        foreach (['start', 'end'] as $key) {
            $vars[$key] = $vars[$key] instanceof DateTimeImmutable ? $vars[$key]->format(DateTimeInterface::ATOM) : null;
        }

        return $vars;
    }
}
