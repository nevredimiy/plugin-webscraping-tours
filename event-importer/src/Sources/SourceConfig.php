<?php

declare(strict_types=1);

namespace EventImporter\Sources;

/**
 * Configuration of one source as edited in the admin.
 * "adapter" is a key of the adapter registry (mec_feed, json_api, html, ...).
 */
final class SourceConfig
{
    /**
     * @param array<string, mixed> $params Adapter-specific parameters (selectors, field map, etc.).
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $adapter,
        public readonly string $url,
        public readonly bool $enabled = true,
        public readonly int $intervalMinutes = 360,
        public readonly array $params = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: sanitize_key((string) ($data['id'] ?? '')),
            name: (string) ($data['name'] ?? ''),
            adapter: sanitize_key((string) ($data['adapter'] ?? '')),
            url: (string) ($data['url'] ?? ''),
            enabled: (bool) ($data['enabled'] ?? false),
            intervalMinutes: max(15, (int) ($data['interval_minutes'] ?? 360)),
            params: is_array($data['params'] ?? null) ? $data['params'] : [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'               => $this->id,
            'name'             => $this->name,
            'adapter'          => $this->adapter,
            'url'              => $this->url,
            'enabled'          => $this->enabled,
            'interval_minutes' => $this->intervalMinutes,
            'params'           => $this->params,
        ];
    }
}
