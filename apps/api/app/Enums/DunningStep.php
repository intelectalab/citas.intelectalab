<?php

namespace App\Enums;

enum DunningStep: string
{
    case Retry = 'retry';
    case Remind = 'remind';
    case ReadOnly = 'readonly';
    case Cancel = 'cancel';
    case Extend = 'extend';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
