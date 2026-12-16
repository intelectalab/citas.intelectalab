<?php

namespace App\Enums;

enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Expired = 'expired';
    case Canceled = 'canceled';

    public function isCurrent(): bool
    {
        return $this === self::Active || $this === self::Trialing;
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
