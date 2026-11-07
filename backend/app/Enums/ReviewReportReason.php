<?php

namespace App\Enums;

/**
 * Why a customer flagged a review.
 */
enum ReviewReportReason: string
{
    case Spam = 'spam';
    case Offensive = 'offensive';
    case OffTopic = 'off_topic';
    case FalseInformation = 'false_information';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Spam => 'Spam or advertising',
            self::Offensive => 'Offensive or abusive language',
            self::OffTopic => 'Not about this restaurant',
            self::FalseInformation => 'False or misleading',
            self::Other => 'Something else',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $reason) => ['value' => $reason->value, 'label' => $reason->label()],
            self::cases(),
        );
    }
}
