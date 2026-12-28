<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\PlatformRules;
use Illuminate\Http\Request;

class PlatformRuleController extends Controller
{
    public function show()
    {
        return response()->json(PlatformRules::present());
    }

    public function save(Request $request)
    {
        $names = array_map(fn (array $rule) => '«' . $rule['label'] . '»', PlatformRules::RULES);
        $values = $request->validate(PlatformRules::validation(), [
            'required' => 'Completa :attribute.', 'integer' => 'Escribe un número entero en :attribute.',
            'min' => 'En :attribute, escribe :min o más.', 'max' => 'En :attribute, escribe :max o menos.', 'in' => 'Elige una opción en :attribute.',
        ], $names);
        $before = PlatformRules::values();
        PlatformRules::save($values);
        [$old, $new] = Audit::changed(PlatformRules::words($before), PlatformRules::words(PlatformRules::values()));

        if ($new) {
            Audit::log($request, 'platform.rules_changed', ['before' => $old, 'after' => $new]);
        }

        return $this->show();
    }
}
