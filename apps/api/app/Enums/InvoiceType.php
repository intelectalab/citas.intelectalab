<?php

namespace App\Enums;

enum InvoiceType: string
{
    case Ticket = 'ticket';
    case Boleta = 'boleta';
    case Factura = 'factura';
    case NotaCredito = 'nota_credito';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
