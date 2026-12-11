<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Support\Audit;
use App\Support\ExchangeRates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ExchangeRateController extends Controller
{
    private function tenant(Request $request): Tenant
    {
        $tenant = $request->user()->tenant;
        abort_unless($tenant instanceof Tenant, 404);

        return $tenant;
    }

    public function index(Request $request)
    {
        return response()->json(ExchangeRates::present($this->tenant($request)));
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        abort_unless(ExchangeRates::ready(), 422, 'Falta actualizar la base de datos para guardar el tipo de cambio.');

        $validated = $request->validate([
            'currency' => ['required', 'string', Rule::in(ExchangeRates::foreignFor($tenant))],
            'rate'     => 'required|numeric|gt:0|max:1000000',
            'date'     => 'required|date_format:Y-m-d|before_or_equal:' . ExchangeRates::today($tenant),
        ], [
            'currency.required' => 'Elige la moneda.',
            'currency.in'       => 'Elige una moneda distinta de la de tu empresa.',
            'rate.required'     => 'Escribe el tipo de cambio.',
            'rate.numeric'      => 'Escribe el tipo de cambio con números, por ejemplo 3.75.',
            'rate.gt'           => 'El tipo de cambio debe ser mayor que cero.',
            'date.required'     => 'Elige la fecha.',
            'date.before_or_equal' => 'No se puede anotar el tipo de cambio de un día que aún no llega.',
        ]);

        $row = ExchangeRates::save($tenant, $validated['currency'], (float) $validated['rate'], $validated['date'], 'manual', $request->user());

        Audit::log($request, 'settings.changed', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'settings',
            'entity_label' => 'Tipo de cambio',
            'before'       => [],
            'after'        => ['Tipo de cambio ' . $validated['currency'] . ' del ' . $validated['date'] => (string) $row->rate],
        ]);

        return response()->json(ExchangeRates::present($tenant) + ['message' => 'Listo: se guardó el tipo de cambio del ' . \Carbon\Carbon::parse($validated['date'])->format('d/m/Y') . '.']);
    }

    public function destroy(Request $request, string $rate)
    {
        $tenant = $this->tenant($request);
        $row = DB::table('exchange_rates')->where('tenant_id', $tenant->id)->where('id', $rate)->first();
        abort_unless($row !== null, 404, 'Ese tipo de cambio ya no existe.');
        abort_unless($row->source === 'manual', 422, 'Solo se pueden quitar los tipos de cambio escritos a mano.');

        DB::table('exchange_rates')->where('id', $row->id)->delete();

        Audit::log($request, 'settings.changed', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'settings',
            'entity_label' => 'Tipo de cambio',
            'before'       => ['Tipo de cambio ' . $row->currency . ' del ' . $row->rate_date => (string) $row->rate],
            'after'        => [],
        ]);

        return response()->json(ExchangeRates::present($tenant) + ['message' => 'Listo: se quitó ese tipo de cambio.']);
    }

    public function refresh(Request $request)
    {
        $tenant = $this->tenant($request);
        abort_unless(ExchangeRates::provider() !== null, 422, 'Aún no hay un proveedor del tipo de cambio conectado. Escríbelo a mano.');

        $saved = ExchangeRates::fetch($tenant);

        return response()->json(ExchangeRates::present($tenant) + ['message' => $saved > 0
            ? 'Listo: se trajo el tipo de cambio de hoy.'
            : 'El proveedor no respondió con el tipo de cambio de hoy. Puedes escribirlo a mano.']);
    }
}
