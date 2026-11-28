<?php
/**
 * Lightweight checks for parsing/normalization logic (no PHPUnit to keep dependencies small).
 * Run: bin/wp eval-file wp-content/plugins/event-importer/tests/run.php
 * Not shipped in release builds.
 */

use EventImporter\Normalization\CityDirectory;
use EventImporter\Normalization\Normalizer;
use EventImporter\Normalization\RecurrenceExpander;
use EventImporter\Settings\Settings;
use EventImporter\Sources\RawEvent;
use EventImporter\Sources\SourceConfig;
use EventImporter\Sources\Support\DateText;
use EventImporter\Sources\Support\Dom;
use EventImporter\Sources\Support\ICalParser;
use EventImporter\Sources\Support\JsonLd;
use EventImporter\Sources\Support\JsonPath;

if (!defined('ABSPATH')) {
    exit(1);
}

$failures = 0;
$passed   = 0;
$check    = static function (string $name, mixed $actual, mixed $expected) use (&$failures, &$passed): void {
    if ($actual === $expected) {
        $passed++;
        return;
    }
    $failures++;
    WP_CLI::warning(sprintf("%s\n    expected: %s\n    actual:   %s", $name, var_export($expected, true), var_export($actual, true)));
};

$tz  = new DateTimeZone('Europe/Madrid');
$dt  = static fn (string $s): DateTimeImmutable => new DateTimeImmutable($s, $tz);
$fmt = static fn (?array $r): ?string => $r ? $r[0]->format('Y-m-d H:i') . ' → ' . $r[1]->format('Y-m-d H:i') : null;
$rec = new RecurrenceExpander();

// ---------------------------------------------------------------- RRULE: next occurrence
$check('weekly SA, same day before start',
    $fmt($rec->nextOccurrence($dt('2026-08-10 19:00'), $dt('2026-08-10 19:00'), 'FREQ=WEEKLY;BYDAY=SA', [], $dt('2026-11-28 10:00'))),
    '2026-11-28 19:00 → 2026-11-28 19:00');
$check('weekly SA, after today\'s occurrence',
    $fmt($rec->nextOccurrence($dt('2026-08-10 19:00'), $dt('2026-08-10 19:00'), 'FREQ=WEEKLY;BYDAY=SA', [], $dt('2026-11-28 20:00'))),
    '2026-12-05 19:00 → 2026-12-05 19:00');
$check('weekly with EXDATE',
    $fmt($rec->nextOccurrence($dt('2026-08-10 19:00'), $dt('2026-08-10 19:00'), 'FREQ=WEEKLY;BYDAY=SA', ['2026-11-28'], $dt('2026-11-28 10:00'))),
    '2026-12-05 19:00 → 2026-12-05 19:00');
$check('every 2 weeks keeps phase',
    $fmt($rec->nextOccurrence($dt('2026-11-07 10:00'), $dt('2026-11-07 12:00'), 'FREQ=WEEKLY;INTERVAL=2', [], $dt('2026-11-15 00:00'))),
    '2026-11-21 10:00 → 2026-11-21 12:00');
$check('monthly first Saturday',
    $fmt($rec->nextOccurrence($dt('2026-01-03 11:00'), $dt('2026-01-03 13:00'), 'FREQ=MONTHLY;BYDAY=1SA', [], $dt('2026-11-28 00:00'))),
    '2026-12-05 11:00 → 2026-12-05 13:00');
$check('monthly last Sunday',
    $fmt($rec->nextOccurrence($dt('2026-01-25 11:00'), $dt('2026-01-25 13:00'), 'FREQ=MONTHLY;BYDAY=-1SU', [], $dt('2026-11-28 00:00'))),
    '2026-11-29 11:00 → 2026-11-29 13:00');
$check('monthly by month day',
    $fmt($rec->nextOccurrence($dt('2026-01-15 18:00'), $dt('2026-01-15 20:00'), 'FREQ=MONTHLY;BYMONTHDAY=15', [], $dt('2026-11-28 00:00'))),
    '2026-12-15 18:00 → 2026-12-15 20:00');
$check('COUNT exhausted',
    $fmt($rec->nextOccurrence($dt('2026-11-01 10:00'), $dt('2026-11-01 11:00'), 'FREQ=DAILY;COUNT=3', [], $dt('2026-11-28 00:00'))),
    null);
