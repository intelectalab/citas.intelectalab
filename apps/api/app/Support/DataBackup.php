<?php

namespace App\Support;

use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DataBackup
{
    public const LIMIT = 50000;

    public static function sheets(Tenant $tenant): array
    {
        $zone = $tenant->zone();
        $when = fn ($value) => $value ? Carbon::parse($value)->setTimezone($zone)->format('Y-m-d H:i') : null;
        $day = fn ($value) => $value ? Carbon::parse($value)->format('Y-m-d') : null;
        $sheets = [];

        $sheets[] = self::sheet('Clientes', ['Código', 'Nombres', 'Apellidos', 'Documento', 'Correo', 'Celular', 'Nacimiento', 'Dirección', 'Distrito', 'Registrado'],
            DB::table('customers')->where('tenant_id', $tenant->id)->orderBy('created_at')->limit(self::LIMIT)->get()
                ->map(fn ($c) => [$c->code, $c->first_name, $c->last_name, $c->document_number, $c->email, $c->phone, $day($c->birth_date), $c->address, $c->district, $when($c->created_at)]));

        $sheets[] = self::sheet('Citas', ['Código', 'Inicio', 'Fin', 'Estado', 'Cliente', 'Servicio', 'Profesional', 'Sede', 'Precio', 'Origen', 'Notas'],
            DB::table('appointments as a')
                ->leftJoin('customers as c', 'c.id', '=', 'a.customer_id')
                ->leftJoin('services as s', 's.id', '=', 'a.service_id')
                ->leftJoin('professionals as p', 'p.id', '=', 'a.professional_id')
                ->leftJoin('branches as b', 'b.id', '=', 'a.branch_id')
                ->where('a.tenant_id', $tenant->id)->orderBy('a.starts_at')->limit(self::LIMIT)
                ->get(['a.code', 'a.starts_at', 'a.ends_at', 'a.status', 'c.first_name', 'c.last_name', 's.name as service', 'p.display_name as pro', 'b.name as branch', 'a.price', 'a.source', 'a.notes'])
                ->map(fn ($a) => [$a->code, $when($a->starts_at), $when($a->ends_at), AppointmentFlow::name($tenant, $a->status), trim("{$a->first_name} {$a->last_name}"), $a->service, $a->pro, $a->branch, self::num($a->price), $a->source, $a->notes]), ['Precio']);

        if (Schema::hasTable('sales')) {
            $sheets[] = self::sheet('Ventas', ['Código', 'Fecha', 'Estado', 'Cliente', 'Sede', 'Total', 'Descuento', 'Pagado', 'Saldo', 'Moneda'],
                DB::table('sales as v')
                    ->leftJoin('customers as c', 'c.id', '=', 'v.customer_id')
                    ->leftJoin('branches as b', 'b.id', '=', 'v.branch_id')
                    ->where('v.tenant_id', $tenant->id)->orderBy('v.created_at')->limit(self::LIMIT)
                    ->get(['v.code', 'v.created_at', 'v.status', 'c.first_name', 'c.last_name', 'b.name as branch', 'v.total', 'v.discount', 'v.paid', 'v.balance', 'v.currency'])
                    ->map(fn ($v) => [$v->code, $when($v->created_at), Sales::STATUS_LABELS[$v->status] ?? $v->status, trim("{$v->first_name} {$v->last_name}"), $v->branch, self::num($v->total), self::num($v->discount), self::num($v->paid), self::num($v->balance), $v->currency]), ['Total', 'Descuento', 'Pagado', 'Saldo']);

            $sheets[] = self::sheet('Pagos', ['Fecha', 'Venta', 'Medio', 'Monto', 'Referencia', 'Estado', 'Sede'],
                DB::table('payments as p')
                    ->leftJoin('sales as v', 'v.id', '=', 'p.sale_id')
                    ->leftJoin('branches as b', 'b.id', '=', 'p.branch_id')
                    ->where('p.tenant_id', $tenant->id)->orderBy('p.created_at')->limit(self::LIMIT)
                    ->get(['p.created_at', 'v.code', 'p.method', 'p.amount', 'p.external_reference', 'p.status', 'b.name as branch'])
                    ->map(fn ($p) => [$when($p->created_at), $p->code, Sales::METHODS[$p->method] ?? Sales::OTHER_METHODS[$p->method] ?? $p->method, self::num($p->amount), $p->external_reference, $p->status, $p->branch]), ['Monto']);
        }

        if (Schema::hasTable('invoices')) {
            $docTypes = ['ticket' => 'Ticket', 'boleta' => 'Boleta', 'factura' => 'Factura', 'nota_credito' => 'Nota de crédito'];
            $sunat = ['pending' => 'Por enviar', 'accepted' => 'Aceptado', 'rejected' => 'Rechazado', 'not_applicable' => 'No aplica'];
            $sheets[] = self::sheet('Comprobantes', ['Tipo', 'Número', 'Fecha', 'Venta', 'Cliente', 'Documento del cliente', 'Base', 'IGV', 'Total', 'Moneda', 'Estado', 'SUNAT'],
                DB::table('invoices as i')->leftJoin('sales as v', 'v.id', '=', 'i.sale_id')
                    ->where('i.tenant_id', $tenant->id)->orderBy('i.issued_at')->limit(self::LIMIT)
                    ->get(['i.doc_type', 'i.serie', 'i.number', 'i.issued_at', 'v.code', 'i.customer_name', 'i.customer_doc_number', 'i.taxable', 'i.tax', 'i.total', 'i.currency', 'i.status', 'i.sunat_status'])
                    ->map(fn ($i) => [$docTypes[$i->doc_type] ?? $i->doc_type, $i->serie . '-' . str_pad((string) $i->number, 8, '0', STR_PAD_LEFT), $when($i->issued_at), $i->code, $i->customer_name, $i->customer_doc_number, self::num($i->taxable), self::num($i->tax), self::num($i->total), $i->currency, $i->status === 'voided' ? 'Anulado' : 'Emitido', $sunat[$i->sunat_status] ?? $i->sunat_status]), ['Base', 'IGV', 'Total']);
        }

        $sheets[] = self::sheet('Servicios', ['Nombre', 'Duración (min)', 'Precio', 'Descripción'],
            DB::table('services')->where('tenant_id', $tenant->id)->orderBy('name')->limit(self::LIMIT)->get()
                ->map(fn ($s) => [$s->name, (int) ($s->duration_minutes ?? 0), self::num($s->price), $s->description ?? null]), ['Precio']);

        $sheets[] = self::sheet('Profesionales', ['Nombre', 'Documento', 'Celular', 'Colegiatura', 'Correo'],
            DB::table('professionals as p')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
                ->where('p.tenant_id', $tenant->id)->orderBy('p.display_name')->limit(self::LIMIT)
                ->get(['p.display_name', 'p.document_number', 'p.phone', 'p.license_number', 'u.email'])
                ->map(fn ($p) => [$p->display_name, $p->document_number, $p->phone, $p->license_number, $p->email]));

        if (Schema::hasTable('products')) {
            $sheets[] = self::sheet('Productos', ['Nombre', 'Código', 'Precio'],
                DB::table('products')->where('tenant_id', $tenant->id)->whereNull('deleted_at')->orderBy('name')->limit(self::LIMIT)->get()
                    ->map(fn ($p) => [$p->name, $p->sku ?? null, self::num($p->price)]), ['Precio']);
        }

        if (Schema::hasTable('care_records')) {
            $sheets[] = self::sheet('Fichas firmadas', ['Firmada', 'Código del cliente', 'Cliente', 'Dependiente', 'Ficha', 'Profesional', 'Cita', 'Privada', 'Contenido', 'Notas agregadas'],
                \App\Platform\AllTenants::query(\App\Models\CareRecord::class, fn ($q) => $q->where('tenant_id', $tenant->id)->where('status', \App\Models\CareRecord::SIGNED)
                    ->with(['customer', 'dependent', 'professional', 'appointment', 'addenda'])->orderBy('signed_at')->limit(self::LIMIT)->get())
                    ->map(fn (\App\Models\CareRecord $r) => [
                        $when($r->signed_at), $r->customer instanceof \App\Models\Customer ? $r->customer->code : null, $r->customer ? Person::name($r->customer) : null, $r->dependent instanceof \App\Models\CustomerDependent ? $r->dependent->name : null, $r->template_name,
                        $r->professional instanceof \App\Models\Professional ? $r->professional->display_name : null, $r->appointment instanceof \App\Models\Appointment ? $r->appointment->code : null, $r->is_private ? 'Sí' : 'No',
                        RecordFields::asText((array) ($r->template_snapshot ?? []), (array) ($r->data ?? [])),
                        $r->addenda->map(fn ($note) => $note instanceof \App\Models\CareRecordAddendum ? $when($note->created_at) . ' · ' . $note->note : null)->filter()->implode("\n") ?: null,
                    ]));
        }

        return $sheets;
    }

    private static function num($value): ?float
    {
        return $value === null ? null : round((float) $value, 2);
    }

    private static function sheet(string $name, array $headers, $rows, array $money = []): array
    {
        return [
            'sheet'   => $name,
            'columns' => array_map(fn ($header) => ['header' => $header, 'money' => in_array($header, $money, true)], $headers),
            'rows'    => collect($rows)->values()->all(),
        ];
    }
}
