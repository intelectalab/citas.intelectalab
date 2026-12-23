<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RunRestore;
use App\Models\Backup;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\Backups\Attachments;
use App\Support\Backups\Restorer;
use App\Support\Backups\StoredFolders;
use App\Support\Backups\TenantBackups;
use App\Support\Files;
use App\Support\Queues;
use App\Support\Subscriptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BackupController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $tenant = $this->tenant($user);
        TenantBackups::sweep($tenant);
        $context = TenantBackups::context($tenant, $user);

        return response()->json(
            Backup::with('author')->where('scope', Backup::TENANT)->orderByDesc('created_at')->orderByDesc('id')->get()
                ->map(fn (Backup $backup) => TenantBackups::present($backup, $context))->values()
        );
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $tenant = $this->tenant($user);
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
        $record = Backup::where('scope', Backup::TENANT)->find($backup);
        $user = User::find((string) $request->query('u'));

        abort_unless($record && $user && $user->tenant_id === $record->tenant_id && $user->status === 'active' && $user->allows('backups.manage'), 403, 'Este enlace no sirve. Entra a Respaldos y descarga de nuevo.');

        return self::deliver($request, $record, $user);
    }

    public static function deliver(Request $request, Backup $record, User $user)
    {
        abort_unless(in_array($record->status, [Backup::READY, Backup::INCOMPATIBLE], true) && $record->excel_path && Files::disk()->exists($record->excel_path), 404, 'Este respaldo ya no está disponible.');

        $platform = $record->scope === Backup::PLATFORM;

        Audit::log($request, $platform ? 'backup.platform_downloaded' : 'backup.downloaded', [
            'actor'       => $user,
            'tenant'      => $record->tenant_id,
            'entity_type' => 'backup',
            'entity_id'   => $record->id,
            'after'       => ['kind' => Backup::KINDS[$record->kind]],
        ]);

        $company = $platform ? 'la plataforma' : (Str::slug((string) DB::table('tenants')->where('id', $record->tenant_id)->value('name')) ?: 'empresa');
        $name = "Respaldo de {$company} " . $record->created_at->format('Y-m-d');
        $headers = ['Cache-Control' => 'private, no-store'];
        $attachments = Attachments::files($record);

        if ($attachments === []) {
            return Files::disk()->download($record->excel_path, "{$name}.xlsx", $headers);
        }

        $file = tempnam(sys_get_temp_dir(), 'resp');
        $copies = [];

        try {
            $zip = new \ZipArchive();
            $zip->open($file, \ZipArchive::OVERWRITE);
            $zip->addFile(self::localCopy($record->excel_path, $copies), 'datos.xlsx');

            foreach ($attachments as $key => $path) {
                $zip->addFile(self::localCopy($path, $copies), 'adjuntos/' . StoredFolders::inZip($key));
            }

            $zip->close();
        } finally {
            foreach ($copies as $copy) {
                @unlink($copy);
            }
        }

        return response()->download($file, "{$name}.zip", $headers)->deleteFileAfterSend(true);
    }

    private static function localCopy(string $path, array &$copies): string
    {
        $disk = Files::disk();

        if ($disk->getAdapter() instanceof \League\Flysystem\Local\LocalFilesystemAdapter) {
            return $disk->path($path);
        }

        $copy = tempnam(sys_get_temp_dir(), 'resp');
        $copies[] = $copy;
        $source = $disk->readStream($path);
        $target = fopen($copy, 'wb');

        try {
            abort_unless(is_resource($source) && is_resource($target), 404, 'Este respaldo ya no está disponible.');
            stream_copy_to_stream($source, $target);
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }

            if (is_resource($target)) {
                fclose($target);
            }
        }

        return $copy;
    }

    public function restore(Request $request, string $backup)
    {
        $user = $request->user();
        $tenant = $this->tenant($user);
        $record = Backup::where('scope', Backup::TENANT)->findOrFail($backup);

        $values = $request->validate([
            'confirm_name' => 'required|string|max:200',
            'password'     => 'required|string|max:200',
        ], [
            'confirm_name.required' => 'Escribe el nombre de la empresa.',
            'password.required'     => 'Escribe tu contraseña.',
        ]);

        abort_if(TenantBackups::locked($tenant), 423, $tenant->status !== 'active' ? TenantBackups::SUSPENDED : Subscriptions::lockMessage($tenant));
        TenantBackups::sweep($tenant);
        abort_if(Backup::where('scope', Backup::TENANT)->whereIn('status', TenantBackups::BUSY_STATUSES)->exists(), 409, TenantBackups::BUSY);

        if (trim($values['confirm_name']) !== $tenant->name) {
            throw ValidationException::withMessages(['confirm_name' => 'El nombre no coincide']);
        }

        if (!Hash::check($values['password'], (string) $user->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => 'Contraseña incorrecta']);
        }

        if ($record->status !== Backup::READY) {
            throw ValidationException::withMessages(['backup' => 'Este respaldo no se puede restaurar.']);
        }

        DB::transaction(function () use ($tenant, $record) {
            DB::table('tenants')->where('id', $tenant->id)->lockForUpdate()->value('id');
            abort_if(Backup::where('scope', Backup::TENANT)->whereIn('status', TenantBackups::BUSY_STATUSES)->exists(), 409, TenantBackups::BUSY);
            abort_unless(Backup::where('id', $record->id)->where('status', Backup::READY)->update(['status' => Backup::RESTORING, 'error' => null, 'result' => null, 'updated_at' => now()]) === 1, 409, TenantBackups::BUSY);
        });

        Audit::log($request, 'backup.restore_requested', [
            'tenant'      => $tenant->id,
            'entity_type' => 'backup',
            'entity_id'   => $record->id,
            'after'       => ['kind' => Backup::KINDS[$record->kind], 'fecha' => $record->created_at->toIso8601String()],
        ]);

        $id = $record->id;
        $userId = $user->id;
        Queues::run(new RunRestore($id, $tenant->id, $userId), fn () => Restorer::restoreFor($id, $userId), $tenant->id);

        return response()->json($this->row($record->refresh(), $user, $tenant), 202);
    }

    public function destroy(Request $request, string $backup)
    {
        $record = Backup::where('scope', Backup::TENANT)->findOrFail($backup);

        if ($record->kind !== Backup::MANUAL) {
            throw ValidationException::withMessages(['backup' => 'Solo se pueden borrar los respaldos hechos a mano. Los demás se borran solos.']);
        }

        abort_if(in_array($record->status, TenantBackups::BUSY_STATUSES, true), 409, TenantBackups::BUSY);

        Audit::log($request, 'backup.deleted', [
            'tenant'      => $record->tenant_id,
            'entity_type' => 'backup',
            'entity_id'   => $record->id,
            'before'      => ['kind' => Backup::KINDS[$record->kind], 'fecha' => $record->created_at->toIso8601String()],
        ]);

        TenantBackups::erase($record);

        return response()->json(['ok' => true]);
    }

    private function tenant(User $user): Tenant
    {
        abort_unless(filled($user->tenant_id), 403);

        return Tenant::findOrFail($user->tenant_id);
    }

    private function row(Backup $backup, User $user, Tenant $tenant): array
    {
        return TenantBackups::present($backup->load('author'), TenantBackups::context($tenant, $user));
    }
}
