<?php

declare(strict_types=1);

namespace EventImporter\Sources;

use EventImporter\Http\HttpException;

/**
 * Contract for a source type. Implementations normally extend Adapters\AbstractAdapter.
 *
 * Param field shape (rendered by the Sources admin tab):
 *   ['key' => string, 'label' => string, 'type' => 'text'|'url'|'number'|'select'|'checkbox'|'textarea'|'json',
 *    'default' => mixed, 'help' => string, 'options' => array<string, string> (select only)]
 *
 * @phpstan-type ParamField array{key: string, label: string, type: string, default?: mixed, help?: string, options?: array<string, string>}
 */
interface SourceAdapterInterface
{
    /** Registry key stored in SourceConfig::$adapter. */
    public static function type(): string;

    public static function label(): string;

    /** @return list<ParamField> */
    public static function paramsSchema(): array;

    /**
     * Lists events currently offered by the source (cheap: ideally one request per page).
     *
     * @return list<EventRef>
     * @throws HttpException
     */
    public function fetchList(SourceConfig $source): array;

    /**
     * Returns full facts for one list item (may do one more request, or just map the payload).
     *
     * @throws HttpException
     */
    public function fetchEvent(SourceConfig $source, EventRef $ref): RawEvent;
}
