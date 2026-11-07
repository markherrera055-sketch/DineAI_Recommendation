<?php

namespace App\Enums;

/**
 * Municipalities of Oriental Mindoro's 2nd District that DineAI covers.
 */
enum Municipality: string
{
    case Bongabong = 'bongabong';
    case Bansud = 'bansud';
    case Gloria = 'gloria';
    case Mansalay = 'mansalay';
    case Pinamalayan = 'pinamalayan';
    case Pola = 'pola';
    case Roxas = 'roxas';
    case Bulalacao = 'bulalacao';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * The selectable 2nd District municipalities, alphabetically, ready for the frontend.
     *
     * Pola stays a case only so older rows still load; it is never offered.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $municipality) => ['value' => $municipality->value, 'label' => $municipality->label()],
            self::secondDistrict(),
        );
    }

    public function isInSecondDistrict(): bool
    {
        return in_array($this, self::secondDistrict(), true);
    }

    /**
     * Approximate coordinates of the town proper (poblacion), used to estimate how far
     * a restaurant is from a customer's preferred municipality.
     *
     * @return array{latitude: float, longitude: float}
     */
    public function townCenter(): array
    {
        [$latitude, $longitude] = match ($this) {
            self::Pinamalayan => [13.0360, 121.4880],
            self::Gloria => [12.9720, 121.4780],
            self::Bansud => [12.8620, 121.4570],
            self::Bongabong => [12.7446, 121.4883],
            self::Roxas => [12.5858, 121.5216],
            self::Mansalay => [12.5205, 121.4386],
            self::Bulalacao => [12.3236, 121.3437],
            self::Pola => [13.1440, 121.4400],
        };

        return ['latitude' => $latitude, 'longitude' => $longitude];
    }

    /**
     * The seven municipalities of the 2nd Legislative District, alphabetically.
     *
     * Pola belongs to the 1st District, so restaurants and the Explore Map exclude it.
     *
     * @return list<self>
     */
    public static function secondDistrict(): array
    {
        return [
            self::Bansud,
            self::Bongabong,
            self::Bulalacao,
            self::Gloria,
            self::Mansalay,
            self::Pinamalayan,
            self::Roxas,
        ];
    }

    /**
     * @return list<string>
     */
    public static function secondDistrictValues(): array
    {
        return array_map(fn (self $municipality) => $municipality->value, self::secondDistrict());
    }
}