$check('UNTIL (UTC end of local day) is inclusive of the last local day only',
    $fmt($rec->nextOccurrence($dt('2026-12-01 10:00'), $dt('2026-12-01 12:00'), 'FREQ=WEEKLY;BYDAY=TU', [], $dt('2026-12-07 13:00'))),
    '2026-12-08 10:00 → 2026-12-08 12:00');
$check('UNTIL stops before next occurrence',
    $fmt($rec->nextOccurrence($dt('2026-12-01 10:00'), $dt('2026-12-01 12:00'), 'FREQ=DAILY;UNTIL=20261207T230000Z', [], $dt('2026-12-08 09:00'))),
    null);

$threw = false;
try {
    $rec->nextOccurrence($dt('2026-12-01 10:00'), $dt('2026-12-01 12:00'), 'FREQ=HOURLY', [], $dt('2026-12-01'));
} catch (InvalidArgumentException) {
    $threw = true;
}
$check('unsupported FREQ throws', $threw, true);

// ---------------------------------------------------------------- RRULE: dense ranges
$check('daily festival, MEC all-day UNTIL (last day local midnight) is inclusive',
    $fmt($rec->denseRange($dt('2026-12-01 00:00'), $dt('2026-12-01 23:59:59'), 'FREQ=DAILY;UNTIL=20261207T230000Z')),
    '2026-12-01 00:00 → 2026-12-08 23:59');
$check('Tue-Sun exhibition -> range',
    $fmt($rec->denseRange($dt('2026-11-24 10:00'), $dt('2026-11-24 19:00'), 'FREQ=WEEKLY;UNTIL=20270109T230000Z;BYDAY=TU,WE,TH,FR,SA,SU')),
    '2026-11-24 10:00 → 2027-01-09 19:00');
$check('weekly Saturday is not dense', $rec->denseRange($dt('2026-11-28 19:00'), $dt('2026-11-28 20:00'), 'FREQ=WEEKLY;BYDAY=SA'), null);
$check('open-ended daily is not collapsed', $rec->denseRange($dt('2026-11-28 19:00'), $dt('2026-11-28 20:00'), 'FREQ=DAILY'), null);

// ---------------------------------------------------------------- cities
$cities = new CityDirectory();
$check('postal code wins over street name', $cities->findIn('Avenida de Jijona, 5, 03012 Alacant'), 'Alicante');
$check('province suffix ignored', $cities->findIn('Calle Mayor 3, Ibi, Alicante'), 'Ibi');
$check('valencian alias', $cities->findIn("Plaça de l'Ajuntament, 03581 l'Alfàs del Pi"), 'Alfaz del Pi');
$check('longest name at same position', $cities->findIn('Centro Social, San Vicente del Raspeig'), 'San Vicente del Raspeig');
$check('no city', $cities->findIn('Museo Arqueológico'), null);
$check('canonical slash form', $cities->canonical('Alicante/Alacant'), 'Alicante');
$check('canonical article in parentheses', $cities->canonical('Pinoso/Pinós (El)'), 'Pinoso');
$check('canonical La ...', $cities->canonical('Vall de Gallinera (La)'), 'La Vall de Gallinera');
$check('unknown city kept', $cities->canonical('Madrid'), 'Madrid');

// ---------------------------------------------------------------- normalizer
$settings   = new Settings();
$normalizer = new Normalizer($settings, $cities, $rec);
$source     = SourceConfig::fromArray(['id' => 't', 'name' => 'T', 'adapter' => 'json_api', 'url' => 'https://x', 'enabled' => true, 'params' => ['default_city' => 'Alicante']]);
$utc        = new DateTimeZone('UTC');
$now        = $dt('2026-11-28 12:00');

$r = $normalizer->normalize(new RawEvent('1', '', 'Party', '', new DateTimeImmutable('2026-11-13T23:00:00Z'), new DateTimeImmutable('2026-12-08T23:00:00Z'), true, true, city: 'Torrevieja'), $source, $now);
$check('UTC midnight -> local all-day range', $r->event ? [$r->event->start->format('Y-m-d H:i'), $r->event->end->format('Y-m-d H:i:s'), $r->event->isAllDay()] : null,
    ['2026-11-14 00:00', '2026-12-08 23:59:59', true]);
$check('…and accepted', $r->rejectCode, null);

