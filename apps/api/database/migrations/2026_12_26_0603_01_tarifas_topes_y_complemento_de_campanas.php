<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const RATES = [
        ['whatsapp', 'marketing', '0.2339', '0', 'Referencia de Meta: promoción'],
        ['whatsapp', 'utility', '0.0998', '0', 'Referencia de Meta: aviso'],
        ['whatsapp', 'service', '0.0998', '0', 'Referencia de Meta: respuesta'],
        ['whatsapp', 'authentication', '0.0998', '0', 'Referencia de Meta: código'],
        ['email', 'marketing', '0.0040', '0.02', 'Inicial: correo, costo supuesto'],
    ];

    private const EMAILS = ['individual' => 200, 'esencial' => 500, 'profesional' => 1500, 'empresarial' => 3000];

    private const OLD_TEXT = '500 mensajes de WhatsApp más cada mes, para recordatorios y campañas.';

    private const NEW_TEXT = 'Amplía en 500 el límite de envíos por WhatsApp desde el sistema. No incluye el costo de Meta. Ya no se ofrece.';

    public function up(): void
    {
        if (!DB::table('platform_message_rates')->exists()) {
            foreach (self::RATES as [$channel, $category, $cost, $price, $note]) {
                DB::table('platform_message_rates')->insert(['channel' => $channel, 'category' => $category, 'cost' => $cost, 'price' => $price, 'note' => $note]);
            }
        }

        foreach (self::EMAILS as $slug => $emails) {
            DB::update(
                "UPDATE saas_plans SET limits = coalesce(limits, '{}'::jsonb) || jsonb_build_object('campaign_emails_platform_month', ?::int) WHERE slug = ? AND NOT jsonb_exists(coalesce(limits, '{}'::jsonb), 'campaign_emails_platform_month')",
                [$emails, $slug],
            );
        }

        DB::table('saas_addons')->insertOrIgnore([
            'code'               => 'crece',
            'name'               => 'Campañas y automatizaciones',
            'description'        => 'Escríbeles a los clientes que no vuelven, saluda cumpleaños y llena turnos libres. Los WhatsApp los cobra Meta aparte.',
            'monthly_price'      => 49,
            'module_keys'        => json_encode(['marketing', 'automations']),
            'status'             => 'inactive',
            'presentation_order' => 4,
        ]);

        DB::table('saas_addons')->where('code', 'whatsapp-500')->where('status', 'active')->update(['status' => 'inactive', 'updated_at' => now()]);
        DB::table('saas_addons')->where('code', 'whatsapp-500')->where('description', self::OLD_TEXT)->update(['description' => self::NEW_TEXT]);
    }

    public function down(): void
    {
        DB::table('saas_addons')->where('code', 'whatsapp-500')->where('description', self::NEW_TEXT)->update(['description' => self::OLD_TEXT]);
        DB::table('saas_addons')->where('code', 'crece')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('tenant_addons')->whereColumn('tenant_addons.addon_id', 'saas_addons.id'))
            ->delete();
        DB::update("UPDATE saas_plans SET limits = limits - 'campaign_emails_platform_month' WHERE limits IS NOT NULL");
    }
};
