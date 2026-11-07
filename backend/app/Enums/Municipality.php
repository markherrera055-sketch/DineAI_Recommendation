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
     * Every option in display order, ready for the frontend.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $municipality) => ['value' => $municipality->value, 'label' => $municipality->label()],
            self::cases(),
        );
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
