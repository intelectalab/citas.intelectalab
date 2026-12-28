<?php

namespace App\Support;

use App\Models\AuditEvent;
use App\Models\BusinessType;
use App\Models\Customer;
use App\Models\SaaSPlan;
use App\Models\SaasModule;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class Audit
{
    public const AREAS = [
        'companies'      => 'Empresas y planes',
        'business_types' => 'Rubros',
        'platform'       => 'Personalización de la plataforma',
        'data_access'    => 'Accesos a los datos',
        'support'        => 'Soporte',
        'access'         => 'Ingresos',
        'look'           => 'Personalización de la empresa',
        'team'           => 'Equipo y permisos',
        'data'           => 'Descargas de datos',
        'records'        => 'Fichas',
        'money'          => 'Dinero',
        'settings'       => 'Configuración',
        'catalog'        => 'Catálogo e inventario',
        'customers'      => 'Clientes',
        'agenda'         => 'Citas',
        'marketing'      => 'Marketing',
        'other'          => 'Otras',
    ];

    public const ACTIONS = [
        'tenant.created'                  => ['Creó la empresa', 'companies'],
        'tenant.updated'                  => ['Cambió los datos de la empresa', 'companies'],
        'tenant.deleted'                  => ['Eliminó la empresa', 'companies'],
        'tenant.deletion_scheduled'       => ['Pidió borrar la empresa (se borra al cumplirse el plazo)', 'companies'],
        'tenant.deletion_canceled'        => ['Anuló el borrado de la empresa', 'companies'],
        'tenant.plan_changed'             => ['Cambió el plan de la empresa', 'companies'],
        'tenant.modules_changed'          => ['Cambió los módulos que la plataforma le apaga', 'companies'],
        'tenant.suspended'                => ['Suspendió la empresa', 'companies'],
        'tenant.reactivated'              => ['Reactivó la empresa', 'companies'],
        'subscription.payment_registered' => ['Registró un pago de la suscripción', 'companies'],
        'subscription.payment_voided' => ['Anuló un pago de la suscripción', 'companies'],
        'subscription.extended'           => ['Extendió la suscripción', 'companies'],
        'subscription.canceled'           => ['Canceló la suscripción', 'companies'],
        'subscription.plan_changed'       => ['Cambió su plan', 'companies'],
        'subscription.card_cancelled'     => ['Canceló el cobro automático a la tarjeta', 'companies'],
        'subscription.cancel_requested'   => ['Pidió dar de baja la empresa', 'companies'],
        'subscription.cancel_resumed'     => ['Anuló la baja de la empresa', 'companies'],
        'subscription.offer_accepted'     => ['Aceptó la oferta para quedarse', 'companies'],
        'subscription.cancel_offer_changed' => ['Cambió la oferta para quedarse', 'platform'],
        'subscription.card_saved'         => ['Guardó una tarjeta para el cobro del plan', 'companies'],
        'subscription.paid_online'        => ['Pagó el plan en línea', 'companies'],
        'subscription.dunning_action'     => ['Gestionó un pago vencido', 'companies'],
        'wallet.topup_started'            => ['Empezó una recarga de saldo para correos', 'companies'],
        'wallet.settings_changed'         => ['Cambió el aviso o la recarga automática del saldo para correos', 'companies'],
        'wallet.adjusted'                 => ['Ajustó el saldo para correos', 'companies'],
        'platform.message_rate_saved'     => ['Cambió la tarifa de un mensaje', 'platform'],
        'platform.wallet_settings_changed' => ['Cambió las recargas del saldo para correos', 'platform'],
        'platform.whatsapp_brake_changed' => ['Cambió el freno de emergencia de WhatsApp', 'platform'],
        'platform.gift_card_limits_changed' => ['Cambió los topes de las gift cards en línea', 'platform'],
        'platform.rules_changed'          => ['Cambió las reglas de la plataforma', 'platform'],
        'platform.plan_modules_changed'   => ['Cambió qué incluye un plan', 'platform'],
        'subscription.transfer_sent'      => ['Envió un comprobante de pago del plan', 'companies'],
        'subscription.transfer_approved'  => ['Aprobó un pago del plan por transferencia', 'companies'],
        'subscription.transfer_rejected'  => ['Rechazó un pago del plan por transferencia', 'companies'],
        'platform.billing_changed'        => ['Cambió el cobro de la plataforma', 'platform'],
        'plan.created'                    => ['Creó un plan', 'companies'],
        'plan.updated'                    => ['Cambió un plan', 'companies'],
        'plan.deleted'                    => ['Eliminó un plan', 'companies'],
        'tenant.business_type_changed'    => ['Cambió el rubro de la empresa', 'business_types'],
        'tenant.business_profile_applied' => ['Le aplicó los cambios del rubro', 'business_types'],
        'business_type.created'           => ['Creó un rubro', 'business_types'],
        'business_type.updated'           => ['Cambió un rubro', 'business_types'],
        'business_type.deleted'           => ['Eliminó un rubro', 'business_types'],
        'impersonation.started'           => ['Entró a la empresa como soporte', 'support'],
        'impersonation.ended'             => ['Salió de la sesión de soporte', 'support'],
        'platform.settings_changed'       => ['Cambió la configuración de la plataforma', 'platform'],
        'platform.look_file_changed'      => ['Subió un archivo de la personalización', 'platform'],
        'platform.look_file_removed'      => ['Quitó un archivo de la personalización', 'platform'],
        'platform.site_image_changed'     => ['Cambió una foto del sitio', 'platform'],
        'platform.site_image_framed'      => ['Cambió el encuadre de una foto del sitio', 'platform'],
        'platform.site_image_restored'    => ['Volvió a la foto original del sitio', 'platform'],
        'platform.colors_changed'         => ['Cambió los colores de la plataforma', 'platform'],
        'business_type.colors_changed'    => ['Cambió los colores de un rubro', 'business_types'],
        'tenant.vocabulary_changed'       => ['Cambió el vocabulario', 'look'],
        'tenant.branding_changed'         => ['Cambió la marca y los colores', 'look'],
        'tenant.branding_logo_changed'    => ['Subió un logo', 'look'],
        'tenant.branding_logo_removed'    => ['Quitó un logo', 'look'],
        'tenant.documents_changed'        => ['Cambió el diseño de los documentos', 'look'],
        'tenant.signature_changed'        => ['Subió la firma y sello', 'look'],
        'tenant.signature_removed'        => ['Quitó la firma y sello', 'look'],
        'tenant.code_prefixes_changed'    => ['Cambió las letras de los códigos', 'look'],
        'tenant.portal_texts_changed'     => ['Cambió los textos del portal', 'look'],
        'tenant.privacy_changed'          => ['Cambió la política de privacidad', 'look'],
        'professional.signature_changed'  => ['Subió la firma de un profesional', 'look'],
        'professional.signature_removed'  => ['Quitó la firma de un profesional', 'look'],
        'professional.photo_changed'      => ['Cambió la foto de un profesional', 'team'],
        'professional.photo_removed'      => ['Quitó la foto de un profesional', 'team'],
        'access.change'                   => ['Cambió permisos', 'team'],
        'data.export'                     => ['Descargó una lista', 'data'],
        'report.scheduled'                => ['Programó un reporte por correo', 'data'],
        'backup.created'                  => ['Hizo un respaldo', 'data'],
        'backup.downloaded'               => ['Descargó un respaldo', 'data'],
        'backup.restore_requested'        => ['Pidió restaurar un respaldo', 'data'],
        'backup.restored'                 => ['Restauró un respaldo', 'data'],
        'backup.restore_failed'           => ['No se pudo restaurar un respaldo', 'data'],
        'backup.deleted'                  => ['Borró un respaldo', 'data'],
        'backup.platform_created'         => ['Hizo un respaldo de la plataforma', 'platform'],
        'backup.platform_downloaded'      => ['Descargó un respaldo de la plataforma', 'platform'],
        'backup.platform_restore_requested' => ['Pidió restaurar un respaldo de la plataforma', 'platform'],
        'backup.platform_restored'        => ['Restauró un respaldo de la plataforma', 'platform'],
        'backup.platform_restore_failed'  => ['No se pudo restaurar un respaldo de la plataforma', 'platform'],
        'backup.platform_deleted'         => ['Borró un respaldo de la plataforma', 'platform'],
        'care_record.emergency_access'    => ['Abrió una ficha privada por emergencia', 'records'],
        'auth.login'                      => ['Entró al sistema', 'access'],
        'auth.logout'                     => ['Cerró sesión', 'access'],
        'auth.idle_logout'                => ['Se cerró su sesión por inactividad', 'access'],
        'auth.failed'                     => ['Escribió una contraseña equivocada', 'access'],
        'auth.blocked'                    => ['No pudo entrar: cuenta desactivada o empresa suspendida', 'access'],
        'auth.locked'                     => ['Su cuenta se bloqueó por intentos fallidos', 'access'],
        'auth.code_failed'                => ['Escribió mal el código de ingreso', 'access'],
        'auth.code_skipped'               => ['Entró sin código porque el correo de la plataforma falló', 'access'],
        'auth.reset_requested'            => ['Pidió recuperar su contraseña', 'access'],
        'auth.password_reset'             => ['Cambió su contraseña con el enlace del correo', 'access'],
        'platform.mail_changed'           => ['Cambió el correo de la plataforma', 'platform'],
        'platform.integration_changed'    => ['Cambió una integración de la plataforma', 'platform'],
        'platform.user_created'           => ['Creó una cuenta de la plataforma', 'platform'],
        'platform.user_updated'           => ['Cambió una cuenta de la plataforma', 'platform'],
        'platform.user_password'          => ['Le dio una contraseña temporal a una cuenta de la plataforma', 'platform'],
        'platform.user_invited'           => ['Le envió la invitación a una cuenta de la plataforma', 'platform'],
        'platform.invite_cancelled'       => ['Anuló la invitación de una cuenta de la plataforma', 'platform'],
        'platform.codes_off'             => ['Se apagó el código de la plataforma desde la consola del servidor', 'platform'],
        'tenant.user_security'            => ['Cambió el ingreso de una cuenta de una empresa', 'support'],
        'tenant.user_password'            => ['Le dio una contraseña temporal a una cuenta de una empresa', 'support'],
        'tenant.user_email'               => ['Le cambió el correo a una cuenta de una empresa', 'support'],
        'auth.password_changed'           => ['Cambió su contraseña', 'access'],
        'auth.device_removed'             => ['Quitó un equipo de confianza', 'access'],
        'auth.invite_accepted'            => ['Creó su contraseña con la invitación', 'access'],
        'tenant.user_invited'             => ['Le reenvió la invitación a una cuenta de una empresa', 'support'],
        'support.ticket_created'          => ['Abrió un pedido de ayuda', 'support'],
        'support.ticket_replied'          => ['Respondió un pedido de ayuda', 'support'],
        'support.ticket_updated'          => ['Cambió un pedido de ayuda', 'support'],
        'platform.support_settings_changed' => ['Cambió las reglas de Soporte', 'platform'],
        'platform.job_retried'            => ['Reintentó un trabajo en segundo plano', 'platform'],
        'platform.job_discarded'          => ['Quitó un trabajo en segundo plano', 'platform'],
        'announcement.created'            => ['Publicó un anuncio para las empresas', 'platform'],
        'announcement.updated'            => ['Cambió un anuncio para las empresas', 'platform'],
        'announcement.deleted'            => ['Eliminó un anuncio para las empresas', 'platform'],
        'referral.settings_changed'       => ['Cambió el premio de Recomienda y gana', 'platform'],
        'referral.rewarded'               => ['Recibió el premio por recomendar a otra empresa', 'companies'],
        'plan_coupon.created'             => ['Creó un cupón de planes', 'platform'],
        'plan_coupon.updated'             => ['Cambió un cupón de planes', 'platform'],
        'plan_coupon.deleted'             => ['Eliminó un cupón de planes', 'platform'],
        'plan_coupon.redeemed'            => ['Usó un cupón en su plan', 'companies'],
        'web.settings_changed'            => ['Cambió los ajustes del sitio web', 'platform'],
        'web.rubro_updated'               => ['Cambió la página de un rubro en el sitio', 'platform'],
        'web.rubro_restored'              => ['Volvió a los textos originales de la página de un rubro', 'platform'],
        'web.post_created'                => ['Creó un artículo del blog', 'platform'],
        'web.post_updated'                => ['Cambió un artículo del blog', 'platform'],
        'web.post_published'              => ['Publicó un artículo del blog', 'platform'],
        'web.post_unpublished'            => ['Pasó a borrador un artículo del blog', 'platform'],
        'web.post_deleted'                => ['Eliminó un artículo del blog', 'platform'],
        'web.post_scheduled'              => ['Programó un artículo del blog', 'platform'],
        'web.home_published'              => ['Publicó cambios en la página de inicio', 'platform'],
        'web.home_restored'               => ['Volvió a una versión anterior de la página de inicio', 'platform'],
        'web.demo_page_changed'           => ['Cambió la página de demostración', 'platform'],
        'web.demo_businesses_changed'     => ['Cambió los negocios de ejemplo', 'platform'],
        'platform.microsite_changed'      => ['Cambió qué negocios tienen micrositio', 'platform'],
        'work_photo.created'              => ['Subió una foto de un trabajo', 'look'],
        'work_photo.updated'              => ['Cambió una foto de un trabajo', 'look'],
        'work_photo.deleted'              => ['Eliminó una foto de un trabajo', 'look'],
        'web.lead_created'                => ['Agregó un interesado', 'platform'],
        'blog.post_created'               => ['Creó un artículo del blog', 'marketing'],
        'blog.post_updated'               => ['Cambió un artículo del blog', 'marketing'],
        'blog.post_published'             => ['Publicó un artículo del blog', 'marketing'],
        'blog.post_unpublished'           => ['Pasó a borrador un artículo del blog', 'marketing'],
        'blog.post_deleted'               => ['Eliminó un artículo del blog', 'marketing'],
        'web.lead_stage'                  => ['Movió un interesado de etapa', 'platform'],
        'platform.inbox_categorized'      => ['Cambió la categoría de una conversación de la plataforma', 'platform'],
        'platform.inbox_assigned'         => ['Cambió el responsable de una conversación de la plataforma', 'platform'],
        'platform.inbox_linked'           => ['Unió una conversación de la plataforma a una ficha', 'platform'],
        'platform.inbox_closed'           => ['Cerró una conversación de la plataforma', 'platform'],
        'platform.inbox_reopened'         => ['Volvió a abrir una conversación de la plataforma', 'platform'],
        'platform.inbox_replied'          => ['Respondió desde la bandeja de la plataforma', 'platform'],
        'platform.inbox_noted'            => ['Dejó una nota en una conversación de la plataforma', 'platform'],
        'platform.inbox_to_crm'           => ['Pasó una conversación al CRM', 'platform'],
        'platform.inbox_settings'         => ['Cambió las categorías y el reparto de la bandeja', 'platform'],
        'platform.inbox_switches'         => ['Encendió o apagó la IA o los envíos de la plataforma', 'platform'],
        'platform.campaign_saved'         => ['Guardó una campaña de la plataforma', 'platform'],
        'platform.campaign_sent'          => ['Envió o programó una campaña de la plataforma', 'platform'],
        'platform.campaign_cancelled'     => ['Canceló una campaña de la plataforma', 'platform'],
        'platform.campaign_deleted'       => ['Borró un borrador de campaña de la plataforma', 'platform'],
        'platform.automation_saved'       => ['Guardó una automatización de la plataforma', 'platform'],
        'platform.automation_switched'    => ['Encendió o apagó una automatización de la plataforma', 'platform'],
        'platform.automation_deleted'     => ['Borró una automatización de la plataforma', 'platform'],
        'web.lead_note'                   => ['Anotó algo en un interesado', 'platform'],
        'web.lead_updated'                => ['Cambió los datos de un interesado', 'platform'],
        'web.lead_contacted'              => ['Escribió o llamó a un interesado', 'platform'],
        'web.lead_task'                   => ['Cambió una tarea de un interesado', 'platform'],
        'web.lead_proposal'               => ['Envió una propuesta a un interesado', 'platform'],
        'web.crm_settings'                => ['Cambió los ajustes de Interesados', 'platform'],
    ];

    public const LOOK_SECTIONS = [
        'brand'       => 'marca',
        'landing'     => 'portada',
        'login'       => 'pantalla de ingreso',
        'maintenance' => 'aviso de mantenimiento',
    ];

    private const FIELDS = [
        'name' => 'Nombre', 'slug' => 'Dirección corta', 'status' => 'Estado', 'timezone' => 'Zona horaria',
        'plan_id' => 'Plan', 'business_type_id' => 'Rubro', 'modules_off' => 'Módulos apagados', 'modules' => 'Módulos',
        'owner_email' => 'Correo del dueño', 'invited' => 'Se le envió invitación', 'trabajo' => 'Trabajo', 'trabajos' => 'Trabajos', 'as_user_id' => 'Entró como', 'expires_at' => 'Hasta', 'ends_at' => 'Vence',
        'amount' => 'Monto', 'invoice_id' => 'Pago', 'reason' => 'Motivo', 'paused_days' => 'Días pausada', 'membership' => 'Membresía', 'membership_grace_days' => 'Días de gracia de las membresías', 'installed' => 'Copió el catálogo inicial',
        'parts' => 'Partes aplicadas', 'business_profile' => 'Copia del rubro', 'price_monthly' => 'Precio mensual',
        'price_yearly' => 'Precio anual', 'currency' => 'Moneda', 'description' => 'Descripción', 'code_internal' => 'Código interno',
        'limits' => 'Límites', 'features' => 'Características', 'trial_config' => 'Prueba gratis', 'subscription_config' => 'Suscripción',
        'consumption' => 'Consumo', 'support' => 'Soporte', 'presentation_order' => 'Orden en la portada', 'is_public_catalog' => 'En la portada',
        'font' => 'Letra', 'short_name' => 'Nombre corto', 'color' => 'Color', 'vocabulary' => 'Vocabulario', 'default_rules' => 'Reglas', 'dependents' => 'Dependientes',
        'template' => 'Catálogo inicial', 'is_active' => 'Activo', 'email' => 'Correo', 'logo' => 'Logo', 'firma' => 'Firma',
        'profesional' => 'Profesional', 'archivo' => 'Archivo', 'title' => 'Lista', 'format' => 'Formato', 'rows' => 'Filas',
        'filters' => 'Filtros', 'scope' => 'Qué se descargó', 'limit' => 'Primeras filas', 'columns' => 'Columnas', 'branch' => 'Sede', 'max_users' => 'Usuarios', 'max_professionals' => 'Profesionales',
        'text' => 'Detalle', 'limit_day' => 'Mensajes de WhatsApp por día',
        'host' => 'Servidor', 'port' => 'Puerto', 'security' => 'Seguridad', 'username' => 'Usuario', 'from_address' => 'Correo remitente', 'from_name' => 'Nombre remitente', 'password' => 'Contraseña', 'mfa_mode' => 'Código al entrar', 'locked' => 'Bloqueo',
        'grace_days' => 'Días de gracia', 'plan_primary' => 'Pasarela principal', 'grace_extra_days' => 'Días de prórroga', 'accion' => 'Acción', 'resultado' => 'Resultado', 'tarjeta' => 'Pago con tarjeta','mfa_tenant_admins' => 'Código al entrar para administradores (valor inicial)', 'mfa_platform' => 'Código al entrar para la plataforma', 'payment_provider' => 'Pasarela de pagos', 'payment_mode' => 'Modo de cobro', 'public_key' => 'Public Key', 'secret_key' => 'Access Token', 'webhook_secret' => 'Clave secreta de avisos',
        'pending_plan_id' => 'Plan siguiente', 'pending_billing_cycle' => 'Ciclo siguiente', 'billing_cycle' => 'Ciclo', 'card_status' => 'Tarjeta',
        'client' => 'Quien se atiende (singular)', 'clients' => 'Quienes se atienden (plural)', 'pro' => 'Quien atiende (singular)', 'pros' => 'Quienes atienden (plural)',
        'dependent' => 'Acompañante (singular)', 'dependents_word' => 'Acompañantes (plural)', 'client_gender' => 'Se dice el o la (quien se atiende)', 'pro_gender' => 'Se dice el o la (quien atiende)', 'dependent_gender' => 'Se dice el o la (acompañante)',
        'users' => 'Usuarios', 'branches' => 'Sedes', 'professionals' => 'Profesionales', 'whatsapp_month' => 'Envíos por WhatsApp al mes', 'campaign_emails_platform_month' => 'Correos de campaña incluidos al mes', 'sms_month' => 'SMS al mes', 'appointments_month' => 'Citas al mes',
        'max_branches' => 'Sedes', 'max_appointments_month' => 'Citas al mes', 'suspension_reason' => 'Motivo de la suspensión',
        'consent_required' => 'Entrar solo con permiso de la empresa', 'enabled' => 'Encendido', 'kind' => 'Tipo', 'days' => 'Días', 'percent' => 'Porcentaje',
        'priority' => 'Prioridad', 'assigned_to' => 'Asignado a', 'ticket' => 'Pedido de ayuda',
    ];

    private const VALUES = [
        'active' => 'Activa', 'inactive' => 'Inactiva', 'suspended' => 'Suspendida', 'canceled' => 'Cancelada', 'cancelled' => 'Cancelada',
        'trialing' => 'En prueba', 'past_due' => 'Con pago vencido', 'expired' => 'Vencida', 'draft' => 'Borrador',
        'xlsx' => 'Excel', 'csv' => 'CSV', 'filtered' => 'Todo lo filtrado', 'selected' => 'Solo lo seleccionado',
        'vocabulary' => 'Vocabulario', 'default_rules' => 'Reglas', 'dependents' => 'Dependientes',
    ];

    public static function log(Request $request, string $action, array $options = []): ?AuditEvent
    {
        $actor = array_key_exists('actor', $options) ? $options['actor'] : $request->user();
        $tenant = $options['tenant'] ?? null;
        $tenantId = $tenant instanceof Tenant ? $tenant->id : $tenant;

        if (AuditPrivacy::applies($options['entity_type'] ?? null, $actor)) {
            [$options['before'], $options['after']] = AuditPrivacy::clean($options['before'] ?? null, $options['after'] ?? null);
        }

        $data = [
            'tenant_id'     => $tenantId,
            'actor_user_id' => $actor instanceof User ? $actor->id : null,
            'action'        => $action,
            'entity_type'   => $options['entity_type'] ?? null,
            'entity_id'     => $options['entity_id'] ?? null,
            'ip_address'    => $request->ip(),
            'user_agent'    => mb_substr((string) $request->userAgent(), 0, 500),
            'before_data'   => $options['before'] ?? null,
            'after_data'    => $options['after'] ?? null,
        ];

        $optional = [
            'actor_type'           => $options['actor_type'] ?? self::actorType($actor),
            'actor_customer_id'    => $actor instanceof Customer ? $actor->id : null,
            'actor_name'           => mb_substr($options['actor_name'] ?? self::nameOf($actor) ?? '', 0, 150) ?: null,
            'impersonator_user_id' => array_key_exists('impersonator', $options) ? $options['impersonator'] : self::impersonatorId($request),
            'branch_id'            => $options['branch_id'] ?? ($actor instanceof User ? $actor->branch_id : null),
            'entity_label'         => isset($options['entity_label']) ? mb_substr((string) $options['entity_label'], 0, 200) : null,
        ];

        $data += $optional;

        try {
            $event = DB::transaction(fn () => AuditEvent::create($data));
        } catch (\Throwable $error) {
            report($error);
            return null;
        }

        $platform = ['actor_type' => $options['actor_type'] ?? self::actorType($actor), 'impersonator_user_id' => $optional['impersonator_user_id'], 'platform' => $options['platform'] ?? false];

        if (PlatformLog::belongs($platform)) {
            PlatformLog::record($data + $optional + ['actor_type' => $platform['actor_type'], 'audit_event_id' => $event->id]);
        }

        return $event;
    }

    public static function changed(array $before, array $after): array
    {
        $keys = array_keys(array_filter($after, fn ($value, $key) => !array_key_exists($key, $before) || $before[$key] != $value, ARRAY_FILTER_USE_BOTH));

        return [array_intersect_key($before, array_flip($keys)), array_intersect_key($after, array_flip($keys))];
    }

    public static function actorType(mixed $actor): string
    {
        return match (true) {
            $actor instanceof Customer               => 'customer',
            $actor instanceof User && !$actor->tenant_id => 'platform',
            $actor instanceof User                   => 'staff',
            default                                  => 'system',
        };
    }

    public static function nameOf(mixed $actor): ?string
    {
        if (!$actor instanceof User && !$actor instanceof Customer) {
            return null;
        }

        return trim("{$actor->first_name} {$actor->last_name}") ?: $actor->email;
    }

    public static function impersonatorId(Request $request): ?string
    {
        $token = $request->user()?->currentAccessToken();

        if (!$token instanceof PersonalAccessToken) {
            return null;
        }

        $prefix = \App\Http\Controllers\Api\ImpersonationController::TOKEN_PREFIX;

        return str_starts_with((string) $token->name, $prefix) ? substr($token->name, strlen($prefix)) : null;
    }

    public static function describe(string $action): array
    {
        $catalog = self::ACTIONS + PlatformLog::ACTIONS + AuditActions\MoneyActions::ACTIONS + AuditActions\AdminActions::ACTIONS + AuditActions\AgendaActions::ACTIONS + AuditActions\CatalogActions::ACTIONS + AuditActions\CustomerActions::ACTIONS + AuditActions\SubscriptionActions::ACTIONS;

        if (isset($catalog[$action])) {
            return $catalog[$action];
        }

        if (preg_match('/^platform\.look_([a-z]+)_(changed|reset)$/', $action, $match)) {
            $section = self::LOOK_SECTIONS[$match[1]] ?? $match[1];
            return [$match[2] === 'reset' ? "Restableció la {$section} de la plataforma" : "Cambió la {$section} de la plataforma", 'platform'];
        }

        return [Str::ucfirst(str_replace(['.', '_'], ' ', $action)), 'other'];
    }

    public static function device(?string $agent): ?string
    {
        if (!$agent) {
            return null;
        }

        $browser = match (true) {
            str_contains($agent, 'Edg/')     => 'Edge',
            str_contains($agent, 'OPR/')     => 'Opera',
            str_contains($agent, 'Chrome/')  => 'Chrome',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Safari/')  => 'Safari',
            default                          => null,
        };

        $system = match (true) {
            str_contains($agent, 'Android')                                   => 'Android',
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad')      => 'iPhone o iPad',
            str_contains($agent, 'Windows')                                   => 'Windows',
            str_contains($agent, 'Mac OS')                                    => 'Mac',
            str_contains($agent, 'Linux')                                     => 'Linux',
            default                                                           => null,
        };

        if (!$browser && !$system) {
            return 'Otro programa';
        }

        return trim(($browser ?? 'Navegador') . ($system ? " en {$system}" : ''));
    }

    public static function present(iterable $events): array
    {
        $events = collect($events);
        $userIds = $events->flatMap(fn ($e) => [$e->actor_user_id, $e->impersonator_user_id ?? null, $e->after_data['as_user_id'] ?? null, $e->entity_type === 'user' ? $e->entity_id : null])->filter()->unique()->values();
        $roles = \Illuminate\Support\Facades\DB::table('roles')->whereIn('id', $events->where('entity_type', 'role')->pluck('entity_id')->filter()->unique())->pluck('name', 'id');
        $users = User::whereIn('id', $userIds)->get(['id', 'first_name', 'last_name', 'email', 'tenant_id'])->keyBy('id');
        $tenants = Tenant::whereIn('id', $events->pluck('tenant_id')->filter()->unique())->pluck('name', 'id');
        $lookups = self::lookups();

        return $events->map(function ($event) use ($users, $tenants, $lookups, $roles) {
            [$label, $area] = self::describe($event->action);
            $actor = $event->actor_user_id ? $users->get($event->actor_user_id) : null;
            $impersonator = ($event->impersonator_user_id ?? null) ? $users->get($event->impersonator_user_id) : null;
            $type = $event->actor_type ?? ($actor ? self::actorType($actor) : 'system');

            return [
                'id'           => $event->id,
                'at'           => Carbon::parse($event->created_at)->toIso8601String(),
                'action'       => $event->action,
                'label'        => $label,
                'area'         => $area,
                'area_label'   => self::AREAS[$area],
                'actor'        => [
                    'id'   => $actor?->id ?? ($event->actor_customer_id ?? null),
                    'name' => ($actor ? self::nameOf($actor) : null) ?? ($event->actor_name ?? null) ?? ($type === 'system' ? 'El sistema' : 'Cuenta eliminada'),
                    'type' => $type,
                ],
                'impersonator' => $impersonator ? ['id' => $impersonator->id, 'name' => self::nameOf($impersonator)] : null,
                'tenant'       => $event->tenant_id ? ['id' => $event->tenant_id, 'name' => $tenants[$event->tenant_id] ?? 'Empresa eliminada'] : null,
                'entity_label' => ($event->entity_label ?? null) ?? self::entityLabel($event, $tenants, $users, $roles),
                'ip'           => $event->ip_address,
                'device'       => self::device($event->user_agent),
                'changes'      => self::changes($event->before_data, $event->after_data, $lookups + ['users' => $users]),
            ];
        })->values()->all();
    }

    private static function entityLabel($event, $tenants, $users, $roles): ?string
    {
        if ($event->entity_type === 'tenant' && $event->entity_id) {
            return $tenants[$event->entity_id] ?? null;
        }

        if ($event->entity_type === 'user' && $event->entity_id && !str_starts_with($event->action, 'auth.')) {
            return ($user = $users->get($event->entity_id)) ? self::nameOf($user) : null;
        }

        if ($event->entity_type === 'role' && $event->entity_id) {
            return isset($roles[$event->entity_id]) ? "Rol {$roles[$event->entity_id]}" : null;
        }

        return null;
    }

    private static function lookups(): array
    {
        return [
            'plans'   => SaaSPlan::pluck('name', 'id'),
            'types'   => BusinessType::pluck('name', 'id'),
            'modules' => SaasModule::pluck('name', 'key'),
        ];
    }

    public static function changes(?array $before, ?array $after, ?array $lookups = null): array
    {
        $lookups ??= self::lookups() + ['users' => collect()];
        $before = self::flatten($before ?? []);
        $after = self::flatten($after ?? []);
        $rows = [];

        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $from = array_key_exists($key, $before) ? self::format($key, $before[$key], $lookups) : null;
            $to = array_key_exists($key, $after) ? self::format($key, $after[$key], $lookups) : null;

            if ($from === $to) {
                continue;
            }

            $rows[] = ['field' => self::fieldLabel($key), 'from' => $from, 'to' => $to];
        }

        return $rows;
    }

    private static function flatten(array $data, string $prefix = '', int $depth = 0): array
    {
        $flat = [];

        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            $isMap = is_array($value) && $value !== [] && !array_is_list($value);

            if ($isMap && $depth < 1 && !in_array($key, ['business_profile', 'template'], true)) {
                $flat += self::flatten($value, $path, $depth + 1);
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    private static function fieldLabel(string $path): string
    {
        $parts = explode('.', $path);
        $fields = self::FIELDS + AuditActions\MoneyActions::FIELDS + AuditActions\AdminActions::FIELDS + AuditActions\AgendaActions::FIELDS + AuditActions\CatalogActions::FIELDS + AuditActions\CustomerActions::FIELDS + AuditActions\SubscriptionActions::FIELDS;
        $labels = array_map(fn ($part) => $fields[$part] ?? Str::ucfirst(str_replace('_', ' ', $part)), $parts);

        return implode(' · ', $labels);
    }

    private static function format(string $path, mixed $value, array $lookups): ?string
    {
        $key = Str::afterLast($path, '.');

        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'Sí' : 'No';
        }

        if ($key === 'plan_id') {
            return $lookups['plans'][$value] ?? 'Plan eliminado';
        }

        if ($key === 'business_type_id') {
            return $lookups['types'][$value] ?? 'Rubro eliminado';
        }

        if ($key === 'as_user_id') {
            return ($user = $lookups['users']->get($value)) ? self::nameOf($user) : 'Cuenta eliminada';
        }

        if (in_array($key, ['modules_off', 'modules'], true) && is_array($value)) {
            return $value === [] ? 'Ninguno' : implode(', ', array_map(fn ($module) => $lookups['modules'][$module] ?? $module, $value));
        }

        if (in_array($key, ['business_profile', 'template'], true)) {
            return 'Actualizada';
        }

        if (is_array($value)) {
            if ($value === []) {
                return 'Ninguno';
            }

            return array_is_list($value) && collect($value)->every(fn ($item) => is_scalar($item))
                ? implode(', ', array_map(fn ($item) => self::VALUES[$item] ?? (string) $item, $value))
                : 'Cambió';
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}.*)?$/', $value)) {
            try {
                $date = Carbon::parse($value)->timezone('America/Lima');
                return str_contains($value, ':') ? $date->format('d/m/Y H:i') : $date->format('d/m/Y');
            } catch (\Throwable) {
                return $value;
            }
        }

        return self::VALUES[$value] ?? (string) $value;
    }
}
