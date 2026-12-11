<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Status;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DataMigration
{
    public const MAX_ROWS = 3000;

    public const NOT_READY = 'Falta actualizar la base de datos para migrar datos: ejecuta php artisan migrate.';

    public const KINDS = [
        'services'      => 'Servicios',
        'professionals' => 'Profesionales',
        'appointments'  => 'Citas',
        'balances'      => 'Saldos y puntos',
    ];

    public const COLUMNS = [
        'services' => [
            'external'    => ['label' => 'Código anterior', 'example' => 'S-15', 'aliases' => ['codigo anterior', 'codigo', 'id anterior']],
            'name'        => ['label' => 'Nombre', 'required' => true, 'example' => 'Limpieza facial', 'aliases' => ['nombre', 'servicio', 'nombre del servicio']],
            'duration'    => ['label' => 'Duración (minutos)', 'required' => true, 'example' => '45', 'aliases' => ['duracion', 'duracion minutos', 'minutos', 'duracion (minutos)']],
            'price'       => ['label' => 'Precio', 'required' => true, 'example' => '80.00', 'aliases' => ['precio', 'monto', 'costo']],
            'category'    => ['label' => 'Categoría', 'example' => 'Faciales', 'aliases' => ['categoria', 'grupo']],
            'online'      => ['label' => 'Reserva en línea', 'example' => 'Sí', 'aliases' => ['reserva en linea', 'en linea', 'online']],
            'description' => ['label' => 'Descripción', 'example' => '', 'aliases' => ['descripcion', 'detalle']],
        ],
        'professionals' => [
            'external'        => ['label' => 'Código anterior', 'example' => 'P-3', 'aliases' => ['codigo anterior', 'codigo', 'id anterior']],
            'display_name'    => ['label' => 'Nombre', 'required' => true, 'example' => 'Dra. Ana Torres', 'aliases' => ['nombre', 'profesional', 'nombre a mostrar']],
            'document_number' => ['label' => 'Número de documento', 'example' => '41234567', 'aliases' => ['numero de documento', 'documento', 'dni']],
            'phone'           => ['label' => 'Celular', 'example' => '987654321', 'aliases' => ['celular', 'telefono', 'movil']],
            'license_number'  => ['label' => 'Colegiatura', 'example' => 'CMP 12345', 'aliases' => ['colegiatura', 'licencia', 'n colegiatura']],
            'services'        => ['label' => 'Servicios que atiende', 'example' => 'Limpieza facial, Masaje relajante', 'aliases' => ['servicios', 'servicios que atiende']],
        ],
        'appointments' => [
            'external'     => ['label' => 'Código anterior', 'example' => 'C-1020', 'aliases' => ['codigo anterior', 'codigo', 'id anterior', 'codigo de cita']],
            'date'         => ['label' => 'Fecha', 'required' => true, 'example' => '15/12/2026', 'aliases' => ['fecha', 'dia']],
            'time'         => ['label' => 'Hora', 'required' => true, 'example' => '10:30', 'aliases' => ['hora', 'hora de inicio', 'inicio']],
            'customer'     => ['label' => 'Cliente (documento / celular / correo)', 'required' => true, 'example' => '45678912', 'aliases' => ['cliente', 'cliente (documento, celular o correo)', 'cliente (documento / celular / correo)', 'documento del cliente', 'dni cliente']],
            'service'      => ['label' => 'Servicio', 'required' => true, 'example' => 'Limpieza facial', 'aliases' => ['servicio']],
            'professional' => ['label' => 'Profesional', 'required' => true, 'example' => 'Dra. Ana Torres', 'aliases' => ['profesional', 'atendio', 'especialista']],
            'branch'       => ['label' => 'Sede', 'example' => '', 'aliases' => ['sede', 'sucursal', 'local']],
            'status'       => ['label' => 'Estado', 'example' => 'Confirmada', 'aliases' => ['estado']],
            'price'        => ['label' => 'Precio', 'example' => '80.00', 'aliases' => ['precio', 'monto']],
            'notes'        => ['label' => 'Notas', 'example' => '', 'aliases' => ['notas', 'observaciones', 'comentario']],
        ],
        'balances' => [
            'external' => ['label' => 'Código anterior', 'example' => '', 'aliases' => ['codigo anterior', 'codigo', 'id anterior']],
            'customer' => ['label' => 'Cliente (documento / celular / correo)', 'required' => true, 'example' => '45678912', 'aliases' => ['cliente', 'cliente (documento, celular o correo)', 'cliente (documento / celular / correo)', 'documento del cliente', 'dni cliente']],
            'credit'   => ['label' => 'Saldo a favor', 'example' => '50.00', 'aliases' => ['saldo a favor', 'saldo', 'credito', 'monto a favor']],
            'points'   => ['label' => 'Puntos', 'example' => '120', 'aliases' => ['puntos', 'puntos acumulados']],
        ],
    ];

    private const STATUSES = [
        'pendiente' => 'pending', 'confirmada' => 'confirmed', 'confirmado' => 'confirmed', 'atendida' => 'completed', 'atendido' => 'completed',
        'completada' => 'completed', 'realizada' => 'completed', 'cancelada' => 'cancelled', 'cancelado' => 'cancelled',
        'no asistio' => 'no_show', 'no vino' => 'no_show', 'inasistencia' => 'no_show',
    ];

    public static function ready(): bool
    {
        return Schema::hasTable('data_imports') && Schema::hasTable('data_import_keys');
    }

    public static function template(string $kind): array
    {
        $notes = [
            'services'      => ['Los campos con * son obligatorios.', 'Si el servicio ya existe con el mismo nombre (o el mismo código anterior) se salta o se actualiza, según elijas.', 'En Reserva en línea escribe Sí o No.'],
            'professionals' => ['Sube primero los servicios para poder enlazarlos.', 'Los servicios van separados por comas, con el mismo nombre que tienen en el sistema.', 'No se crea su cuenta para entrar: hazlo después en Usuarios y roles.'],
            'appointments'  => ['Sube primero clientes, servicios y profesionales.', 'La fecha va como día/mes/año y la hora como 10:30.', 'Estados: Pendiente, Confirmada, Atendida, Cancelada o No asistió. Si lo dejas vacío, las pasadas quedan como Atendidas y las futuras como Confirmadas.', 'Las citas pasadas sirven de historial: no se envían avisos por ellas.'],
            'balances'      => ['Sube primero los clientes.', 'Cada cliente recibe su saldo una sola vez: si vuelves a subir el archivo, no se duplica.', 'El saldo a favor se usa al cobrar con el medio de pago «Saldo a favor».'],
        ][$kind];

        return [
            'columns' => collect(self::COLUMNS[$kind])->map(fn ($c) => ['header' => $c['label'] . (!empty($c['required']) ? ' *' : ''), 'example' => $c['example']])->values()->all(),
            'notes'   => $notes,
        ];
    }

    private static function plain(string $value): string
    {
        $value = mb_strtolower(trim(str_replace('*', '', $value)));

        return trim(preg_replace('/\s+/', ' ', strtr($value, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', '°' => '', 'º' => '', '.' => ''])));
    }

    private static function mapHeaders(string $kind, array $header): array
    {
        $map = [];

        foreach ($header as $index => $title) {
            $plain = self::plain((string) $title);

            foreach (self::COLUMNS[$kind] as $key => $column) {
                if (!isset($map[$key]) && ($plain === self::plain($column['label']) || in_array($plain, $column['aliases'], true))) {
                    $map[$key] = $index;
                    break;
                }
            }
        }

        return $map;
    }

    private static function money(string $value): ?float
    {
        $value = trim(str_replace(['S/', 's/', 'S/.', ' '], '', $value));

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d{1,3}(\.\d{3})*,\d{1,2}$/', $value)) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        } else {
            $value = str_replace(',', '', $value);
        }

        return is_numeric($value) ? round((float) $value, 2) : -1.0;
    }

    private static function date(string $value): ?string
    {
        if (is_numeric($value) && (float) $value > 1000 && (float) $value < 80000) {
            return Carbon::create(1899, 12, 30)->addDays((int) $value)->format('Y-m-d');
        }

        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y', 'Y/m/d'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $value);

            if ($date && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private static function time(string $value): ?string
    {
        if (is_numeric($value) && (float) $value >= 0 && (float) $value < 1) {
            $minutes = (int) round((float) $value * 1440);

            return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        }

        if (preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?\s*(a\.?\s*m\.?|p\.?\s*m\.?)?$/i', trim($value), $m)) {
            $hour = (int) $m[1];
            $suffix = isset($m[3]) ? strtolower(str_replace(['.', ' '], '', $m[3])) : '';

            if ($suffix === 'pm' && $hour < 12) {
                $hour += 12;
            } elseif ($suffix === 'am' && $hour === 12) {
                $hour = 0;
            }

            return $hour < 24 && (int) $m[2] < 60 ? sprintf('%02d:%02d', $hour, (int) $m[2]) : null;
        }

        return null;
    }

    private static function keyed(string $tenantId, string $kind, ?string $external): ?string
    {
        if (!$external) {
            return null;
        }

        return DB::table('data_import_keys')->where('tenant_id', $tenantId)->where('kind', $kind)->where('external_key', mb_substr($external, 0, 120))->value('record_id');
    }

    private static function findCustomer(Tenant $tenant, string $value): ?Customer
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $base = Customer::where('tenant_id', $tenant->id)->whereNull('deleted_at');

        if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return (clone $base)->whereRaw('lower(email) = ?', [mb_strtolower($value)])->first();
        }

        if ($byDoc = CustomerRecords::duplicateByDocument($tenant->id, $value)) {
            return $byDoc;
        }

        $digits = preg_replace('/\D/', '', $value);

        if (strlen($digits) >= 6) {
            return (clone $base)->whereRaw("right(regexp_replace(coalesce(phone, ''), '[^0-9]', '', 'g'), 9) = ?", [substr($digits, -9)])->first();
        }

        return null;
    }

    private static function yes(string $value): ?bool
    {
        $plain = self::plain($value);

        return match (true) {
            $plain === '' => null,
            in_array($plain, ['si', 's', 'yes', 'y', '1', 'verdadero', 'x'], true) => true,
            in_array($plain, ['no', 'n', '0', 'falso'], true) => false,
            default => null,
        };
    }

    public static function analyze(Tenant $tenant, string $kind, array $rows, string $mode): array
    {
        if (count($rows) < 2) {
            return ['error' => 'El archivo no tiene filas con datos. Usa la plantilla: la primera fila son los títulos y desde la segunda van los datos.'];
        }

        $map = self::mapHeaders($kind, array_shift($rows));
        $missing = collect(self::COLUMNS[$kind])->filter(fn ($c, $key) => !empty($c['required']) && !isset($map[$key]))->map(fn ($c) => $c['label'])->values()->all();

        if ($missing) {
            return ['error' => 'No encontramos estas columnas en la primera fila: ' . implode(', ', $missing) . '. Descarga la plantilla y copia tus datos en ella.'];
        }

        if (count($rows) > self::MAX_ROWS) {
            return ['error' => 'El archivo tiene más de ' . self::MAX_ROWS . ' filas. Divídelo en partes más pequeñas.'];
        }

        $context = self::context($tenant, $kind);
        $result = [];
        $seen = [];

        foreach ($rows as $offset => $row) {
            $get = fn (string $key) => isset($map[$key]) ? trim((string) ($row[$map[$key]] ?? '')) : '';
            $line = $offset + 2;
            $external = $get('external') ?: null;
            [$label, $data, $errors, $match] = match ($kind) {
                'services'      => self::checkService($tenant, $get, $context),
                'professionals' => self::checkProfessional($tenant, $get, $context),
                'appointments'  => self::checkAppointment($tenant, $get, $context),
                'balances'      => self::checkBalance($tenant, $get),
                default         => throw new \InvalidArgumentException($kind),
            };

            $dedupe = $external ?? ($data['dedupe'] ?? null);

            if ($dedupe && isset($seen[$dedupe])) {
                $errors[] = "Se repite con la fila {$seen[$dedupe]}.";
            }

            if ($dedupe) {
                $seen[$dedupe] ??= $line;
            }

            $byKey = self::keyed($tenant->id, $kind, $external ?? ($kind === 'balances' ? ($data['dedupe'] ?? null) : null));
            $match ??= $byKey;
            $updatable = in_array($kind, ['services', 'professionals'], true);

            $result[] = [
                'row'      => $line,
                'label'    => $label,
                'external' => $external,
                'action'   => match (true) {
                    (bool) $errors => 'error',
                    $match !== null => $updatable && $mode === 'update' ? 'update' : 'skip',
                    default => 'create',
                },
                'errors'   => $errors,
                'match'    => $match,
                'data'     => $data,
            ];
        }

        if ($kind === 'professionals' && is_numeric($context['limit'])) {
            $free = max(0, (int) $context['limit'] - $context['used']);

            foreach ($result as &$item) {
                if ($item['action'] === 'create') {
                    if ($free <= 0) {
                        $item['action'] = 'error';
                        $item['errors'][] = "Tu plan permite hasta {$context['limit']} profesionales: esta fila ya no entra.";
                    } else {
                        $free--;
                    }
                }
            }
            unset($item);
        }

        $counts = collect($result)->countBy('action')->all();

        return [
            'rows'            => $result,
            'columns'         => array_map(fn ($key) => self::COLUMNS[$kind][$key]['label'], array_keys($map)),
            'missing_columns' => array_values(array_map(fn ($key) => self::COLUMNS[$kind][$key]['label'], array_diff(array_keys(self::COLUMNS[$kind]), array_keys($map)))),
            'counts'          => ['create' => $counts['create'] ?? 0, 'update' => $counts['update'] ?? 0, 'skip' => $counts['skip'] ?? 0, 'error' => $counts['error'] ?? 0],
        ];
    }

    private static function context(Tenant $tenant, string $kind): array
    {
        $services = Service::where('tenant_id', $tenant->id)->get(['id', 'name', 'duration_minutes', 'price']);
        $professionals = Professional::where('tenant_id', $tenant->id)->get(['id', 'display_name', 'document_number']);

        return [
            'services'      => $services->keyBy(fn ($s) => self::plain($s->name)),
            'professionals' => $professionals->keyBy(fn ($p) => self::plain($p->display_name)),
            'documents'     => $professionals->filter(fn ($p) => (bool) $p->document_number)->keyBy(fn ($p) => preg_replace('/\W/', '', (string) $p->document_number)),
            'branches'      => DB::table('branches')->where('tenant_id', $tenant->id)->where('status', 'active')->orderBy('created_at')->get(['id', 'name']),
            'limit'         => $kind === 'professionals' ? ($tenant->planLimits()['professionals'] ?? null) : null,
            'used'          => $kind === 'professionals' ? (int) ($tenant->usage()['professionals'] ?? 0) : 0,
        ];
    }

    private static function checkService(Tenant $tenant, callable $get, array $context): array
    {
        $errors = [];
        $name = mb_substr($get('name'), 0, 150);
        $duration = $get('duration');
        $price = self::money($get('price'));

        if ($name === '') {
            $errors[] = 'Falta el nombre.';
        }

        if ($duration === '') {
            $errors[] = 'Falta la duración.';
        } elseif (!ctype_digit($duration) || (int) $duration < 5 || (int) $duration > 720) {
            $errors[] = 'La duración va en minutos, entre 5 y 720.';
        }

        if (trim((string) $get('price')) === '') {
            $errors[] = 'Falta el precio.';
        } elseif ($price === null || $price < 0) {
            $errors[] = 'El precio debe ser un número (por ejemplo 80.00).';
        }

        $existing = $context['services'][self::plain($name)] ?? null;
        $data = array_filter([
            'name'             => $name,
            'duration_minutes' => (int) $duration,
            'price'            => $price,
            'category'         => $get('category') ? mb_substr($get('category'), 0, 100) : null,
            'online_booking'   => self::yes($get('online')),
            'description'      => $get('description') ?: null,
            'dedupe'           => 'nombre:' . self::plain($name),
        ], fn ($v) => $v !== null);

        return [$name ?: 'Sin nombre', $data, $errors, $existing?->id];
    }

    private static function checkProfessional(Tenant $tenant, callable $get, array $context): array
    {
        $errors = [];
        $name = mb_substr($get('display_name'), 0, 150);
        $document = mb_substr($get('document_number'), 0, 30);
        $serviceIds = [];

        if ($name === '') {
            $errors[] = 'Falta el nombre.';
        }

        foreach (array_filter(array_map('trim', preg_split('/[,;\n]+/', $get('services')) ?: [])) as $serviceName) {
            $service = $context['services'][self::plain($serviceName)] ?? null;
            if ($service) {
                $serviceIds[] = $service->id;
            } else {
                $errors[] = "No existe el servicio «{$serviceName}»: súbelo primero o escribe el nombre igual que en el sistema.";
            }
        }

        $existing = ($document ? ($context['documents'][preg_replace('/\W/', '', $document)] ?? null) : null) ?? ($context['professionals'][self::plain($name)] ?? null);
        $data = array_filter([
            'display_name'    => $name,
            'document_number' => $document ?: null,
            'phone'           => $get('phone') ? (Phones::normalize($get('phone'), Phones::prefixFor($tenant)) ?: null) : null,
            'license_number'  => $get('license_number') ? mb_substr($get('license_number'), 0, 50) : null,
            'service_ids'     => $serviceIds ?: null,
            'dedupe'          => $document ? 'doc:' . preg_replace('/\W/', '', $document) : 'nombre:' . self::plain($name),
        ], fn ($v) => $v !== null);

        return [$name ?: 'Sin nombre', $data, $errors, $existing?->id];
    }

    private static function checkAppointment(Tenant $tenant, callable $get, array $context): array
    {
        $errors = [];
        $date = self::date($get('date'));
        $time = self::time($get('time'));
        $customer = self::findCustomer($tenant, $get('customer'));
        $service = $context['services'][self::plain($get('service'))] ?? null;
        $professional = $context['professionals'][self::plain($get('professional'))] ?? null;
        $branchName = $get('branch');
        $branch = $branchName !== '' ? $context['branches']->first(fn ($b) => self::plain($b->name) === self::plain($branchName)) : $context['branches']->first();

        if (!$date) {
            $errors[] = 'La fecha no se entiende: escríbela como día/mes/año.';
        }

        if (!$time) {
            $errors[] = 'La hora no se entiende: escríbela como 10:30.';
        }

        if (!$customer) {
            $errors[] = $get('customer') === '' ? 'Falta el cliente.' : "No encontramos al cliente «{$get('customer')}»: súbelo primero en Clientes → Importar.";
        }

        if (!$service) {
            $errors[] = "No existe el servicio «{$get('service')}».";
        }

        if (!$professional) {
            $errors[] = "No existe el profesional «{$get('professional')}».";
        }

        if (!$branch) {
            $errors[] = $branchName !== '' ? "No existe la sede «{$branchName}»." : 'La empresa no tiene sedes activas.';
        }

        $start = $date && $time ? Carbon::createFromFormat('Y-m-d H:i', "{$date} {$time}", $tenant->zone()) : null;
        $past = $start ? $start->isPast() : false;
        $statusText = self::plain($get('status'));
        $status = $statusText === '' ? ($past ? 'completed' : 'confirmed') : (self::STATUSES[$statusText] ?? null);

        if (!$status) {
            $errors[] = 'Estado desconocido: usa Pendiente, Confirmada, Atendida, Cancelada o No asistió.';
        } elseif ($start && !$past && in_array($status, ['completed', 'no_show'], true)) {
            $errors[] = 'Una cita futura no puede estar atendida ni marcada como inasistencia.';
        }

        $price = $get('price') !== '' ? self::money($get('price')) : ($service ? (float) $service->price : 0.0);

        if ($price !== null && $price < 0) {
            $errors[] = 'El precio debe ser un número (por ejemplo 80.00).';
        }

        $existing = null;

        if ($customer && $professional && $start) {
            $existing = DB::table('appointments')->where('tenant_id', $tenant->id)->where('customer_id', $customer->id)
                ->where('professional_id', $professional->id)->where('starts_at', $start->copy()->utc()->toIso8601String())->value('id');
        }

        $label = trim(($customer ? Person::name($customer) : $get('customer')) . ' · ' . ($date ? Carbon::parse($date)->format('d/m/Y') : $get('date')) . ' ' . ($time ?? $get('time')));

        return [$label, [
            'customer_id'     => $customer?->id,
            'service_id'      => $service?->id,
            'professional_id' => $professional?->id,
            'branch_id'       => $branch?->id,
            'starts_at'       => $start?->copy()->utc()->toIso8601String(),
            'ends_at'         => $start && $service ? $start->copy()->addMinutes(max(5, (int) $service->duration_minutes))->utc()->toIso8601String() : null,
            'status'          => $status,
            'price'           => $price,
            'notes'           => $get('notes') ? mb_substr($get('notes'), 0, 1000) : null,
            'dedupe'          => $customer && $start && $professional ? "{$customer->id}|{$professional->id}|{$start->toIso8601String()}" : null,
        ], $errors, $existing];
    }

    private static function checkBalance(Tenant $tenant, callable $get): array
    {
        $errors = [];
        $customer = self::findCustomer($tenant, $get('customer'));
        $credit = $get('credit') !== '' ? self::money($get('credit')) : null;
        $points = $get('points');

        if (!$customer) {
            $errors[] = $get('customer') === '' ? 'Falta el cliente.' : "No encontramos al cliente «{$get('customer')}»: súbelo primero en Clientes → Importar.";
        }

        if ($credit !== null && $credit < 0) {
            $errors[] = 'El saldo a favor debe ser un número positivo.';
        }

        if ($points !== '' && (!ctype_digit($points) || (int) $points > 10000000)) {
            $errors[] = 'Los puntos deben ser un número entero.';
        }

        if (!$credit && ($points === '' || (int) $points === 0)) {
            $errors[] = 'La fila no trae saldo a favor ni puntos.';
        }

        if ($credit && !CustomerCredit::ready()) {
            $errors[] = CustomerCredit::NOT_READY;
        }

        return [$customer ? Person::name($customer) : ($get('customer') ?: 'Sin cliente'), [
            'customer_id' => $customer?->id,
            'credit'      => $credit ?: null,
            'points'      => $points !== '' ? (int) $points : null,
            'dedupe'      => $customer ? "cliente:{$customer->id}" : null,
        ], $errors, null];
    }

    private static function remember(string $tenantId, string $kind, ?string $external, string $recordId): void
    {
        if (!$external) {
            return;
        }

        DB::table('data_import_keys')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'kind' => $kind,
            'external_key' => mb_substr($external, 0, 120), 'record_id' => $recordId, 'created_at' => now(),
        ]);
    }

    public static function apply(Tenant $tenant, string $kind, array $analysis, ?User $user): array
    {
        $created = 0;
        $updated = 0;
        $rejected = [];

        foreach ($analysis['rows'] as $row) {
            if ($row['action'] === 'error') {
                $rejected[] = ['row' => $row['row'], 'label' => $row['label'], 'reason' => implode(' ', $row['errors'])];
                continue;
            }

            if (!in_array($row['action'], ['create', 'update'], true)) {
                continue;
            }

            try {
                DB::transaction(function () use ($tenant, $kind, $row, $user, &$created, &$updated) {
                    $id = match ($kind) {
                        'services'      => self::saveService($tenant, $row),
                        'professionals' => self::saveProfessional($tenant, $row),
                        'appointments'  => self::saveAppointment($tenant, $row, $user),
                        'balances'      => self::saveBalance($tenant, $row, $user),
                        default         => throw new \InvalidArgumentException($kind),
                    };

                    self::remember($tenant->id, $kind, $row['external'] ?? ($kind === 'balances' ? $row['data']['dedupe'] : null), $id);
                    $row['action'] === 'create' ? $created++ : $updated++;
                });
            } catch (\Illuminate\Database\QueryException $e) {
                $reason = str_contains($e->getMessage(), 'appointments_no_overlap') || str_contains($e->getMessage(), 'appointments_buffer_overlap')
                    ? 'Choca con otra cita del mismo profesional a esa hora.'
                    : 'No se pudo guardar esta fila: revisa sus datos.';
                $rejected[] = ['row' => $row['row'], 'label' => $row['label'], 'reason' => $reason];
            } catch (\Illuminate\Validation\ValidationException $e) {
                $rejected[] = ['row' => $row['row'], 'label' => $row['label'], 'reason' => collect($e->errors())->flatten()->implode(' ')];
            }
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $analysis['counts']['skip'], 'rejected' => $rejected];
    }

    private static function saveService(Tenant $tenant, array $row): string
    {
        $data = $row['data'];
        $categoryId = null;

        if (!empty($data['category'])) {
            $categoryId = DB::table('service_categories')->where('tenant_id', $tenant->id)->whereRaw('lower(name) = ?', [mb_strtolower($data['category'])])->value('id');

            if (!$categoryId) {
                $categoryId = (string) Str::uuid();
                DB::table('service_categories')->insert(['id' => $categoryId, 'tenant_id' => $tenant->id, 'name' => $data['category'], 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $values = array_filter([
            'name'             => $data['name'],
            'duration_minutes' => $data['duration_minutes'],
            'price'            => $data['price'],
            'category_id'      => $categoryId,
            'online_booking'   => $data['online_booking'] ?? null,
            'description'      => $data['description'] ?? null,
        ], fn ($v) => $v !== null);

        if ($row['action'] === 'update') {
            $service = Service::where('tenant_id', $tenant->id)->findOrFail($row['match']);
            $service->fill($values)->save();

            return $service->id;
        }

        $statusId = Status::whereHas('module', fn ($q) => $q->where('name', 'services'))->where('is_default', true)->value('id');

        return Service::create($values + [
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'status_id' => $statusId, 'kind' => Service::KIND_INDIVIDUAL,
            'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
        ])->id;
    }

    private static function saveProfessional(Tenant $tenant, array $row): string
    {
        $data = $row['data'];
        $values = array_filter(array_intersect_key($data, array_flip(['display_name', 'document_number', 'phone', 'license_number'])), fn ($v) => $v !== null);

        if ($row['action'] === 'update') {
            $professional = Professional::where('tenant_id', $tenant->id)->findOrFail($row['match']);
            $professional->fill($values)->save();
        } else {
            $statusId = Status::whereHas('module', fn ($q) => $q->where('name', 'professionals'))->where('slug', 'active')->value('id');
            $professional = Professional::create($values + ['id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'status_id' => $statusId]);
        }

        foreach ($data['service_ids'] ?? [] as $serviceId) {
            DB::table('service_professionals')->insertOrIgnore(['tenant_id' => $tenant->id, 'service_id' => $serviceId, 'professional_id' => $professional->id]);
        }

        return $professional->id;
    }

    private static function saveAppointment(Tenant $tenant, array $row, ?User $user): string
    {
        $data = $row['data'];
        $status = $data['status'];
        $start = Carbon::parse($data['starts_at']);
        $stamps = match ($status) {
            'confirmed' => ['confirmed_at' => now()],
            'completed' => ['confirmed_at' => $start, 'checked_in_at' => $start, 'started_at' => $start, 'completed_at' => Carbon::parse($data['ends_at'])],
            'cancelled' => ['cancelled_at' => $start, 'cancel_reason' => 'Migrada de otro sistema', 'cancelled_by' => 'staff'],
            default     => [],
        };

        $appointment = Appointment::create([
            'tenant_id'       => $tenant->id,
            'code'            => Appointment::nextCode($tenant->id),
            'branch_id'       => $data['branch_id'],
            'customer_id'     => $data['customer_id'],
            'service_id'      => $data['service_id'],
            'professional_id' => $data['professional_id'],
            'starts_at'       => $data['starts_at'],
            'ends_at'         => $data['ends_at'],
            'status'          => $status,
            'source'          => 'import',
            'price'           => $data['price'] ?? 0,
            'currency'        => Currency::of($tenant),
            'notes'           => trim(($data['notes'] ?? '') . ($row['external'] ? "\nCódigo en el sistema anterior: {$row['external']}" : '')) ?: null,
            'override_reason' => 'Migrada de otro sistema',
            'created_by'      => $user?->id,
        ] + $stamps);

        return $appointment->id;
    }

    private static function saveBalance(Tenant $tenant, array $row, ?User $user): string
    {
        $data = $row['data'];
        $recordId = $data['customer_id'];

        if (!empty($data['credit'])) {
            $id = (string) Str::uuid();
            DB::table('gift_cards')->insert([
                'id' => $id, 'tenant_id' => $tenant->id, 'code' => CustomerCredit::PREFIX . strtoupper(Str::random(8)),
                'initial_amount' => $data['credit'], 'balance' => $data['credit'],
                'purchaser_customer_id' => $data['customer_id'], 'recipient_customer_id' => $data['customer_id'],
                'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('gift_card_transactions')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'gift_card_id' => $id,
                'type' => 'issue', 'amount' => $data['credit'], 'reason' => 'Saldo migrado de otro sistema', 'created_at' => now(),
            ]);
            $recordId = $id;
        }

        if (!empty($data['points'])) {
            Loyalty::recordPoints($tenant, $data['customer_id'], 'adjust', (int) $data['points'], $user, 'Puntos migrados de otro sistema');
        }

        return $recordId;
    }

    public static function log(Tenant $tenant, string $kind, ?string $fileName, array $result, ?User $user): void
    {
        if (!self::ready()) {
            return;
        }

        DB::table('data_imports')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'kind' => $kind, 'file_name' => $fileName ? mb_substr($fileName, 0, 255) : null,
            'created_count' => $result['created'] ?? 0, 'updated_count' => $result['updated'] ?? 0, 'skipped_count' => $result['skipped'] ?? 0,
            'rejected_count' => count($result['rejected'] ?? []) ?: ($result['errors'] ?? 0), 'rejected' => json_encode(array_slice($result['rejected'] ?? [], 0, 500), JSON_UNESCAPED_UNICODE),
            'created_by' => $user?->id, 'created_at' => now(),
        ]);
    }

    public static function history(Tenant $tenant): array
    {
        if (!self::ready()) {
            return [];
        }

        return DB::table('data_imports as d')->leftJoin('users as u', 'u.id', '=', 'd.created_by')
            ->where('d.tenant_id', $tenant->id)->orderByDesc('d.created_at')->limit(50)
            ->get(['d.*', 'u.first_name', 'u.last_name'])
            ->map(fn ($r) => [
                'id'       => $r->id,
                'kind'     => $r->kind,
                'label'    => self::KINDS[$r->kind] ?? ($r->kind === 'customers' ? 'Clientes' : $r->kind),
                'file'     => $r->file_name,
                'created'  => (int) $r->created_count,
                'updated'  => (int) $r->updated_count,
                'skipped'  => (int) $r->skipped_count,
                'rejected' => (int) $r->rejected_count,
                'details'  => json_decode((string) $r->rejected, true) ?: [],
                'by'       => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: null,
                'at'       => Carbon::parse($r->created_at)->toIso8601String(),
            ])->values()->all();
    }
}
