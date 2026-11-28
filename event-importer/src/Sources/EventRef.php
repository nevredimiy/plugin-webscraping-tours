<?php

declare(strict_types=1);

namespace EventImporter\Sources;

/**
 * One item of a source list: enough to identify the event, detect changes and fetch details later.
 */
final class EventRef
{
    /**
     * @param string               $version Changes when the source item changes (modified date or content hash).
     * @param array<string, mixed> $payload Whatever the list returned; passed back to fetchEvent().
     */
    public function __construct(
        public readonly string $externalId,
        public readonly string $url,
        public readonly string $version,
        public readonly array $payload = [],
    ) {
    }

    /** @return array{external_id: string, url: string, version: string, payload: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'external_id' => $this->externalId,
            'url'         => $this->url,
            'version'     => $this->version,
            'payload'     => $this->payload,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['external_id'] ?? ''),
            (string) ($data['url'] ?? ''),
            (string) ($data['version'] ?? ''),
            is_array($data['payload'] ?? null) ? $data['payload'] : [],
        );
    }
}
