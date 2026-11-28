<?php

declare(strict_types=1);

namespace EventImporter\Sources\Support;

use DOMXPath;

/** Finds schema.org Event objects in <script type="application/ld+json"> blocks. */
final class JsonLd
{
    /** @return array<string, mixed>|null The first object whose @type is (or contains) "Event". */
    public static function findEvent(DOMXPath $xpath): ?array
    {
        $scripts = $xpath->query('//script[@type="application/ld+json"]');
        if ($scripts === false) {
            return null;
        }

        foreach ($scripts as $script) {
            // Some sites put raw newlines inside strings, which is invalid JSON.
            $json = preg_replace('/[\x00-\x1F]+/', ' ', (string) $script->textContent) ?? '';
            $data = json_decode($json, true);
            if (!is_array($data)) {
                continue;
            }
            $found = self::search($data);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $node
     * @return array<string, mixed>|null
     */
    private static function search(array $node): ?array
    {
        $type = $node['@type'] ?? null;
        $types = is_array($type) ? $type : [$type];
        foreach ($types as $t) {
            if (is_string($t) && str_ends_with($t, 'Event')) {
                /** @var array<string, mixed> $node */
                return $node;
            }
        }

        foreach (['@graph', 'mainEntity', 'itemListElement'] as $key) {
            if (isset($node[$key]) && is_array($node[$key])) {
                $found = self::search($node[$key]);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        if (array_is_list($node)) {
            foreach ($node as $item) {
                if (is_array($item)) {
                    $found = self::search($item);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }
}
