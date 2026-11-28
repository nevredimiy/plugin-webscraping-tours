<?php

declare(strict_types=1);

namespace EventImporter\Normalization;

/**
 * Municipalities of the Alicante province (Costa Blanca) with Spanish/Valencian spellings.
 * Canonical name => aliases. Extensible with the "eia_city_directory" filter.
 */
final class CityDirectory
{
    private const PROVINCE_KEY = 'alicante';

    private const CITIES = [
        'Alicante'                  => ['Alacant', 'Alicante/Alacant', 'Alacant/Alicante'],
        'Elche'                     => ['Elx', 'Elche/Elx', 'Elx/Elche'],
        'Torrevieja'                => ['Torrevella'],
        'Orihuela'                  => ['Oriola', 'Orihuela Costa'],
        'Benidorm'                  => [],
        'Alcoy'                     => ['Alcoi', 'Alcoy/Alcoi'],
        'San Vicente del Raspeig'   => ['Sant Vicent del Raspeig', 'San Vicente'],
        'Elda'                      => [],
        'Petrer'                    => ['Petrel'],
        'Villena'                   => [],
        'Santa Pola'                => [],
        'Dénia'                     => ['Denia'],
        'Jávea'                     => ['Xàbia', 'Xabia', 'Javea', 'Xàbia/Jávea'],
        'Villajoyosa'               => ['La Vila Joiosa', 'Vila Joiosa', 'Villajoyosa/La Vila Joiosa'],
        'Calpe'                     => ['Calp'],
        'Altea'                     => [],
        'Alfaz del Pi'              => ["l'Alfàs del Pi", 'Alfàs del Pi', 'El Albir', 'Albir'],
        'Finestrat'                 => [],
        'El Campello'               => ['Campello'],
        'Mutxamel'                  => ['Muchamiel'],
        "San Juan de Alicante"      => ["Sant Joan d'Alacant"],
        'Crevillent'                => ['Crevillente'],
        'Novelda'                   => [],
        'Aspe'                      => [],
        'Ibi'                       => [],
        'Pinoso'                    => ['El Pinós', 'Pinós', 'Pinoso/Pinós'],
        'Monóvar'                   => ['Monòver', 'Monovar'],
        'Guardamar del Segura'      => ['Guardamar'],
        'Pilar de la Horadada'      => ['El Pilar de la Horadada'],
        'Rojales'                   => ['Ciudad Quesada'],
        'Almoradí'                  => [],
        'Callosa de Segura'         => [],
        "Callosa d'en Sarrià"       => ['Callosa de Ensarriá'],
        'Teulada-Moraira'           => ['Teulada', 'Moraira'],
        'Benissa'                   => ['Benisa'],
        'Pego'                      => [],
        'Polop'                     => ['Polop de la Marina'],
        'La Nucía'                  => ['La Nucia'],
        'Cocentaina'                => [],
        'Muro de Alcoy'             => ["Muro d'Alcoi"],
        'Castalla'                  => [],
        'Onil'                      => [],
        'Biar'                      => [],
        'Sax'                       => [],
        'Busot'                     => [],
        'Jijona'                    => ['Xixona'],
        'Tibi'                      => [],
        'Agost'                     => [],
        'Pedreguer'                 => [],
        'Ondara'                    => [],
        'El Verger'                 => ['Vergel'],
        'Gata de Gorgos'            => [],
        'Orba'                      => [],
        'La Vall de Gallinera'      => ['Vall de Gallinera'],
        "La Vall d'Ebo"             => ["Vall d'Ebo"],
        'La Vall de Laguar'         => ['Vall de Laguar'],
        'Guadalest'                 => ['El Castell de Guadalest', 'Castell de Guadalest'],
        'Relleu'                    => [],
        'Orxeta'                    => [],
        'Sella'                     => [],
        'Bigastro'                  => [],
        'Benejúzar'                 => [],
        'Dolores'                   => [],
        'Catral'                    => [],
        'Cox'                       => [],
        'Redován'                   => [],
        'San Fulgencio'             => [],
        'San Miguel de Salinas'     => [],
        'Los Montesinos'            => [],
        'Formentera del Segura'     => [],
        'Benijófar'                 => [],
        'Algorfa'                   => [],
        'Albatera'                  => [],
        'Hondón de las Nieves'      => ['El Fondó de les Neus'],
        'Hondón de los Frailes'     => [],
        'La Romana'                 => [],
        'Banyeres de Mariola'       => ['Bañeres'],
        'Bocairent'                 => [],
    ];

