<?php

namespace App\Support;

use App\Models\PlatformAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlatformLog
{
    public const PREFIX = 'PLT';

    public const DIGITS = 6;

    private const DAY = "(created_at at time zone 'America/Lima')::date";

    public const ACTIONS = [
        'platform.addon_created'       => ['Creó un complemento de planes', 'companies'],
        'platform.addon_updated'       => ['Cambió un complemento de planes', 'companies'],
        'platform.addon_deleted'       => ['Eliminó un complemento de planes', 'companies'],
        'platform.retention_changed'   => ['Cambió el borrado de datos de empresas dadas de baja', 'platform'],
        'platform.whatsapp_changed'    => ['Cambió el WhatsApp de la plataforma', 'platform'],
        'platform.whatsapp_template_submitted' => ['Envió a revisión una plantilla de WhatsApp de la plataforma', 'platform'],
        'subscription.addon_added'     => ['Contrató un complemento', 'companies'],
        'subscription.addon_removed'   => ['Quitó un complemento desde el próximo cobro', 'companies'],
        'subscription.addon_kept'      => ['Anuló el retiro de un complemento', 'companies'],
        'subscription.overdue_whatsapp' => ['Avisó por WhatsApp un plan vencido', 'companies'],
        'tenant.purge_warning'         => ['Avisó que se borrarán los datos de la empresa', 'companies'],
        'tenant.data_purged'           => ['Borró los datos personales de una empresa dada de baja', 'companies'],
        'tenant.deleted_after_term'    => ['Borró la empresa al cumplirse el plazo pedido desde la consola', 'companies'],
        'platform.rls_bypass'         => ['Entró a los datos de todas las empresas, sin el filtro de una sola', 'data_access'],
    ];

    public static function format(int $number): string
    {
        return self::PREFIX . '-' . str_pad((string) $number, self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function normalizeCode(string $code): string
    {
        $code = strtoupper(trim($code));

        return ctype_digit($code) ? self::format((int) $code) : (preg_match('/^PLT-?(\d+)$/', $code, $match) ? self::format((int) $match[1]) : $code);
    }

    public static function belongs(array $data): bool
    {
        return ($data['actor_type'] ?? null) === 'platform' || !empty($data['impersonator_user_id']) || !empty($data['platform']);
    }

    public static function record(array $data): ?string
    {
        try {
            return Rls::bypass(function () use ($data) {
                $number = (int) DB::selectOne("select nextval('platform_audit_logs_number_seq') as n")->n;
                $code = self::format($number);
                $json = fn ($value) => $value === null ? null : json_encode($value, JSON_UNESCAPED_UNICODE);

                DB::table('platform_audit_logs')->insert([
                    'id'                   => (string) Str::uuid(),
                    'number'               => $number,
                    'code'                 => $code,
                    'tenant_id'            => $data['tenant_id'] ?? null,
                    'actor_user_id'        => $data['actor_user_id'] ?? null,
                    'actor_type'           => $data['actor_type'] ?? 'system',
                    'actor_name'           => isset($data['actor_name']) ? mb_substr((string) $data['actor_name'], 0, 150) : null,
                    'impersonator_user_id' => $data['impersonator_user_id'] ?? null,
                    'action'               => mb_substr((string) $data['action'], 0, 80),
                    'entity_type'          => $data['entity_type'] ?? null,
                    'entity_id'            => isset($data['entity_id']) && Str::isUuid((string) $data['entity_id']) ? $data['entity_id'] : null,
                    'entity_label'         => isset($data['entity_label']) ? mb_substr((string) $data['entity_label'], 0, 200) : null,
                    'ip_address'           => isset($data['ip_address']) ? mb_substr((string) $data['ip_address'], 0, 45) : null,
                    'user_agent'           => isset($data['user_agent']) ? mb_substr((string) $data['user_agent'], 0, 500) : null,
                    'before_data'          => $json($data['before_data'] ?? null),
                    'after_data'           => $json($data['after_data'] ?? null),
                    'audit_event_id'       => $data['audit_event_id'] ?? null,
                    'created_at'           => now(),
                ]);

                return $code;
            });
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function system(string $action, ?string $tenantId, array $after = [], ?string $label = null, ?User $actor = null): ?string
    {
        return self::record([
            'tenant_id'     => $tenantId,
            'actor_user_id' => $actor?->id,
            'actor_type'    => $actor ? Audit::actorType($actor) : 'system',
            'actor_name'    => $actor ? Audit::nameOf($actor) : null,
            'action'        => $action,
            'entity_type'   => $tenantId ? 'tenant' : null,
            'entity_id'     => $tenantId,
            'entity_label'  => $label,
            'after_data'    => $after ?: null,
            'ip_address'    => app()->runningInConsole() ? null : request()->ip(),
            'user_agent'    => app()->runningInConsole() ? null : request()->userAgent(),
        ]);
    }

    public static function exists(string $action, string $tenantId, array $match = []): bool
    {
        return Rls::bypass(function () use ($action, $tenantId, $match) {
            $query = DB::table('platform_audit_logs')->where('action', $action)->where('tenant_id', $tenantId);

            foreach ($match as $key => $value) {
                $query->whereRaw('after_data ->> ? = ?', [$key, (string) $value]);
            }

            return $query->exists();
        });
    }

    public static function list(array $filters, int $limit): array
    {
        if ($filters['code'] ?? null) {
            return self::page(fn () => self::query($filters)->where('code', self::normalizeCode($filters['code'])), $limit);
        }

        if ($filters['group'] ?? null) {
            return self::page(fn () => self::sameGroup($filters['group']), $limit);
        }

        $from = Carbon::parse($filters['from'])->utc();
        $to = Carbon::parse($filters['to'])->utc();

        [$rows, $groups] = Rls::bypass(function () use ($filters, $from, $to, $limit) {
            $base = fn () => self::query($filters)->whereBetween('created_at', [$from, $to]);

            $groups = $base()->where('action', RlsAudit::ACTION)->toBase()
                ->selectRaw('max(number) as last, count(*) as total, min(created_at) as first_at, json_agg(number order by number desc) as numbers')
                ->groupByRaw(self::DAY . ', actor_user_id, tenant_id')
                ->orderByRaw('max(number) desc')
                ->limit($limit + 1)
                ->get()
                ->keyBy('last');

            $rows = $base()->where('action', '!=', RlsAudit::ACTION)->orderByDesc('number')->limit($limit + 1)->get()
                ->concat(PlatformAuditLog::query()->whereIn('number', $groups->keys())->get())
                ->sortByDesc('number')
                ->values();

            return [$rows, $groups];
        });

        $page = self::present($rows, $limit);

        foreach ($page['events'] as $index => $event) {
            $group = $groups->get($rows[$index]->number);

            if (!$group || (int) $group->total < 2) {
                continue;
            }

            $page['events'][$index] = array_merge($event, [
                'entity_label' => $group->total . ' accesos en el día',
                'ip'           => null,
                'device'       => null,
                'changes'      => [],
                'repeated'     => [
                    'count'    => (int) $group->total,
                    'first_at' => Carbon::parse($group->first_at)->toIso8601String(),
                    'numbers'  => json_decode($group->numbers, true),
                ],
            ]);
        }

        return $page;
    }

    private static function query(array $filters): Builder
    {
        return PlatformAuditLog::query()->when($filters['tenant_id'] ?? null, fn ($query, $id) => $query->where('tenant_id', $id));
    }

    private static function sameGroup(string $id): Builder
    {
        $row = PlatformAuditLog::query()->where('action', RlsAudit::ACTION)->findOrFail($id);
        $day = Carbon::parse($row->created_at)->setTimezone('America/Lima');

        return PlatformAuditLog::query()
            ->where('action', RlsAudit::ACTION)
            ->whereBetween('created_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])
            ->where('actor_user_id', $row->actor_user_id)
            ->where('tenant_id', $row->tenant_id);
    }

    private static function page(\Closure $query, int $limit): array
    {
        return self::present(Rls::bypass(fn () => $query()->orderByDesc('number')->limit($limit + 1)->get()), $limit);
    }

    private static function present(Collection $rows, int $limit): array
    {
        $codes = $rows->pluck('code', 'id');
        $events = collect(Audit::present($rows->take($limit)))->map(fn ($row) => $row + ['code' => $codes[$row['id']] ?? null])->all();

        return ['events' => $events, 'truncated' => $rows->count() > $limit];
    }
}
