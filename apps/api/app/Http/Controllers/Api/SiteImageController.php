<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Files;
use App\Support\SiteImages;
use Illuminate\Http\Request;

class SiteImageController extends Controller
{
    public const RULES = ['file' => 'required|file|max:' . SiteImages::MAX_KB];

    public const MESSAGES = [
        'file.required' => 'Elige la foto.',
        'file.uploaded' => 'La foto no terminó de subir. Prueba con una de menos de 10 MB.',
        'file.max'      => 'La foto pesa más de 10 MB. Usa una más liviana.',
    ];

    public function index()
    {
        return response()->json([
            'groups' => collect(SiteImages::GROUPS)->map(fn ($group, $key) => ['key' => $key] + $group)->values(),
            'items'  => SiteImages::all(),
        ]);
    }

    public function store(Request $request, string $slot)
    {
        abort_if(SiteImages::find($slot) === null, 404, 'No encontramos ese lugar.');
        $file = $request->validate(self::RULES, self::MESSAGES)['file'];

        return response()->json(SiteImages::upload($request, $slot, $file));
    }

    public function update(Request $request, string $slot)
    {
        abort_if(SiteImages::find($slot) === null, 404, 'No encontramos ese lugar.');
        $values = $request->validate([
            'focus_x' => 'sometimes|required|integer|between:0,100',
            'focus_y' => 'sometimes|required|integer|between:0,100',
            'alt'     => 'sometimes|nullable|string|max:160',
        ], ['alt.max' => 'La descripción puede tener hasta 160 letras.']);

        return response()->json(SiteImages::frame($request, $slot, $values));
    }

    public function destroy(Request $request, string $slot)
    {
        SiteImages::restore($request, $slot);

        return response()->noContent();
    }

    public function file(string $file)
    {
        $path = SiteImages::FOLDER . '/' . $file;

        if (Files::disk()->exists($path)) {
            return Files::serve($path, ['Cache-Control' => 'public, max-age=31536000, immutable', 'Content-Type' => 'image/webp']);
        }

        $current = SiteImages::current($file);
        abort_unless($current && basename($current) !== $file, 404);

        return redirect()->away($current, 302, ['Cache-Control' => 'no-store']);
    }

    public function appIcon(string $size)
    {
        $icon = SiteImages::appIcon((int) $size);
        abort_if($icon === null, 404);

        return response($icon, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=300']);
    }
}
