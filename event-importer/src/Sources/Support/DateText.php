<?php

declare(strict_types=1);

namespace EventImporter\Sources\Support;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Parses human-written dates from HTML pages ("12 de diciembre de 2026", "Dissabte 5 d'abril", "19.00 h").
 */
final class DateText
{
    private const MONTHS = [
        // es
        'enero' => 'January', 'febrero' => 'February', 'marzo' => 'March', 'abril' => 'April', 'mayo' => 'May',
        'junio' => 'June', 'julio' => 'July', 'agosto' => 'August', 'septiembre' => 'September', 'setiembre' => 'September',
        'octubre' => 'October', 'noviembre' => 'November', 'diciembre' => 'December',
        // ca / valencià
        'gener' => 'January', 'febrer' => 'February', 'març' => 'March', 'maig' => 'May', 'juny' => 'June',
        'juliol' => 'July', 'setembre' => 'September', 'novembre' => 'November', 'desembre' => 'December',
        // short es
        'ene' => 'Jan', 'abr' => 'Apr', 'ago' => 'Aug', 'dic' => 'Dec',
    ];

    private const NOISE = '/\b(de|del|d\'|lunes|martes|miércoles|miercoles|jueves|viernes|sábado|sabado|domingo|dilluns|dimarts|dimecres|dijous|divendres|dissabte|diumenge|monday|tuesday|wednesday|thursday|friday|saturday|sunday|h|hrs|horas)\b\.?/iu';

    /**
     * @param string $format Optional PHP createFromFormat() format applied after month translation.
     * @return array{0: DateTimeImmutable|null, 1: bool} [date, hasTime]
     */
    public static function parse(string $text, DateTimeZone $tz, string $format = ''): array
    {
        $text = trim($text);
        if ($text === '') {
            return [null, false];
        }

        $english = self::translate($text);
        $hasTime = (bool) preg_match('/\b\d{1,2}[:.]\d{2}\b/', $english);

        try {
            if ($format !== '') {
                $date = DateTimeImmutable::createFromFormat($format, $english, $tz);
                return [$date ?: null, $date ? str_contains($format, 'H') || str_contains($format, 'G') : false];
            }

            $clean = preg_replace('/\b(\d{1,2})\.(\d{2})\b/', '$1:$2', $english) ?? $english; // 19.00 -> 19:00
            $clean = preg_replace('/(\d{1,2})\/(\d{1,2})\/(\d{4})/', '$3-$2-$1', $clean) ?? $clean; // d/m/Y
            $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean, " ,");

            return [new DateTimeImmutable($clean, $tz), $hasTime];
        } catch (Exception) {
            return [null, false];
        }
    }

    public static function translate(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace(self::NOISE, ' ', $text) ?? $text;
        foreach (self::MONTHS as $local => $english) {
            $text = preg_replace('/\b' . preg_quote(trim($local), '/') . '\b\.?/u', $english, $text) ?? $text;
        }

        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }
}