$r = $normalizer->normalize(new RawEvent('2', '', 'Talk', '', $dt('2026-12-03 09:30'), $dt('2026-12-03 11:15'), address: 'Calle Zeus, 03016 Alacant'), $source, $now);
$check('timed event kept', $r->event ? [$r->event->start->format('Y-m-d H:i'), $r->event->end->format('H:i'), $r->event->city] : null, ['2026-12-03 09:30', '11:15', 'Alicante']);

$r = $normalizer->normalize(new RawEvent('3', '', 'Garden', '', $dt('2026-02-05 10:00'), $dt('2026-12-31 21:00')), $source, $now);
$check('too long rejected', $r->rejectCode, 'too_long');

$r = $normalizer->normalize(new RawEvent('4', '', 'Old', '', $dt('2026-10-01 10:00'), $dt('2026-10-01 12:00')), $source, $now);
$check('past rejected', $r->rejectCode, 'past');

$r = $normalizer->normalize(new RawEvent('5', '', 'Far', '', $dt('2027-06-01 10:00'), $dt('2027-06-01 12:00')), $source, $now);
$check('beyond horizon rejected but dates kept', [$r->rejectCode, $r->event?->start->format('Y-m-d')], ['beyond_horizon', '2027-06-01']);

$r = $normalizer->normalize(new RawEvent('6', '', 'Tour', '', $dt('2026-08-10 19:00'), $dt('2026-08-10 19:00'), true, false, 'FREQ=WEEKLY;BYDAY=SA'), $source, $now);
$check('recurring -> nearest occurrence, no end time', $r->event ? [$r->event->start->format('Y-m-d H:i'), $r->event->end->format('H:i:s'), $r->event->isRecurring] : null,
    ['2026-11-28 19:00', '23:59:59', true]);

$r = $normalizer->normalize(new RawEvent('7', '', 'Festival', '', $dt('2026-12-01 00:00'), $dt('2026-12-02 00:00'), true, true, 'FREQ=DAILY;UNTIL=20261207T230000Z'), $source, $now);
$check('MEC all-day daily festival -> one 8-day event (Dec 1-8, as in its programme)', $r->event ? [$r->event->start->format('Y-m-d'), $r->event->end->format('Y-m-d'), $r->event->isAllDay(), $r->event->isRecurring] : null,
    ['2026-12-01', '2026-12-08', true, false]);

$r = $normalizer->normalize(new RawEvent('8', '', '  ', '', $dt('2026-12-01 10:00')), $source, $now);
$check('empty title rejected', $r->rejectCode, 'no_title');

$r = $normalizer->normalize(new RawEvent('9', '', 'No city', '', $dt('2026-12-01 10:00')), $source, $now);
$check('default city used', $r->event?->city, 'Alicante');

// ---------------------------------------------------------------- iCal (saved MEC sample)
// Shape of a MEC single-event export (see research/alicante/ical-event-296353.ics), incl. a folded line.
$ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;TZID=Europe/Madrid:20261006T000000\r\nDTEND;TZID=Europe/Madrid:20261007T000000\r\n"
    . "RRULE:FREQ=WEEKLY;BYDAY=TU,WE,TH,FR,SA,SU\r\nSUMMARY:Visita guiada\\, Lucentum\r\nORGANIZER;CN=Museo MARQ:MAILTO:info@marqalicante.com\r\n"
    . "LOCATION:Calle Zeus, 03016 Alacant\r\nCATEGORIES:Ocio,Visitas\r\nDESCRIPTION:Line one\\nline\r\n  two\r\n"
    . "BEGIN:VALARM\r\nDESCRIPTION:ignored\r\nEND:VALARM\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$events = ICalParser::events($ics);
