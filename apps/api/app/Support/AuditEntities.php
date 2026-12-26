<?php

namespace App\Support;

class AuditEntities
{
    public const LABELS = [
        'addon'                 => 'Complementos del plan',
        'announcement'          => 'Anuncios',
        'appointment'           => 'Citas',
        'automation'            => 'Automatizaciones',
        'availability_block'    => 'Bloqueos de horario',
        'branch'                => 'Sedes',
        'business_type'         => 'Rubros',
        'campaign'              => 'Campañas',
        'care_record'           => 'Fichas',
        'cash_register'         => 'Cajas',
        'cash_session'          => 'Turnos de caja',
        'class_session'         => 'Clases',
        'commission'            => 'Comisiones',
        'commission_rule'       => 'Reglas de comisión',
        'complaint'             => 'Libro de Reclamaciones',
        'coupon'                => 'Cupones',
        'customer'              => 'Clientes',
        'customer_dependent'    => 'Dependientes',
        'customer_package'      => 'Paquetes vendidos',
        'customer_tag'          => 'Etiquetas de clientes',
        'data_export'           => 'Descargas de datos',
        'gift_card'             => 'Gift cards',
        'help_article'          => 'Autoayuda',
        'holiday'               => 'Feriados',
        'invoice'               => 'Comprobantes',
        'membership'            => 'Membresías',
        'membership_plan'       => 'Planes de membresía',
        'message'               => 'Mensajes',
        'off_peak_price'        => 'Precio en horas vacías',
        'package'               => 'Paquetes',
        'package_plan'          => 'Planes de paquete',
        'payment_link'          => 'Links de pago',
        'payment_qr'            => 'QR de pago',
        'payment_voucher'       => 'Comprobantes de pago',
        'plan'                  => 'Planes',
        'plan_coupon'           => 'Cupones de planes',
        'platform_integration'  => 'Integraciones de la plataforma',
        'product'               => 'Productos',
        'professional'          => 'Profesionales',
        'purchase_order'        => 'Órdenes de compra',
        'quote'                 => 'Presupuestos',
        'recall'                => 'Controles',
        'record_template'       => 'Plantillas de ficha',
        'role'                  => 'Roles',
        'room'                  => 'Salas',
        'room_block'            => 'Bloqueos de sala',
        'sale'                  => 'Ventas',
        'service'               => 'Servicios',
        'service_category'      => 'Categorías de servicio',
        'settings'              => 'Configuración',
        'specialty'             => 'Especialidades',
        'status'                => 'Fases de la cita',
        'subscription'          => 'Suscripción',
        'subscription_invoice'  => 'Cobros del plan',
        'supplier'              => 'Proveedores',
        'support_ticket'        => 'Pedidos de ayuda',
        'survey'                => 'Encuestas',
        'tenant'                => 'Empresa',
        'tenant_settings'       => 'Configuración',
        'transfer'              => 'Transferencias',
        'user'                  => 'Cuentas del equipo',
        'wallet'                => 'Saldo para correos',
        'message_rate'          => 'Tarifas de mensajes',
        'waitlist'              => 'Lista de espera',
        'waitlist_entry'        => 'Lista de espera',
        'walkin'                => 'Cola sin cita',
        'walkin_entry'          => 'Cola sin cita',
        'web_lead'              => 'Interesados',
        'web_post'              => 'Blog',
        'blog_post'             => 'Blog',
        'whatsapp_conversation' => 'Conversaciones de WhatsApp',
    ];

    public static function label(?string $type): string
    {
        if (!$type) {
            return 'Sin registro asociado';
        }

        return self::LABELS[$type] ?? ucfirst(str_replace('_', ' ', $type));
    }
}
