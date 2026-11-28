<?php

declare(strict_types=1);

namespace EventImporter\Sources\Support;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Minimal RFC 5545 reader: enough for MEC single-event exports (VEVENT properties with params).
 *
 * @phpstan-type Prop array{value: string, params: array<string, string>}
 */
final class ICalParser
{
    /**
     * @return list<array<string, list<Prop>>> VEVENT components: property name => list of values
     */
    public static function events(string $ics): array
    {
        // Unfold continuation lines (CRLF + space/tab).
        $ics   = preg_replace("/\r?\n[ \t]/", '', $ics) ?? $ics;
        $lines = preg_split("/\r?\n/", $ics) ?: [];

        $events  = [];
        $current = null;
        $depth   = 0; // nested components inside VEVENT (VALARM) are skipped

        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            if (strcasecmp($line, 'BEGIN:VEVENT') === 0) {
                $current = [];
                $depth   = 0;
                continue;
            }
            if ($current === null) {
                continue;
            }
            if (strcasecmp($line, 'END:VEVENT') === 0) {
                $events[] = $current;
                $current  = null;
                continue;
            }
            if (stripos($line, 'BEGIN:') === 0) {
                $depth++;
                continue;
            }
            if (stripos($line, 'END:') === 0) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($depth > 0) {
                continue;
            }

            $prop = self::parseLine($line);
            if ($prop !== null) {
                $current[$prop[0]][] = ['value' => $prop[1], 'params' => $prop[2]];
            }
        }

        return $events;
    }

    /**
     * @param array<string, list<Prop>> $event
     */
    public static function text(array $event, string $name): string
    {
        return isset($event[$name][0]) ? self::unescape($event[$name][0]['value']) : '';
    }

    /**
     * @param array<string, list<Prop>> $event
     * @return Prop|null
     */
    public static function prop(array $event, string $name): ?array
    {
        return $event[$name][0] ?? null;
    }

    /**
     * Parses DTSTART/DTEND/EXDATE-like values.
     *
     * @param Prop|null $prop
     * @return array{0: DateTimeImmutable|null, 1: bool} [date, isDateOnly]
     */
    public static function dateTime(?array $prop, DateTimeZone $floatingTz): array
    {
        if ($prop === null) {
            return [null, false];
        }
        $value = trim(explode(',', $prop['value'])[0]);

        try {
            if (($prop['params']['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $value)) {
                $date = DateTimeImmutable::createFromFormat('!Ymd', $value, $floatingTz);
                return [$date ?: null, true];
            }

            $tz = $floatingTz;
            if (str_ends_with($value, 'Z')) {
                $tz    = new DateTimeZone('UTC');
                $value = substr($value, 0, -1);
            } elseif (!empty($prop['params']['TZID'])) {
                $tz = new DateTimeZone(trim($prop['params']['TZID'], '"'));
            }
            $date = DateTimeImmutable::createFromFormat('Ymd\THis', $value, $tz);

            return [$date ?: null, false];
        } catch (Exception) {
            return [null, false];
        }
    }

    public static function unescape(string $value): string
    {
        return strtr($value, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\\\' => '\\']);
    }

    /** @return array{0: string, 1: string, 2: array<string, string>}|null */
    private static function parseLine(string $line): ?array
    {
        // Find the first ":" that is not inside a quoted param value.
        $inQuotes = false;
        $colon    = null;
        $length   = strlen($line);
        for ($i = 0; $i < $length; $i++) {
            if ($line[$i] === '"') {
                $inQuotes = !$inQuotes;
            } elseif ($line[$i] === ':' && !$inQuotes) {
                $colon = $i;
                break;
            }
        }
        if ($colon === null) {
            return null;
        }

        $head   = substr($line, 0, $colon);
        $value  = substr($line, $colon + 1);
        $parts  = str_getcsv($head, ';', '"', '');
        $name   = strtoupper((string) array_shift($parts));
        $params = [];
        foreach ($parts as $part) {
            $kv = explode('=', (string) $part, 2);
            if (count($kv) === 2) {
                $params[strtoupper($kv[0])] = trim($kv[1], '"');
            }
        }

        return [$name, $value, $params];
    }
}