    /** @var array<string, string>|null alias key => canonical name */
    private ?array $index = null;

    /** Canonical name for an exact city value ("Alicante/Alacant", "Pinoso/Pinós (El)"), or a cleaned-up value. */
    public function canonical(string $city): string
    {
        $clean = self::clean($city);
        if ($clean === '') {
            return '';
        }

        $index = $this->index();
        foreach ([$clean, ...explode('/', $clean)] as $candidate) {
            $key = TextKey::make($candidate);
            if (isset($index[$key])) {
                return $index[$key];
            }
        }

        return trim(explode('/', $clean)[0]);
    }

    /**
     * Finds a known city inside free text (address, venue).
     *
     * Spanish addresses end with "<postal code> <city>[, <province>]", while street names often contain
     * other city names ("Avenida de Jijona, 5, 03012 Alacant"). So:
     *  1. if there is a 03xxx postal code, the first city right after it wins;
     *  2. otherwise the last city in the text wins, ignoring a trailing "Alicante" (the province name)
     *     when another city was found.
     */
    public function findIn(string $text): ?string
    {
        $haystack = ' ' . TextKey::make($text) . ' ';
        if (trim($haystack) === '') {
            return null;
        }

        /** @var list<array{pos: int, len: int, city: string}> $matches */
        $matches = [];
        foreach ($this->index() as $key => $canonical) {
            $needle = ' ' . $key . ' ';
            $offset = 0;
            while (($pos = strpos($haystack, $needle, $offset)) !== false) {
                $matches[] = ['pos' => $pos, 'len' => strlen($key), 'city' => $canonical];
                $offset    = $pos + 1;
            }
        }
        if ($matches === []) {
            return null;
        }

        // Longer names first at the same position ("san vicente del raspeig" over "san vicente").
        usort($matches, static fn (array $a, array $b): int => [$a['pos'], -$a['len']] <=> [$b['pos'], -$b['len']]);

        if (preg_match('/ 03\d{3} /', $haystack, $m, PREG_OFFSET_CAPTURE)) {
            $after = (int) $m[0][1] + strlen($m[0][0]) - 2;
            foreach ($matches as $match) {
                if ($match['pos'] >= $after) {
                    return $match['city'];
                }
            }
        }

        $province = $this->index()[self::PROVINCE_KEY] ?? 'Alicante';
        $others   = array_filter($matches, static fn (array $m): bool => $m['city'] !== $province);
        $pool     = $others !== [] ? array_values($others) : $matches;

        return $pool[count($pool) - 1]['city'];
    }

    /** @return list<string> All known city names and aliases as TextKey strings. */
    public function keys(): array
    {
        return array_map('strval', array_keys($this->index()));
    }

    /** "Vall de Gallinera (La)" -> "La Vall de Gallinera"; trims and collapses spaces. */
    private static function clean(string $city): string
    {
        $city = trim(preg_replace('/\s+/u', ' ', $city) ?? $city);
        if (preg_match('/^(.*?)\s*\((El|La|Els|Les|Los|Las|L\')\)\s*$/iu', $city, $m)) {
            $article = $m[2];
            $city    = str_ends_with($article, "'") ? $article . $m[1] : $article . ' ' . $m[1];
        }

        return $city;
    }

    /** @return array<string, string> */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }

        /** @var array<string, list<string>> $cities */
        $cities = apply_filters('eia_city_directory', self::CITIES);
        $index  = [];
        foreach ($cities as $canonical => $aliases) {
            foreach ([$canonical, ...$aliases] as $name) {
                $key = TextKey::make(self::clean($name));
                if ($key !== '') {
                    $index[$key] = $canonical;
                }
            }
        }

        return $this->index = $index;
    }
}
