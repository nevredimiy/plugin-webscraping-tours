<?php

declare(strict_types=1);

namespace EventImporter\Banner;

use DateTimeImmutable;

/**
 * Short human date ranges for banners, in en / es / ru (others fall back to en):
 *   5 December 2026, 19:30 | 1–8 December 2026 | 28 November – 3 December 2026
 *   5 de diciembre de 2026  | 1–8 de diciembre de 2026
 *   5 декабря 2026          | 1–8 декабря 2026
 */
final class DateLabel
{
    private const MONTHS = [
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        'es' => ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'],
        // Genitive, as used after a day number.
        'ru' => ['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'],
    ];

    /** Russian names of the larger Costa Blanca towns; others keep their Spanish name. */
    private const CITIES_RU = [
        'Alicante' => 'Аликанте', 'Elche' => 'Эльче', 'Torrevieja' => 'Торревьеха', 'Benidorm' => 'Бенидорм',
        'Orihuela' => 'Ориуэла', 'Alcoy' => 'Алькой', 'Dénia' => 'Дения', 'Jávea' => 'Хавеа', 'Calpe' => 'Кальпе',
        'Altea' => 'Альтеа', 'Villajoyosa' => 'Вильяхойоса', 'Santa Pola' => 'Санта-Пола', 'Finestrat' => 'Финестрат',
        'La Nucía' => 'Ла-Нусия', 'Alfaz del Pi' => 'Альфас-дель-Пи', 'El Campello' => 'Эль-Кампельо',
        'Guardamar del Segura' => 'Гвардамар-дель-Сегура', 'Elda' => 'Эльда', 'Petrer' => 'Петрер', 'Villena' => 'Вильена',
        'Polop' => 'Полоп', 'Teulada-Moraira' => 'Теулада-Морайра', 'Benissa' => 'Бениса', 'Pilar de la Horadada' => 'Пилар-де-ла-Орадада',
        'Rojales' => 'Рохалес', 'Guadalest' => 'Гвадалест', 'San Vicente del Raspeig' => 'Сан-Висенте-дель-Распеч',
        'San Juan de Alicante' => 'Сан-Хуан-де-Аликанте', 'Mutxamel' => 'Мучамель', 'Novelda' => 'Новельда',
    ];

    public static function range(DateTimeImmutable $start, DateTimeImmutable $end, bool $hasTime, string $lang): string
    {
        $lang = isset(self::MONTHS[$lang]) ? $lang : 'en';

        if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
            $label = self::full($start, $lang);
            return $hasTime ? $label . ', ' . $start->format('H:i') : $label;
        }

        $sameYear  = $start->format('Y') === $end->format('Y');
        $sameMonth = $sameYear && $start->format('m') === $end->format('m');

        if ($sameMonth) {
            $days = $start->format('j') . '–' . $end->format('j');
            return match ($lang) {
                'es'    => sprintf('%s de %s de %s', $days, self::month($end, $lang), $end->format('Y')),
                'ru'    => sprintf('%s %s %s', $days, self::month($end, $lang), $end->format('Y')),
                default => sprintf('%s %s %s', $days, self::month($end, $lang), $end->format('Y')),
            };
        }

        $from = $sameYear ? self::dayMonth($start, $lang) : self::full($start, $lang);

        return $from . ' – ' . self::full($end, $lang);
    }

    public static function city(string $city, string $lang): string
    {
        return $lang === 'ru' ? (self::CITIES_RU[$city] ?? $city) : $city;
    }

    private static function full(DateTimeImmutable $date, string $lang): string
    {
        return $lang === 'es'
            ? sprintf('%s de %s', self::dayMonth($date, $lang), $date->format('Y'))
            : sprintf('%s %s', self::dayMonth($date, $lang), $date->format('Y'));
    }

    private static function dayMonth(DateTimeImmutable $date, string $lang): string
    {
        return $lang === 'es'
            ? sprintf('%s de %s', $date->format('j'), self::month($date, $lang))
            : sprintf('%s %s', $date->format('j'), self::month($date, $lang));
    }

    private static function month(DateTimeImmutable $date, string $lang): string
    {
        return self::MONTHS[$lang][(int) $date->format('n') - 1];
    }
}
