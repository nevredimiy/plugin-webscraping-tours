<?php

declare(strict_types=1);

namespace EventImporter\AI;

/** One structured-output request: instructions, facts, and the JSON schema the answer must follow. */
final class AiRequest
{
    /** @param array<string, mixed> $schema JSON Schema of the answer (objects need additionalProperties: false). */
    public function __construct(
        public readonly string $system,
        public readonly string $user,
        public readonly string $schemaName,
        public readonly array $schema,
        public readonly int $maxTokens = 16000,
    ) {
    }
}
