<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MODULES = [
        'agenda'       => ['Agenda y citas', true, 1, NULL, NULL, 0, '', ''],
        'crm'          => ['Clientes', true, 2, NULL, NULL, 0, '', ''],
        'booking'      => ['Reserva online y portal', false, 3, 'agenda', 'Agenda', 1, 'Sus clientes reservan, cambian o cancelan sus citas desde internet, sin llamar', 'Los clientes ya no podrán reservar por internet ni entrar al portal; las citas que ya reservaron siguen en la agenda.'],
        'walkin'       => ['Cola sin cita', false, 4, 'agenda', 'Agenda', 1, 'Atender por orden de llegada a quien viene sin reservar, como en una barbería', 'Se deja de atender por orden de llegada; los turnos de hoy que sigan en espera ya no se verán.'],
        'classes'      => ['Clases', false, 5, 'agenda', 'Agenda', 1, 'Sesiones grupales con cupos, como yoga o pilates', 'Las clases y sus cupos dejan de verse; los inscritos no podrán ver ni reservar clases.'],
        'quotes'       => ['Presupuestos', false, 6, 'care', 'Atención', 2, 'Preparar presupuestos para que el cliente los apruebe antes de atenderse', 'Ya no se podrán preparar presupuestos ni planes de tratamiento; los que están por aprobar quedan guardados sin verse.'],
        'records'      => ['Fichas de atención', false, 7, 'care', 'Atención', 2, 'Llenar la ficha de cada atención y ver la historia del cliente', 'Las fichas de atención y la historia de cada cliente dejan de verse.'],
        'resources'    => ['Salas y equipos', false, 8, 'catalog', 'Equipo y catálogo', 3, 'Registrar consultorios, cabinas y equipos de cada sede', 'Las salas y equipos dejan de usarse al agendar, así que dos citas podrían caer en la misma sala.'],
        'pos'          => ['Punto de venta y caja', false, 9, 'sales', 'Ventas', 4, 'Cobrar citas, servicios y paquetes, abrir y cerrar caja, y usar cupones. Para vender productos hace falta Inventario', 'Ya no se podrá cobrar ni abrir caja; las ventas hechas quedan guardadas sin verse.'],
        'invoicing'    => ['Facturación electrónica', false, 10, 'sales', 'Ventas', 4, 'Emitir boletas y facturas en cada venta', 'Las ventas ya no emitirán boletas ni facturas electrónicas.'],
        'commissions'  => ['Comisiones', false, 11, 'sales', 'Ventas', 4, 'Calcular lo que gana cada profesional por sus atenciones o ventas', 'Deja de calcularse lo que gana cada profesional por sus atenciones.'],
        'inventory'    => ['Inventario', false, 12, 'inventory', 'Inventario', 5, 'Registrar y vender productos, y llevar su stock por sede, con kárdex, compras a proveedores y traslados entre sedes', 'Ya no se podrán vender productos ni controlar su stock.'],
        'memberships'  => ['Membresías', false, 13, 'loyalty', 'Fidelización', 6, 'Cobrar un pago mensual que da beneficios al cliente', 'Ya no se podrán vender membresías; los clientes con una membresía activa dejarán de ver sus beneficios.'],
        'packages'     => ['Paquetes', false, 14, 'loyalty', 'Fidelización', 6, 'Vender varias sesiones juntas, por ejemplo 10 sesiones de fisioterapia, y descontar cada visita', 'Ya no se podrán vender paquetes; los clientes con sesiones pendientes no las podrán usar ni ver.'],
        'loyalty'      => ['Puntos y gift cards', false, 15, 'loyalty', 'Fidelización', 6, 'Premiar con puntos a los clientes que vuelven y vender tarjetas de regalo', 'Los clientes dejan de sumar y canjear puntos, y no se podrán usar las gift cards vendidas.'],
        'marketing'    => ['Campañas', false, 16, 'marketing', 'Marketing', 7, 'Enviar correos de promoción a un grupo de clientes', 'Las campañas programadas no se enviarán.'],
        'automations'  => ['Automatizaciones', false, 17, 'marketing', 'Marketing', 7, 'Mensajes que salen solos, por ejemplo en el cumpleaños o cuando un cliente deja de venir', 'Los mensajes automáticos (cumpleaños, recordatorios de volver, etc.) dejan de enviarse.'],
        'surveys'      => ['Encuestas y reseñas', false, 21, 'marketing', 'Marketing', 7, 'Preguntar al cliente cómo le fue después de cada atención y mostrar las mejores reseñas', 'Ya no se enviarán encuestas después de la atención.'],
        'ai_assistant' => ['Recepcionista con IA', false, 22, 'marketing', 'Marketing', 7, 'Contesta por WhatsApp, agenda, confirma y reprograma citas sola, y pasa a una persona cuando hace falta', 'La recepcionista con IA deja de responder a los clientes.'],
        'blog'         => ['Blog', false, 23, 'marketing', 'Marketing', 7, 'Escribir consejos y novedades que cualquiera puede leer en tu página de reservas', 'El blog deja de verse en tu página de reservas; lo escrito queda guardado.'],
        'multi_branch' => ['Multisede', false, 18, 'company', 'Tu empresa', 8, 'Atender en más de una sede', 'Solo se podrá trabajar con una sede.'],
        'reports_adv'  => ['Analítica avanzada', false, 19, 'platform', 'Plataforma', 9, 'Reportes más detallados para comparar sedes, profesionales y servicios', 'Los reportes de analítica avanzada dejan de verse.'],
        'api'          => ['API y webhooks', false, 20, 'platform', 'Plataforma', 9, 'Conectar otros sistemas de la empresa, como su web o su contabilidad', 'Los sistemas conectados por la API y los webhooks dejan de recibir datos.'],
    ];

    public function up(): void
    {
        if (!Schema::hasTable('saas_modules')) {
            return;
        }

        Schema::table('saas_modules', function (Blueprint $table) {
            foreach (['group_key' => 50, 'group_title' => 80] as $column => $length) {
                if (!Schema::hasColumn('saas_modules', $column)) {
                    $table->string($column, $length)->nullable();
                }
            }
            if (!Schema::hasColumn('saas_modules', 'group_sort')) {
                $table->integer('group_sort')->default(0);
            }
            foreach (['hint', 'off_effect'] as $column) {
                if (!Schema::hasColumn('saas_modules', $column)) {
                    $table->text($column)->nullable();
                }
            }
        });

        foreach (self::MODULES as $key => [$name, $core, $order, $groupKey, $groupTitle, $groupSort, $hint, $off]) {
            $values = [
                'group_key'   => $groupKey,
                'group_title' => $groupTitle,
                'group_sort'  => $groupSort,
                'hint'        => $hint ?: null,
                'off_effect'  => $off ?: null,
            ];

            if (DB::table('saas_modules')->where('key', $key)->exists()) {
                DB::table('saas_modules')->where('key', $key)->update($values);
            } else {
                DB::table('saas_modules')->insert($values + ['key' => $key, 'name' => $name, 'is_core' => $core, 'sort_order' => $order]);
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('saas_modules')) {
            return;
        }

        Schema::table('saas_modules', function (Blueprint $table) {
            foreach (['group_key', 'group_title', 'group_sort', 'hint', 'off_effect'] as $column) {
                if (Schema::hasColumn('saas_modules', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
