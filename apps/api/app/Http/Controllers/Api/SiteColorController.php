<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Palette;
use App\Support\SiteColors;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SiteColorController extends Controller
{
    public function show()
    {
        return response()->json(SiteColors::present());
    }

    public function update(Request $request)
    {
        $color = ['string', 'regex:' . Palette::PATTERN];
        $values = $request->validate([
            'platform'        => 'nullable|array',
            'platform.dark'   => ['required_with:platform', ...$color],
            'platform.accent' => ['required_with:platform', ...$color],
            'rubros'          => 'sometimes|array',
            'rubros.*'        => 'nullable|array',
            'rubros.*.dark'   => ['required_with:rubros.*', ...$color],
            'rubros.*.accent' => ['required_with:rubros.*', ...$color],
        ], ['regex' => Palette::INVALID, 'required_with' => 'Elige los dos colores: el principal y el de botones.']);

        $slugs = array_keys($values['rubros'] ?? []);

        if (DB::table('business_types')->whereIn('slug', $slugs)->count() !== count($slugs)) {
            throw ValidationException::withMessages(['rubros' => 'No encontramos uno de los rubros.']);
        }

        return response()->json(SiteColors::save($request, $values));
    }
}
