<?php

namespace App\Enums;

/**
 * How much a customer usually spends on a meal, chosen during personalization.
 */
enum BudgetRange: string
{
    case Below100 = 'below_100';
    case From100To200 = '100_200';
    case From201To300 = '201_300';
    case From301To500 = '301_500';
    case Above500 = 'above_500';

    public function label(): string
    {
        return match ($this) {
            self::Below100 => 'Below ₱100',
            self::From100To200 => '₱100–₱200',
            self::From201To300 => '₱201–₱300',
            self::From301To500 => '₱301–₱500',
            self::Above500 => 'Above ₱500',
        };
    }

    /**
     * Every option in display order, ready for the frontend.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $budget) => ['value' => $budget->value, 'label' => $budget->label()],
            self::cases(),
        );
    }
}
