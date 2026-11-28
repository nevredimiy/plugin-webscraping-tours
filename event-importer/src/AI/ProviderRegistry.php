<?php

declare(strict_types=1);

namespace EventImporter\AI;

use InvalidArgumentException;

/**
 * id => provider class; extensible with the "eia_ai_providers" filter (classes implementing AiProviderInterface,
 * constructed without arguments).
 */
final class ProviderRegistry
{
    /** @var array<string, AiProviderInterface> */
    private array $instances = [];

    /** @return array<string, class-string<AiProviderInterface>> */
    public function all(): array
    {
        $providers = [
            AnthropicProvider::id() => AnthropicProvider::class,
            OpenAiProvider::id()    => OpenAiProvider::class,
        ];

        /** @var array<string, class-string<AiProviderInterface>> $filtered */
        $filtered = apply_filters('eia_ai_providers', $providers);

        return array_filter($filtered, static fn ($class): bool => is_string($class) && is_subclass_of($class, AiProviderInterface::class));
    }

    public function get(string $id): AiProviderInterface
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }
        $class = $this->all()[$id] ?? null;
        if ($class === null) {
            throw new InvalidArgumentException(sprintf('Unknown AI provider "%s".', $id));
        }

        return $this->instances[$id] = new $class();
    }
}