$check('ical: one VEVENT', count($events), 1);
[$icalStart, $isDate] = ICalParser::dateTime(ICalParser::prop($events[0], 'DTSTART'), $tz);
$check('ical: DTSTART with TZID', [$icalStart?->format('Y-m-d H:i e'), $isDate], ['2026-10-06 00:00 Europe/Madrid', false]);
$check('ical: RRULE', ICalParser::text($events[0], 'RRULE'), 'FREQ=WEEKLY;BYDAY=TU,WE,TH,FR,SA,SU');
$check('ical: LOCATION', ICalParser::text($events[0], 'LOCATION'), 'Calle Zeus, 03016 Alacant');
$check('ical: ORGANIZER CN + value', [ICalParser::prop($events[0], 'ORGANIZER')['params']['CN'] ?? null, ICalParser::prop($events[0], 'ORGANIZER')['value'] ?? null], ['Museo MARQ', 'MAILTO:info@marqalicante.com']);
$check('ical: escaped comma', ICalParser::text($events[0], 'SUMMARY'), 'Visita guiada, Lucentum');
$check('ical: folded line + \\n, VALARM ignored', ICalParser::text($events[0], 'DESCRIPTION'), "Line one\nline two");
[$utcDate] = ICalParser::dateTime(['value' => '20261207T230000Z', 'params' => []], $tz);
$check('ical: UTC value', $utcDate?->setTimezone($tz)->format('Y-m-d H:i'), '2026-12-08 00:00');
[$dateOnly, $isDateOnly] = ICalParser::dateTime(['value' => '20261201', 'params' => ['VALUE' => 'DATE']], $tz);
$check('ical: VALUE=DATE', [$dateOnly?->format('Y-m-d H:i'), $isDateOnly], ['2026-12-01 00:00', true]);

// ---------------------------------------------------------------- JsonPath
$item = ['id' => 'Event:1', 'slug' => 'my-event', 'address' => ['addressRegion' => '', 'addressLocality' => 'Elx'],
    'refDestination' => [['name' => 'Elche']], 'category' => [['text' => 'Music'], ['text' => 'Culture']], 'eventType' => [['text' => 'Concert']],
    'location' => ['location' => ['coordinates' => [38.1, -0.6]]]];
$check('path: fallback skips empty', JsonPath::get($item, 'address.addressRegion|address.addressLocality'), 'Elx');
$check('path: index', JsonPath::get($item, 'refDestination[0].name'), 'Elche');
$check('path: collect', JsonPath::get($item, 'category[].text'), ['Music', 'Culture']);
$check('path: merge list', JsonPath::get($item, ['category[].text', 'eventType[].text']), ['Music', 'Culture', 'Concert']);
$check('path: template', JsonPath::get($item, 'https://x.org/en/event/{{slug}}'), 'https://x.org/en/event/my-event');
$check('path: nested index', JsonPath::get($item, 'location.location.coordinates[1]'), -0.6);
$check('path: missing', JsonPath::get($item, 'nope.nothing'), null);

// ---------------------------------------------------------------- DOM / selectors / JSON-LD
$html = <<<'HTML'
<html><body>
<div class="list"><article class="event-card"><a class="title" href="/events/one/">Concierto</a><time datetime="2026-12-05T20:00">5 dic</time></article>
<article class="event-card featured"><a class="title" href="/events/two/">Teatro</a></article></div>
<div id="info"><span class="date">Sábado, 12 de diciembre de 2026</span> <span class="hour">19.30 h</span></div>
<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"WebPage"},{"@type":"MusicEvent","name":"Concierto de Navidad","startDate":"2026-12-12T19:30:00+01:00","location":{"@type":"Place","name":"ADDA","address":{"addressLocality":"Alicante"}}}]}</script>
</body></html>
HTML;
$xp = Dom::load($html);
$check('css: class + descendant', Dom::values($xp, '.event-card a.title'), ['Concierto', 'Teatro']);
$check('css: @attr suffix', Dom::values($xp, 'article.event-card > a@href'), ['/events/one/', '/events/two/']);
$check('css: multiple classes', Dom::value($xp, 'article.event-card.featured a'), 'Teatro');
$check('css: attribute selector', Dom::value($xp, 'time[datetime^=2026]@datetime'), '2026-12-05T20:00');
$check('css: id', Dom::value($xp, '#info .date'), 'Sábado, 12 de diciembre de 2026');
$check('xpath passthrough', Dom::value($xp, '//span[@class="hour"]'), '19.30 h');
$ld = JsonLd::findEvent($xp);
$check('json-ld: event in @graph', [$ld['name'] ?? null, $ld['location']['address']['addressLocality'] ?? null], ['Concierto de Navidad', 'Alicante']);

[$parsed, $hasTime] = DateText::parse('Sábado, 12 de diciembre de 2026 19.30 h', $tz);
$check('spanish date + time', [$parsed?->format('Y-m-d H:i'), $hasTime], ['2026-12-12 19:30', true]);
[$parsed, $hasTime] = DateText::parse("Dissabte 5 d'abril 2027", $tz);
$check('valencian date', [$parsed?->format('Y-m-d'), $hasTime], ['2027-04-05', false]);
[$parsed] = DateText::parse('05/12/2026', $tz);
$check('d/m/Y', $parsed?->format('Y-m-d'), '2026-12-05');

