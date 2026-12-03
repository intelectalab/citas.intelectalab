<?php

use App\Support\Access;
use App\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BEFORE = [
        'manager' => ['agenda.view', 'agenda.create', 'agenda.edit', 'agenda.confirm', 'agenda.checkin', 'agenda.start', 'agenda.complete', 'agenda.noshow', 'agenda.cancel', 'agenda.override', 'walkin.view', 'walkin.create', 'walkin.edit', 'classes.view', 'classes.create', 'classes.edit', 'classes.cancel', 'waitlist.view', 'waitlist.create', 'waitlist.edit', 'recalls.view', 'recalls.create', 'recalls.edit', 'blocks.view', 'blocks.create', 'blocks.edit', 'blocks.delete', 'holidays.view', 'holidays.create', 'holidays.edit', 'holidays.delete', 'attention.view', 'customers.view', 'customers.create', 'customers.edit', 'customers.delete', 'customers.forgive', 'customers.notes', 'customers.import', 'customers.export', 'records.view', 'records.all', 'record_templates.create', 'record_templates.edit', 'record_templates.delete', 'services.view', 'services.create', 'services.edit', 'services.delete', 'professionals.view', 'professionals.create', 'professionals.edit', 'professionals.delete', 'schedules.view', 'schedules.edit', 'rooms.view', 'rooms.create', 'rooms.edit', 'rooms.delete', 'quotes.view', 'quotes.create', 'quotes.edit', 'quotes.delete', 'pos.view', 'pos.create', 'pos.edit', 'pos.discount', 'products.view', 'products.create', 'products.edit', 'products.delete', 'inventory.view', 'inventory.create', 'inventory.edit', 'inventory.delete', 'sales.view', 'sales.create', 'sales.delete', 'sales.approve', 'payments.view', 'payments.review', 'cash.view', 'cash.create', 'cash.edit', 'cash.others', 'cash.approve', 'coupons.view', 'coupons.create', 'coupons.edit', 'coupons.delete', 'packages.view', 'packages.create', 'packages.edit', 'packages.delete', 'packages.use', 'memberships.view', 'memberships.create', 'memberships.edit', 'memberships.delete', 'loyalty.view', 'loyalty.create', 'loyalty.edit', 'loyalty.delete', 'messages.view', 'messages.create', 'messages.edit', 'messages.reply', 'campaigns.view', 'campaigns.create', 'campaigns.edit', 'automations.view', 'surveys.view', 'surveys.edit', 'reports.view', 'reports.money', 'commissions.view', 'commissions.approve', 'branches.view', 'complaints.view', 'users.view', 'users.create', 'users.edit', 'data.export'],
        'reception' => ['agenda.view', 'agenda.create', 'agenda.edit', 'agenda.confirm', 'agenda.checkin', 'agenda.start', 'agenda.complete', 'agenda.noshow', 'agenda.cancel', 'walkin.view', 'walkin.create', 'walkin.edit', 'classes.view', 'classes.create', 'classes.edit', 'classes.cancel', 'waitlist.view', 'waitlist.create', 'waitlist.edit', 'recalls.view', 'recalls.create', 'recalls.edit', 'blocks.view', 'holidays.view', 'customers.view', 'customers.create', 'customers.edit', 'services.view', 'professionals.view', 'schedules.view', 'rooms.view', 'quotes.view', 'quotes.create', 'quotes.edit', 'pos.view', 'pos.create', 'pos.edit', 'products.view', 'inventory.view', 'inventory.create', 'sales.view', 'sales.create', 'payments.view', 'cash.view', 'cash.edit', 'coupons.view', 'packages.view', 'packages.use', 'memberships.view', 'loyalty.view', 'loyalty.create', 'loyalty.edit', 'messages.view', 'messages.create', 'messages.edit', 'messages.reply', 'surveys.view'],
        'cashier' => ['agenda.view', 'customers.view', 'quotes.view', 'pos.view', 'pos.create', 'pos.edit', 'products.view', 'sales.view', 'sales.create', 'payments.view', 'payments.review', 'cash.view', 'cash.edit', 'coupons.view', 'packages.view', 'memberships.view', 'loyalty.view', 'loyalty.create', 'messages.view'],
        'professional' => ['agenda.view', 'agenda.create', 'agenda.edit', 'agenda.confirm', 'agenda.checkin', 'agenda.start', 'agenda.complete', 'agenda.noshow', 'agenda.cancel', 'walkin.view', 'walkin.create', 'walkin.edit', 'classes.view', 'classes.create', 'classes.edit', 'classes.cancel', 'waitlist.view', 'waitlist.create', 'waitlist.edit', 'recalls.view', 'recalls.create', 'recalls.edit', 'blocks.view', 'blocks.create', 'blocks.edit', 'blocks.delete', 'holidays.view', 'attention.view', 'customers.view', 'customers.create', 'customers.edit', 'records.view', 'records.edit', 'services.view', 'rooms.view', 'quotes.view', 'quotes.create', 'quotes.edit', 'sales.create', 'reports.own', 'commissions.view'],
        'marketing' => ['customers.view', 'customers.edit', 'customers.export', 'services.view', 'loyalty.view', 'memberships.view', 'packages.view', 'coupons.view', 'coupons.create', 'coupons.edit', 'coupons.delete', 'campaigns.view', 'campaigns.create', 'campaigns.edit', 'messages.view', 'messages.create', 'messages.edit', 'automations.view', 'automations.edit', 'surveys.view', 'surveys.edit', 'reports.view', 'data.export'],
        'warehouse' => ['services.view', 'products.view', 'products.create', 'products.edit', 'products.delete', 'inventory.view', 'inventory.create', 'inventory.edit', 'inventory.delete', 'reports.view', 'data.export'],
    ];

    private const DESCRIPTIONS_BEFORE = [
        'manager'      => 'Lleva el día a día de una sede: agenda, equipo, ventas, caja y su personal.',
        'reception'    => 'Agenda, recibe y cobra a quien llega. No elimina ni devuelve dinero.',
        'cashier'      => 'Cobra y lleva la caja. Ve la agenda y los clientes sin cambiarlos.',
        'professional' => 'Atiende sus propias citas y llena sus fichas. Solo ve lo suyo.',
        'marketing'    => 'Campañas, mensajes, cupones, encuestas y automatizaciones. Ve a los clientes y los reportes sin tocar la caja.',
        'warehouse'    => 'Lleva los productos y el stock: compras, traslados, conteos y ajustes. No ve la agenda ni la caja.',
    ];

    public function up(): void
    {
        $this->apply(fn (string $slug) => self::BEFORE[$slug], fn (string $slug) => Access::factoryPermissions($slug), fn (string $slug) => Access::FACTORY[$slug]['description']);
    }

    public function down(): void
    {
        $this->apply(fn (string $slug) => Access::factoryPermissions($slug), fn (string $slug) => self::BEFORE[$slug], fn (string $slug) => self::DESCRIPTIONS_BEFORE[$slug]);
    }

    private function apply(callable $from, callable $to, callable $description): void
    {
        if (!Access::ready()) {
            return;
        }

        Rls::bypass(function () use ($from, $to, $description) {
            $ids = Access::permissionIds();

            foreach (array_keys(self::BEFORE) as $slug) {
                $remove = array_values(array_diff($from($slug), $to($slug)));
                $add = array_values(array_intersect(array_diff($to($slug), $from($slug)), array_keys($ids)));

                $roles = DB::table('roles')->where('slug', $slug)->where('is_system', true)->whereNotNull('permissions_seeded_at')->pluck('id');

                foreach ($roles as $roleId) {
                    if ($remove) {
                        DB::table('role_permissions')->where('role_id', $roleId)
                            ->whereIn('permission_id', array_values(array_intersect_key($ids, array_flip($remove))))
                            ->delete();
                    }

                    if ($add) {
                        DB::table('role_permissions')->insertOrIgnore(
                            array_map(fn ($name) => ['role_id' => $roleId, 'permission_id' => $ids[$name]], $add),
                        );
                    }
                }

                DB::table('roles')->whereIn('id', $roles)->update(['description' => $description($slug)]);
            }
        });
    }
};
