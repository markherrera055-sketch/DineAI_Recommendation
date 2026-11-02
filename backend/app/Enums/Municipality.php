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
}
