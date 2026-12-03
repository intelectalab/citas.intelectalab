<?php

namespace App\Support;

use App\Models\Tenant;

class TenantStates
{
    public const KIT = [
        'trialing'  => ['label' => 'En prueba', 'next' => ['active', 'cancelled'], 'read_only' => false],
        'active'    => ['label' => 'Activa', 'next' => ['past_due', 'suspended', 'cancelled'], 'read_only' => false],
        'past_due'  => ['label' => 'Pago vencido', 'next' => ['active', 'suspended'], 'read_only' => false],
        'suspended' => ['label' => 'Suspendida', 'next' => ['active', 'cancelled'], 'read_only' => true],
        'cancelled' => ['label' => 'Cancelada', 'next' => [], 'read_only' => true],
    ];

    public static function of(Tenant $tenant): array
    {
        $billing = Subscriptions::state($tenant);
        $state = $billing['state'] ?? 'none';

        $kit = match (true) {
            $tenant->status === 'suspended'           => 'suspended',
            ($billing['reason'] ?? null) === 'canceled' => 'cancelled',
            $state === 'none'                         => 'cancelled',
            $state === 'trial'                        => 'trialing',
            $state === 'grace', $state === 'locked'   => 'past_due',
            default                                   => 'active',
        };

        return [
            'key'       => $kit,
            'label'     => self::KIT[$kit]['label'],
            'read_only' => $state === 'locked' || $state === 'none' || $tenant->status === 'suspended',
            'detail'    => match (true) {
                $tenant->status === 'suspended' => 'Nadie de la empresa puede entrar.',
                $state === 'grace'              => 'Está en los días de gracia: todavía funciona todo.',
                $state === 'locked'             => 'Solo lectura: puede ver y exportar, pero no agendar, vender ni cambiar nada.',
                $state === 'none'               => 'No tiene plan: solo lectura.',
                default                         => null,
            },
        ];
    }
}