// ---------------------------------------------------------------- dedup: title similarity
$sim = new EventImporter\Dedup\TitleSimilarity($cities->keys());
$score = static fn (string $x, string $y): int => $sim->score($x, $y);
$check('sim: edition/city noise ignored', $score('Ruta de Taberneros Alicante II Edición', 'Ruta de Taberneros'), 100);
$check('sim: year + city ignored', $score('Fiestas Patronales de Torrevieja', 'Fiestas Patronales Torrevieja 2026'), 100);
$check('sim: word forms (prefix)', $score('Mercado de Navidad', 'Mercadillo de Navidad'), 100);
$check('sim: fuller title >= 85', $score('Visita guiada al yacimiento arqueológico Lucentum', 'Visitas guiadas Lucentum') >= 85, true);
$check('sim: one key word differs -> review band', $score('Exposición Permanente MARQ', 'Exposición Permanente MACA'), 67);
$check('sim: different events < 65', max($score('Mercado de Navidad', 'Concierto de Navidad'), $score('Christmas Fair', 'Christmas Market'), $score('Concierto de Año Nuevo', 'Concierto de Navidad')) < 65, true);
$check('sim: identical', $score('Festitíteres', 'FESTITÍTERES'), 100);

$check('dedup: PRIMARY_STATUSES are EventStatus values', array_map(static fn (string $v): bool => EventImporter\Domain\EventStatus::tryFrom($v) !== null, EventImporter\Dedup\Deduplicator::PRIMARY_STATUSES), [true, true, true, true]);

// ---------------------------------------------------------------- dedup: candidate scoring
$dedup = new EventImporter\Dedup\Deduplicator(new EventImporter\Database\EventRepository(), $settings, $sim);
$ev = static fn (string $title, string $start, string $city, bool $hasTime = true, string $venue = ''): EventImporter\Normalization\NormalizedEvent => new EventImporter\Normalization\NormalizedEvent(
    'a', '1', '', $title, EventImporter\Normalization\TextKey::make($title), '', $dt($start), $dt($start)->setTime(23, 59, 59), $hasTime, false, false, null,
    $city, EventImporter\Normalization\TextKey::make($city), $venue, '', null, null, [], [], '', '', 'es'
);
$row = static fn (string $title, string $start, string $city, int $allDay = 0, string $venue = ''): array => [
    'title' => $title, 'start_at' => $start, 'city_norm' => EventImporter\Normalization\TextKey::make($city), 'venue' => $venue, 'all_day' => $allDay,
];
$check('compare: different cities -> no match', $dedup->compare($ev('Mercado de Navidad', '2026-12-05 10:00', 'Rojales'), $row('Mercado de Navidad', '2026-12-05 10:00:00', 'Aspe')), null);
$check('compare: different cities but same venue -> compared',
    $dedup->compare($ev('Concierto', '2026-12-05 20:00', 'Alicante', true, 'Auditorio ADDA'), $row('Concierto', '2026-12-05 20:00:00', 'Elche', 0, 'ADDA Auditorio'))['score'] ?? null, 100);
$check('compare: same start time bonus',
    $dedup->compare($ev('Maratón Internacional Elche-Alicante', '2026-12-13 09:00', 'Alicante'), $row('Maratón Elche-Alicante', '2026-12-13 09:00:00', 'Alicante')), ['score' => 76, 'title' => 66, 'notes' => ['same start', 'same city']]);
$check('compare: same day bonus (all-day row)',
    $dedup->compare($ev('Ruta de Taberneros', '2026-11-16 00:00', 'Alicante', false), $row('Ruta de Taberneros Alicante II Edición', '2026-11-16 00:00:00', 'Alicante', 1))['score'] ?? null, 100);
$check('compare: unknown city penalty',
    $dedup->compare($ev('Exposición Permanente MARQ', '2026-12-01 10:00', ''), $row('Exposición Permanente MACA', '2026-12-02 10:00:00', 'Alicante'))['score'] ?? null, 57);

// ---------------------------------------------------------------- AI (mocked HTTP)
require __DIR__ . '/ai.php';

// ---------------------------------------------------------------- banner + publishing
require __DIR__ . '/publish.php';

if ($failures > 0) {
    WP_CLI::error("{$failures} check(s) failed, {$passed} passed.");
}
WP_CLI::success("All {$passed} checks passed.");
