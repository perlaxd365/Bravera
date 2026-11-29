<?php

namespace App\Modules\AiManager\Services;

use App\Models\ShalomAgency;
use App\Modules\Shipping\Services\NominatimGeocoder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Busca las agencias Shalom más cercanas a una ciudad, provincia o dirección.
 *
 * Primero intenta geocodificar el texto libre (Nominatim) y ordena por
 * distancia real; si no hay coordenadas, ordena por coincidencia de
 * departamento/provincia/distrito. Las 512 agencias se filtran en PHP para
 * que la comparación sea insensible a tildes y mayúsculas.
 */
class ShalomLocatorService
{
    public function __construct(
        private readonly NominatimGeocoder $geocoder,
    ) {}

    /**
     * @return array{location: string, geocoded: bool, agencies: array<int, array<string, mixed>>}
     */
    public function search(string $location, int $limit = 5): array
    {
        $location = trim($location);
        $limit = min(max($limit, 1), 10);

        if ($location === '') {
            return ['location' => '', 'geocoded' => false, 'agencies' => []];
        }

        $agencies = $this->agencies();
        $tokens = $this->tokens($location);
        $query = $this->normalize($location);
        $point = null;

        $scored = [];

        foreach ($agencies as $agency) {
            $score = $this->textScore($agency, $tokens, $query);

            if ($score > 0) {
                $scored[] = [
                    ...$agency,
                    'score' => $score,
                    'distance_km' => null,
                ];
            }
        }

        /*
        | Si la ciudad/provincia ya coincide con al menos 3 agencias, no hace
        | falta geocodificar: la respuesta es inmediata. Solo se llama a
        | Nominatim cuando el texto libre no alcanza.
        */
        if (count($scored) < 3) {
            $point = $this->geocoder->geocode($location.' , Peru');

            if ($point !== null) {
                $scored = [];

                foreach ($agencies as $agency) {
                    $score = $this->textScore($agency, $tokens, $query);
                    $distance = null;

                    if ($agency['latitude'] !== null && $agency['longitude'] !== null) {
                        $distance = round($this->distanceKm(
                            (float) $point['lat'],
                            (float) $point['lon'],
                            (float) $agency['latitude'],
                            (float) $agency['longitude'],
                        ), 1);
                    }

                    if ($score > 0 || $distance !== null) {
                        $scored[] = [
                            ...$agency,
                            'score' => $score,
                            'distance_km' => $distance,
                        ];
                    }
                }
            }
        }

        usort($scored, function (array $a, array $b): int {
            if ($a['distance_km'] !== null && $b['distance_km'] !== null) {
                return $a['distance_km'] <=> $b['distance_km'];
            }

            if ($a['distance_km'] !== null) {
                return -1;
            }

            if ($b['distance_km'] !== null) {
                return 1;
            }

            return $b['score'] <=> $a['score'];
        });

        return [
            'location' => $location,
            'geocoded' => $point !== null,
            'agencies' => array_slice($scored, 0, $limit),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function agencies(): array
    {
        return Cache::remember('ai_manager:shalom:agencies', now()->addMinutes(10), function (): array {
            return ShalomAgency::query()
                ->active()
                ->orderBy('department')
                ->orderBy('province')
                ->orderBy('district')
                ->get([
                    'id',
                    'code',
                    'department',
                    'province',
                    'district',
                    'address',
                    'modality',
                    'latitude',
                    'longitude',
                ])
                ->map(fn (ShalomAgency $agency) => [
                    'id' => $agency->id,
                    'code' => $agency->code,
                    'department' => $agency->department,
                    'province' => $agency->province,
                    'district' => $agency->district,
                    'address' => $agency->address,
                    'modality' => $agency->modality,
                    'latitude' => $agency->latitude,
                    'longitude' => $agency->longitude,
                ])
                ->all();
        });
    }

    /**
     * @param  array<string, mixed>  $agency
     * @param  array<int, string>  $tokens
     */
    private function textScore(array $agency, array $tokens, string $query): int
    {
        $text = $this->normalize(implode(' ', [
            $agency['department'],
            $agency['province'],
            $agency['district'],
            $agency['address'],
        ]));

        $score = 0;

        foreach ($tokens as $token) {
            if (str_contains($text, $token)) {
                $score += 2;
            }
        }

        if (str_contains($text, $query)) {
            $score += 5;
        }

        return $score;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $location): array
    {
        $tokens = preg_split('/[^a-z0-9]+/', $this->normalize($location)) ?: [];

        $stopwords = ['de', 'del', 'la', 'las', 'el', 'los', 'y', 'en', 'peru', 'ciudad', 'distrito', 'provincia'];

        return array_values(array_unique(array_filter(
            $tokens,
            fn (string $token) => mb_strlen($token) >= 3 && ! in_array($token, $stopwords, true),
        )));
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(Str::ascii($value), 'UTF-8');
    }

    private function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earth = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
