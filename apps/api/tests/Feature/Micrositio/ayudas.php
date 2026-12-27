<?php

use App\Models\Tenant;
use App\Support\Microsite;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

function fotoConDatos(string $name = 'local.jpg', int $width = 1800, int $height = 1200): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 120, 90));
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();
    $exif = "Exif\0\0II*\0\x08\0\0\0\0\0" . 'GPS-LATITUD-SECRETA';
    $bytes = "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);

    return UploadedFile::fake()->createWithContent($name, $bytes);
}

function negocio(object $co): Tenant
{
    return Tenant::with(['settings', 'activeSubscription.plan'])->findOrFail($co->tenant->id);
}

function encenderMicrositio(object ...$companies): void
{
    Microsite::saveRollout('some', array_map(fn ($co) => $co->tenant->id, $companies));
}

function citaAtendida(object $test, object $clienta, string $hora = '10:00', string $diasAtras = '3'): string
{
    $cita = (fn () => $this->book($this->co, $clienta, $this->servicio, $this->ana, $this->at($this->co->tenant, $hora))->assertCreated()->json())->call($test);
    $inicio = now()->subDays((int) $diasAtras)->startOfDay()->addHours((int) $hora);
    DB::table('appointments')->where('id', $cita['id'])->update(['status' => 'completed', 'starts_at' => $inicio, 'ends_at' => $inicio->copy()->addMinutes(30)]);

    return $cita['id'];
}

function comentario(object $test, string $citaId, int $nota, ?string $texto, bool $permiso = true): string
{
    $id = (string) \Illuminate\Support\Str::uuid();
    $cita = DB::table('appointments')->where('id', $citaId)->first();
    DB::table('surveys')->where('appointment_id', $citaId)->delete();
    DB::table('surveys')->insert([
        'id' => $id, 'tenant_id' => $cita->tenant_id, 'appointment_id' => $citaId, 'customer_id' => $cita->customer_id, 'professional_id' => $cita->professional_id,
        'service_id' => $cita->service_id, 'branch_id' => $cita->branch_id, 'token' => \Illuminate\Support\Str::random(40), 'status' => 'answered', 'send_at' => now(), 'expires_at' => now()->addDays(7),
        'answered_at' => now(), 'score' => $nota, 'comment' => $texto, 'publish_consent' => $permiso && $texto !== null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    Microsite::forget($cita->tenant_id);

    return $id;
}
