<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case CheckedIn = 'checked_in';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    public const RELEASED = [self::Cancelled, self::NoShow];

    public function label(): string
    {
        return match ($this) {
            self::Pending    => 'Pendiente',
            self::Confirmed  => 'Confirmada',
            self::CheckedIn  => 'Llegó',
            self::InProgress => 'En atención',
            self::Completed  => 'Atendida',
            self::Cancelled  => 'Cancelada',
            self::NoShow     => 'No asistió',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending                     => 'warn',
            self::Confirmed                   => 'info',
            self::CheckedIn, self::InProgress => 'accent',
            self::Completed                   => 'ok',
            self::Cancelled                   => 'muted',
            self::NoShow                      => 'bad',
        };
    }

    public function isReleased(): bool
    {
        return in_array($this, self::RELEASED, true);
    }

    public function isReschedulable(): bool
    {
        return $this === self::Pending || $this === self::Confirmed;
    }

    public function isClosed(): bool
    {
        return $this === self::Completed || $this->isReleased();
    }

    public function isOpen(): bool
    {
        return !$this->isClosed();
    }

    public static function valueOf(self|string|null $status): ?string
    {
        return $status instanceof self ? $status->value : $status;
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
