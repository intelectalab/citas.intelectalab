<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CompanyAccessController extends Controller
{
    use ResolvesTenant;

    private function tenant(Request $request): Tenant
    {
        return $this->currentTenant($request, [], 404)->load('settings');
    }

    public function signup(Request $request)
    {
        $tenant = $this->tenant($request);

        $validated = $request->validate([
            'allow' => 'required|boolean',
        ], [
            'allow.required' => 'Elige si tus clientes pueden crear su cuenta solos.',
        ]);

        $before = !$tenant->settings instanceof TenantSetting || $tenant->settings->allow_customer_signup !== false;
        $after = (bool) $validated['allow'];

        TenantSetting::updateOrCreate(['tenant_id' => $tenant->id], ['allow_customer_signup' => $after]);

        if ($before !== $after) {
            Audit::log($request, 'settings.changed', [
                'tenant'       => $tenant->id,
                'entity_type'  => 'settings',
                'entity_label' => 'Registro de clientes',
                'before'       => ['Los clientes crean su cuenta solos' => $before ? 'Sí' : 'No'],
                'after'        => ['Los clientes crean su cuenta solos' => $after ? 'Sí' : 'No'],
            ]);
        }

        return response()->json([
            'allow_customer_signup' => $after,
            'message'               => $after
                ? 'Listo: tus clientes ya pueden crear su cuenta solos con el código de empresa.'
                : 'Listo: los clientes ya no pueden crear su cuenta solos. Tu equipo los sigue registrando y dándoles acceso al portal.',
        ]);
    }

    public function regenerateCode(Request $request)
    {
        $tenant = $this->tenant($request);

        $request->validate([
            'confirm' => 'required|accepted',
        ], [
            'confirm.required' => 'Confirma que quieres cambiar el código de empresa.',
            'confirm.accepted' => 'Confirma que quieres cambiar el código de empresa.',
        ]);

        $old = (string) $tenant->code;
        $new = DB::transaction(function () use ($tenant) {
            $code = Tenant::generateCode();
            $tenant->forceFill(['code' => $code])->save();

            return $code;
        });

        Audit::log($request, 'settings.changed', [
            'tenant'       => $tenant->id,
            'entity_type'  => 'settings',
            'entity_label' => 'Código de empresa',
            'before'       => ['Código de empresa' => $old],
            'after'        => ['Código de empresa' => $new],
        ]);

        return response()->json([
            'code'    => $new,
            'message' => 'Listo: el código de empresa ahora es ' . $new . '. El anterior ya no sirve para crear cuentas ni para el kiosko ni el libro de reclamaciones.',
        ]);
    }
}
