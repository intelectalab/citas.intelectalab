<?php

namespace App\Support\AuditActions;

class CustomerActions
{
    public const ACTIONS = [
        'customer.call_logged'     => ['Registró una llamada con un cliente', 'customers'],
        'record.created_without_appointment' => ['Abrió una ficha de atención sin cita', 'records'],
        'customer.history_downloaded' => ['Descargó la historia completa de un cliente', 'records'],
        'record.shared_with_customer' => ['Compartió una ficha con el cliente en su portal', 'records'],
        'record.customer_signed'      => ['Guardó la firma del cliente en una ficha', 'records'],
        'record.customer_signature_removed' => ['Borró la firma del cliente de una ficha', 'records'],
        'record.unshared_with_customer' => ['Dejó de compartir una ficha con el cliente', 'records'],
    ];

    public const FIELDS = [
        'weight_kg'       => 'Peso (kg)',
        'color'           => 'Color',
        'sterilized'      => 'Esterilizado',
        'microchip'       => 'Microchip',
        'relationship'    => 'Parentesco',
        'is_confidential' => 'Confidencial',
    ];
}
