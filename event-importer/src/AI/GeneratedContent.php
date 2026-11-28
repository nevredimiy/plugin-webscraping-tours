<?php

declare(strict_types=1);

namespace EventImporter\AI;

/** AI-written texts per language, stored in eia_events.ai_data. */
final class GeneratedContent
{
    /**
     * @param array<string, array{title: string, excerpt: string, description: string}> $texts language => texts
     * @param list<string> $warnings
     */
    public function __construct(
        public readonly array $texts,
        public readonly string $model,
        public readonly string $contentHash,
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly array $warnings = [],
        public readonly string $generatedAt = '',
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'texts'         => $this->texts,
            'model'         => $this->model,
            'content_hash'  => $this->contentHash,
            'input_tokens'  => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'warnings'      => $this->warnings,
            'generated_at'  => $this->generatedAt,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): ?self
    {
        if (!is_array($data['texts'] ?? null) || $data['texts'] === []) {
            return null;
        }

        /** @var array<string, array{title: string, excerpt: string, description: string}> $texts */
        $texts = $data['texts'];

        return new self(
            $texts,
            (string) ($data['model'] ?? ''),
            (string) ($data['content_hash'] ?? ''),
            (int) ($data['input_tokens'] ?? 0),
            (int) ($data['output_tokens'] ?? 0),
            array_values(array_map('strval', (array) ($data['warnings'] ?? []))),
            (string) ($data['generated_at'] ?? ''),
        );
    }

    /** @param list<string> $languages */
    public function covers(array $languages): bool
    {
        return array_diff($languages, array_keys($this->texts)) === [];
    }
}
