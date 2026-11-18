<?php

namespace App\Support;

/**
 * Great-circle distance between two coordinates.
 */
class Geo
{
    private const EARTH_RADIUS_KM = 6371.0;

    /**
     * @param  array{latitude: float, longitude: float}  $from
     * @param  array{latitude: float, longitude: float}  $to
     */
    public static function distanceKm(array $from, array $to): float
    {
        $latitudeDelta = deg2rad($to['latitude'] - $from['latitude']);
        $longitudeDelta = deg2rad($to['longitude'] - $from['longitude']);

        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($from['latitude'])) * cos(deg2rad($to['latitude'])) * sin($longitudeDelta / 2) ** 2;

        return self::EARTH_RADIUS_KM * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
