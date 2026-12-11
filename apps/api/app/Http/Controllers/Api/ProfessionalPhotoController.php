<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Professional;
use App\Support\Files;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class ProfessionalPhotoController extends Controller
{
    private function professional(Request $request, string $id): Professional
    {
        abort_unless(Schema::hasColumn('professionals', 'photo_url'), 503, 'Falta actualizar la base de datos para guardar fotos: ejecuta php artisan migrate.');

        return Professional::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);
    }

    public static function path(Professional $professional): ?string
    {
        foreach (Files::disk()->files("branding/{$professional->tenant_id}/professional-photos") as $file) {
            if (str_starts_with(basename($file), $professional->id . '.')) {
                return $file;
            }
        }

        return null;
    }

    private function clear(Professional $professional): void
    {
        while ($path = self::path($professional)) {
            Files::disk()->delete($path);
        }
    }

    public function show(Request $request, string $professional)
    {
        $path = self::path($this->professional($request, $professional));
        abort_unless($path !== null, 404);

        return Files::serve($path, ['Cache-Control' => 'private, max-age=300']);
    }

    public function store(Request $request, string $professional)
    {
        $professional = $this->professional($request, $professional);
        $validated = $request->validate([
            'photo' => 'required|file|mimes:png,jpg,jpeg,webp|max:2048',
        ], [
            'photo.required' => 'Elige una foto.',
            'photo.mimes'    => 'La foto debe ser una imagen PNG, JPG o WEBP.',
            'photo.max'      => 'La foto pesa más de 2 MB. Usa una más liviana.',
        ]);

        $size = @getimagesize($validated['photo']->getRealPath());
        abort_unless($size, 422, 'Ese archivo no es una imagen válida.');
        abort_if($size[0] < 80 || $size[1] < 80, 422, "La foto es muy pequeña ({$size[0]}×{$size[1]} px): usa una de al menos 80×80 px.");

        $this->clear($professional);
        $file = $validated['photo'];
        Files::disk()->putFileAs("branding/{$professional->tenant_id}/professional-photos", $file, $professional->id . '.' . strtolower($file->extension() ?: 'jpg'));
        $professional->forceFill(['photo_url' => "/professionals/{$professional->id}/photo?v=" . now()->timestamp])->save();
        AuditEvent::record($request, 'professional.photo_changed', $professional->tenant instanceof \App\Models\Tenant ? $professional->tenant : null, null, ['profesional' => $professional->display_name]);

        return response()->json(['photo_url' => $professional->photo_url]);
    }

    public function destroy(Request $request, string $professional)
    {
        $professional = $this->professional($request, $professional);
        $this->clear($professional);
        $professional->forceFill(['photo_url' => null])->save();
        AuditEvent::record($request, 'professional.photo_removed', $professional->tenant instanceof \App\Models\Tenant ? $professional->tenant : null, ['profesional' => $professional->display_name], null);

        return response()->json(['photo_url' => null]);
    }
}
