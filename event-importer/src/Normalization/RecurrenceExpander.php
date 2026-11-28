<?php

declare(strict_types=1);

namespace EventImporter\Normalization;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Finds the nearest occurrence of an RFC 5545 RRULE that has not ended yet.
 *
 * Supported: FREQ=DAILY|WEEKLY|MONTHLY|YEARLY, INTERVAL, COUNT, UNTIL, BYDAY (with ordinals for
 * MONTHLY/YEARLY, e.g. 1SA, -1SU), BYMONTHDAY, BYMONTH, EXDATE (by date). That covers what MEC exports.
 * Anything else throws InvalidArgumentException, and the event is rejected as "unsupported recurrence".
 */
final class RecurrenceExpander
{
    private const MAX_DAYS = 4000;
    private const WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];
    private const SUPPORTED = ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY', 'BYMONTHDAY', 'BYMONTH', 'WKST'];

    /**
     * @param DateTimeImmutable $start   First occurrence start (in the event timezone).
     * @param DateTimeImmutable $end     First occurrence end (inclusive).
     * @param list<string>      $exdates Excluded dates, Y-m-d.
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null First occurrence with end >= $from.
     */
    public function nextOccurrence(DateTimeImmutable $start, DateTimeImmutable $end, string $rrule, array $exdates, DateTimeImmutable $from): ?array
    {
        $rule     = $this->parse($rrule, $start->getTimezone());
        $duration = $start->diff($end);
        $startDay = $start->setTime(0, 0);
        $from     = $from->setTimezone($start->getTimezone());

        // Without COUNT, occurrences can be checked arithmetically from any day: skip the past.
        $day = $startDay;
        if ($rule['count'] === null) {
            $skipTo = $from->sub($duration)->modify('-1 day')->setTime(0, 0);
            if ($skipTo > $day) {
                $day = $skipTo;
            }
        }

        $n = 0;
        for ($i = 0; $i < self::MAX_DAYS; $i++, $day = $day->modify('+1 day')) {
            $occStart = $this->atStartTime($day, $start);
            if ($rule['until'] !== null && $occStart > $rule['until']) {
                return null;
            }
            if (!$this->matches($day, $startDay, $rule)) {
                continue;
            }
            $n++;
            if ($rule['count'] !== null && $n > $rule['count']) {
                return null;
            }
            if (in_array($day->format('Y-m-d'), $exdates, true)) {
                continue;
            }

            $occEnd = $occStart->add($duration);
            if ($occEnd >= $from) {
                return [$occStart, $occEnd];
            }
        }

        return null;
    }

    /**
     * "Dense" bounded rules (every day, or 5+ days a week, with UNTIL or a daily COUNT) describe one continuous
     * event (festival, exhibition) better than a single moving occurrence. Returns [first start, last end].
     *
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}|null
     */
    public function denseRange(DateTimeImmutable $start, DateTimeImmutable $end, string $rrule): ?array
    {
        $rule = $this->parse($rrule, $start->getTimezone());
        if ($rule['interval'] !== 1 || $rule['bymonth'] !== [] || $rule['bymonthday'] !== []) {
            return null;
        }

        $days  = $rule['byday'] === [] ? 7 : count(array_unique(array_column($rule['byday'], 1)));
        $dense = ($rule['freq'] === 'DAILY' && $days === 7) || ($rule['freq'] === 'WEEKLY' && $days >= 5);
        if (!$dense) {
            return null;
        }

        $duration = $start->diff($end);
        if ($rule['until'] !== null) {
            $lastStart = $this->atStartTime($rule['until'], $start);
            if ($lastStart > $rule['until']) {
                $lastStart = $lastStart->modify('-1 day');
            }
        } elseif ($rule['count'] !== null && $rule['freq'] === 'DAILY') {
            $lastStart = $start->modify('+' . ($rule['count'] - 1) . ' days');
        } else {
            return null; // open-ended
        }

        return $lastStart < $start ? null : [$start, $lastStart->add($duration)];
    }

    private function atStartTime(DateTimeImmutable $day, DateTimeImmutable $start): DateTimeImmutable
    {
        return $day->setTime((int) $start->format('H'), (int) $start->format('i'), (int) $start->format('s'));
    }

    /**
     * @return array{freq: string, interval: int, count: int|null, until: DateTimeImmutable|null,
     *               byday: list<array{0: int, 1: int}>, bymonthday: list<int>, bymonth: list<int>}
     */
    private function parse(string $rrule, DateTimeZone $tz): array
    {
        $parts = [];
        foreach (explode(';', strtoupper(trim(preg_replace('/^RRULE:/i', '', $rrule) ?? $rrule))) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($key === '') {
                continue;
            }
            if (!in_array($key, self::SUPPORTED, true)) {
                throw new InvalidArgumentException("RRULE part {$key} is not supported");
            }
            $parts[$key] = $value;
        }

        $freq = $parts['FREQ'] ?? '';
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            throw new InvalidArgumentException("RRULE FREQ={$freq} is not supported");
        }

        $until = null;
        if (!empty($parts['UNTIL'])) {
            $value = $parts['UNTIL'];
            if (str_ends_with($value, 'Z')) {
                $until = DateTimeImmutable::createFromFormat('Ymd\THis\Z', $value, new DateTimeZone('UTC'));
            } elseif (strlen($value) === 8) {
                $until = DateTimeImmutable::createFromFormat('!Ymd', $value, $tz);
                $until = $until ? $until->setTime(23, 59, 59) : false;
            } else {
                $until = DateTimeImmutable::createFromFormat('Ymd\THis', $value, $tz);
            }
            if (!$until) {
                throw new InvalidArgumentException("RRULE UNTIL={$value} is invalid");
            }
            // Inclusive bound on occurrence starts (RFC 5545). MEC writes the last day's local midnight in UTC
            // (20261207T230000Z = Dec 8 00:00 Madrid), so an all-day series starting at 00:00 includes Dec 8:
            // verified against the Festitíteres programme (shows on Dec 1-8).
            $until = $until->setTimezone($tz);
        }

        $byday = [];
        foreach (array_filter(explode(',', $parts['BYDAY'] ?? '')) as $token) {
            if (!preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', $token, $m)) {
                throw new InvalidArgumentException("RRULE BYDAY={$token} is invalid");
            }
            $byday[] = [(int) $m[1], self::WEEKDAYS[$m[2]]];
        }

        return [
            'freq'       => $freq,
            'interval'   => max(1, (int) ($parts['INTERVAL'] ?? 1)),
            'count'      => isset($parts['COUNT']) ? max(1, (int) $parts['COUNT']) : null,
            'until'      => $until,
            'byday'      => $byday,
            'bymonthday' => self::intList($parts['BYMONTHDAY'] ?? ''),
            'bymonth'    => self::intList($parts['BYMONTH'] ?? ''),
        ];
    }

    /** @return list<int> */
    private static function intList(string $csv): array
    {
        $out = [];
        foreach (explode(',', $csv) as $value) {
            if (trim($value) !== '') {
                $out[] = (int) $value;
            }
        }

        return $out;
    }

    /**
     * @param array{freq: string, interval: int, count: int|null, until: DateTimeImmutable|null,
     *              byday: list<array{0: int, 1: int}>, bymonthday: list<int>, bymonth: list<int>} $rule
     */
    private function matches(DateTimeImmutable $day, DateTimeImmutable $startDay, array $rule): bool
    {
        if ($day < $startDay) {
            return false;
        }

        $weekday = (int) $day->format('N');
        $month   = (int) $day->format('n');
        $dom     = (int) $day->format('j');

        if ($rule['bymonth'] !== [] && !in_array($month, $rule['bymonth'], true)) {
            return false;
        }

        switch ($rule['freq']) {
            case 'DAILY':
                $days = (int) $startDay->diff($day)->days;
                return $days % $rule['interval'] === 0 && $this->weekdayAllowed($weekday, $rule['byday']);

            case 'WEEKLY':
                $weekStart = $startDay->modify('monday this week');
                $weeks     = intdiv((int) $weekStart->diff($day)->days, 7);
                $allowed   = $rule['byday'] !== [] ? $rule['byday'] : [[0, (int) $startDay->format('N')]];
                return $weeks % $rule['interval'] === 0 && $this->weekdayAllowed($weekday, $allowed);

            case 'MONTHLY':
                $months = ((int) $day->format('Y') * 12 + $month) - ((int) $startDay->format('Y') * 12 + (int) $startDay->format('n'));
                return $months % $rule['interval'] === 0 && $this->dayOfMonthMatches($day, $startDay, $rule);

            case 'YEARLY':
                $years = (int) $day->format('Y') - (int) $startDay->format('Y');
                if ($years % $rule['interval'] !== 0) {
                    return false;
                }
                if ($rule['bymonth'] === [] && $month !== (int) $startDay->format('n')) {
                    return false;
                }
                return $this->dayOfMonthMatches($day, $startDay, $rule);
        }

        return false;
    }

    /** @param list<array{0: int, 1: int}> $byday */
    private function weekdayAllowed(int $weekday, array $byday): bool
    {
        if ($byday === []) {
            return true;
        }
        foreach ($byday as [, $wd]) {
            if ($wd === $weekday) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{freq: string, interval: int, count: int|null, until: DateTimeImmutable|null,
     *              byday: list<array{0: int, 1: int}>, bymonthday: list<int>, bymonth: list<int>} $rule
     */
    private function dayOfMonthMatches(DateTimeImmutable $day, DateTimeImmutable $startDay, array $rule): bool
    {
        $dom         = (int) $day->format('j');
        $daysInMonth = (int) $day->format('t');

        if ($rule['bymonthday'] !== []) {
            foreach ($rule['bymonthday'] as $md) {
                if ($md === $dom || ($md < 0 && $daysInMonth + $md + 1 === $dom)) {
                    return true;
                }
            }
            return false;
        }

        if ($rule['byday'] !== []) {
            $weekday = (int) $day->format('N');
            foreach ($rule['byday'] as [$ordinal, $wd]) {
                if ($wd !== $weekday) {
                    continue;
                }
                if ($ordinal === 0
                    || ($ordinal > 0 && (int) ceil($dom / 7) === $ordinal)
                    || ($ordinal < 0 && (int) ceil(($daysInMonth - $dom + 1) / 7) === -$ordinal)) {
                    return true;
                }
            }
            return false;
        }

        return $dom === (int) $startDay->format('j');
    }
}
