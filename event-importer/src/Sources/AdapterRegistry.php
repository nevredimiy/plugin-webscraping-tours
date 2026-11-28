<?php

declare(strict_types=1);

namespace EventImporter\Sources;

use EventImporter\Http\HttpClient;
use EventImporter\Settings\Settings;
use EventImporter\Sources\Adapters\HtmlAdapter;
use EventImporter\Sources\Adapters\JsonApiAdapter;
use EventImporter\Sources\Adapters\MecFeedAdapter;
use InvalidArgumentException;

/**
 * type => adapter class. Extensible with the "eia_adapter_types" filter:
 *   add_filter('eia_adapter_types', fn ($types) => $types + ['my_site' => MySiteAdapter::class]);
 * Custom adapters must implement SourceAdapterInterface and accept (HttpClient, Settings) in the constructor.
 */
final class AdapterRegistry
{
    /** @var array<string, SourceAdapterInterface> */
    private array $instances = [];

    public function __construct(
        private readonly HttpClient $http,
        private readonly Settings $settings,
    ) {
    }

    /** @return array<string, class-string<SourceAdapterInterface>> */
    public function types(): array
    {
        $types = [
            MecFeedAdapter::type() => MecFeedAdapter::class,
            JsonApiAdapter::type() => JsonApiAdapter::class,
            HtmlAdapter::type()    => HtmlAdapter::class,
        ];

        /** @var array<string, class-string<SourceAdapterInterface>> $filtered */
        $filtered = apply_filters('eia_adapter_types', $types);

        return array_filter(
            $filtered,
            static fn ($class): bool => is_string($class) && is_subclass_of($class, SourceAdapterInterface::class)
        );
    }

    public function has(string $type): bool
    {
        return isset($this->types()[$type]);
    }

    public function get(string $type): SourceAdapterInterface
    {
        if (isset($this->instances[$type])) {
            return $this->instances[$type];
        }

        $class = $this->types()[$type] ?? null;
        if ($class === null) {
            throw new InvalidArgumentException(sprintf('Unknown adapter type "%s".', $type));
        }

        return $this->instances[$type] = new $class($this->http, $this->settings);
    }

    public function for(SourceConfig $source): SourceAdapterInterface
    {
        return $this->get($source->adapter);
    }
}
