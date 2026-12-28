<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RunRestore;
use App\Models\Backup;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\Backups\OffsiteCopy;
use App\Support\Backups\PlatformBackups;
use App\Support\Backups\Restorer;
use App\Support\Backups\TenantBackups;
use App\Support\Queues;
use App\Support\Subscriptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AdminBackupController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $scope = $this->scope($request);

        if ($scope === Backup::PLATFORM) {
            PlatformBackups::sweep();
            $context = PlatformBackups::context($user);

            return response()->json(
                Backup::with('author')->where('scope', Backup::PLATFORM)->orderByDesc('created_at')->orderByDesc('id')->get()
                    ->map(fn (Backup $backup) => TenantBackups::present($backup, $context))->values()
            );
        }

        if (!$request->filled('tenant_id')) {
            return response()->json(['offsite' => OffsiteCopy::status(), 'disk' => TenantBackups::disk(), 'companies' => $this->companies()]);
        }

        $tenant = $this->tenant($request);
        TenantBackups::sweep($tenant);
        $context = TenantBackups::context($tenant, $user, true);

        return response()->json(
            Backup::with('author')->where('scope', Backup::TENANT)->where('tenant_id', $tenant->id)->orderByDesc('created_at')->orderByDesc('id')->get()
                ->map(fn (Backup $backup) => TenantBackups::present($backup, $context))->values()
        );
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if ($this->scope($request) === Backup::PLATFORM) {
            $backup = PlatformBackups::request($user, Backup::MANUAL);

            Audit::log($request, 'backup.platform_created', [
                'entity_type' => 'backup',
                'entity_id'   => $backup->id,
                'after'       => ['kind' => Backup::KINDS[$backup->kind]],
            ]);

            return response()->json(TenantBackups::present($backup->load('author'), PlatformBackups::context($user)), 201);
        }

        $tenant = $this->tenant($request);
        abort_if($tenant->status !== 'active', 423, TenantBackups::ADMIN_SUSPENDED);
        $backup = TenantBackups::request($tenant, $user, Backup::MANUAL);

        Audit::log($request, 'backup.created', [
            'tenant'      => $tenant->id,
            'entity_type' => 'backup',
            'entity_id'   => $backup->id,
            'after'       => ['kind' => Backup::KINDS[$backup->kind]],
        ]);

        return response()->json($this->row($backup, $user, $tenant), 201);
    }

    public function download(Request $request, string $backup)
    {
        $record = Backup::find($backup);
        $user = User::find((string) $request->query('u'));

        abort_unless($record && $user && $user->status === 'active' && $user->isSaasAdmin(), 403, 'Este enlace no sirve. Entra a Respaldos y descarga de nuevo.');

        return BackupController::deliver($request, $record, $user);
    }

    public function restore(Request $request, string $backup)
    {
        $user = $request->user();
        $record = Backup::findOrFail($backup);
        $platform = $record->scope === Backup::PLATFORM;
        $tenant = $platform ? null : Tenant::whereNull('deleted_at')->findOrFail($record->tenant_id);

        $values = $request->validate([
            'confirm'  => 'required|string|max:200',
            'password' => 'required|string|max:200',
        ], [
            'confirm.required'  => $platform ? 'Escribe PLATAFORMA para confirmar.' : 'Escribe el nombre de la empresa.',
            'password.required' => 'Escribe tu contraseña.',
        ]);

        if ($platform) {
            PlatformBackups::sweep();
            abort_if(Backup::where('scope', Backup::PLATFORM)->whereIn('status', TenantBackups::BUSY_STATUSES)->exists(), 409, TenantBackups::BUSY);
        } else {
            abort_if(TenantBackups::locked($tenant), 423, $tenant->status !== 'active' ? TenantBackups::ADMIN_SUSPENDED : Subscriptions::lockMessage($tenant));
            TenantBackups::sweep($tenant);
            abort_if(Backup::where('scope', Backup::TENANT)->where('tenant_id', $tenant->id)->whereIn('status', TenantBackups::BUSY_STATUSES)->exists(), 409, TenantBackups::BUSY);
        }

        if ($platform ? trim($values['confirm']) !== PlatformBackups::CONFIRM : trim($values['confirm']) !== $tenant->name) {
            throw ValidationException::withMessages(['confirm' => $platform ? 'El texto no coincide' : 'El nombre no coincide']);
        }

        if (!Hash::check($values['password'], (string) $user->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => 'Contraseña incorrecta']);
        }

        if ($record->status !== Backup::READY) {
            throw ValidationException::withMessages(['backup' => 'Este respaldo no se puede restaurar.']);
        }

        DB::transaction(function () use ($record, $tenant, $platform) {
            $platform
                ? DB::select("select pg_advisory_xact_lock(hashtext('platform_backups'))")
                : DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->value('id');

            abort_if(
                Backup::where('scope', $record->scope)->when($tenant, fn ($q) => $q->where('tenant_id', $tenant->id))->whereIn('status', TenantBackups::BUSY_STATUSES)->exists(),
                409,
                TenantBackups::BUSY
            );
            abort_unless(Backup::where('id', $record->id)->where('status', Backup::READY)->update(['status' => Backup::RESTORING, 'error' => null, 'result' => null, 'updated_at' => now()]) === 1, 409, TenantBackups::BUSY);
        });

        Audit::log($request, $platform ? 'backup.platform_restore_requested' : 'backup.restore_requested', [
            'tenant'      => $tenant?->id,
            'entity_type' => 'backup',
            'entity_id'   => $record->id,
            'after'       => ['kind' => Backup::KINDS[$record->kind], 'fecha' => $record->created_at->toIso8601String()],
        ]);

        $id = $record->id;
        $userId = $user->id;
        Queues::run(new RunRestore($id, $tenant?->id, $userId), fn () => Restorer::restoreFor($id, $userId), $tenant?->id);

        $record = $record->refresh()->load('author');

        return response()->json(
            $platform ? TenantBackups::present($record, PlatformBackups::context($user)) : $this->row($record, $user, $tenant),
            202
        );
    }

    public function destroy(Request $request, string $backup)
    {
        $record = Backup::findOrFail($backup);

        if ($record->kind !== Backup::MANUAL) {
            throw ValidationException::withMessages(['backup' => 'Solo se pueden borrar los respaldos hechos a mano. Los demás se borran solos.']);
        }

        abort_if(in_array($record->status, TenantBackups::BUSY_STATUSES, true), 409, TenantBackups::BUSY);

        Audit::log($request, $record->scope === Backup::PLATFORM ? 'backup.platform_deleted' : 'backup.deleted', [
            'tenant'      => $record->tenant_id,
            'entity_type' => 'backup',
            'entity_id'   => $record->id,
            'before'      => ['kind' => Backup::KINDS[$record->kind], 'fecha' => $record->created_at->toIso8601String()],
        ]);

        TenantBackups::erase($record);

        return response()->json(['ok' => true]);
    }

    private function scope(Request $request): string
    {
        return $request->validate(['scope' => 'required|in:tenant,platform'], ['scope.required' => 'Elige de qué son los respaldos.', 'scope.in' => 'Elige de qué son los respaldos.'])['scope'];
    }

    private function tenant(Request $request): Tenant
    {
        $values = $request->validate(['tenant_id' => 'required|uuid'], ['tenant_id.required' => 'Elige una empresa.', 'tenant_id.uuid' => 'Elige una empresa.']);

        return Tenant::whereNull('deleted_at')->findOrFail($values['tenant_id']);
    }

    private function row(Backup $backup, User $user, Tenant $tenant): array
    {
        return TenantBackups::present($backup->load('author'), TenantBackups::context($tenant, $user, true));
    }

    private function companies(): array
    {
        $tenants = DB::table('tenants')->where('is_demo', false)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'slug', 'status']);

        $stats = DB::table('backups')->where('scope', Backup::TENANT)
            ->whereIn('status', [Backup::READY, Backup::INCOMPATIBLE])
            ->selectRaw('tenant_id, count(*) as total, coalesce(sum(size_bytes), 0) as bytes')->groupBy('tenant_id')->get()->keyBy('tenant_id');

        $last = DB::table('backups')->where('scope', Backup::TENANT)->selectRaw('distinct on (tenant_id) tenant_id, status, created_at')
            ->orderBy('tenant_id')->orderByDesc('created_at')->orderByDesc('id')->get()->keyBy('tenant_id');

        $nightly = DB::table('backups')->where('scope', Backup::TENANT)->where('kind', Backup::AUTO)->selectRaw('distinct on (tenant_id) tenant_id, status, error, created_at')
            ->orderBy('tenant_id')->orderByDesc('created_at')->orderByDesc('id')->get()->keyBy('tenant_id');

        $rows = $tenants->map(function ($tenant) use ($stats, $last, $nightly) {
            $stat = $stats[$tenant->id] ?? null;
            $latest = $last[$tenant->id] ?? null;
            $night = $nightly[$tenant->id] ?? null;
            $bytes = (int) ($stat->bytes ?? 0);

            return [
                'tenant_id'        => $tenant->id,
                'name'             => $tenant->name,
                'slug'             => $tenant->slug,
                'tenant_status'    => $tenant->status,
                'count'            => (int) ($stat->total ?? 0),
                'size_bytes'       => $bytes,
                'size'             => TenantBackups::size($bytes),
                'last_at'          => $latest ? \Illuminate\Support\Carbon::parse($latest->created_at)->toIso8601String() : null,
                'last_status'      => $latest?->status,
                'last_status_label' => $latest ? (Backup::STATUSES[$latest->status] ?? $latest->status) : null,
                'nightly_failed'   => $night?->status === Backup::FAILED,
                'nightly_error'    => $night?->status === Backup::FAILED ? $night->error : null,
            ];
        });

        return $rows->sortBy([['nightly_failed', 'desc'], ['name', 'asc']])->values()->all();
    }
}
