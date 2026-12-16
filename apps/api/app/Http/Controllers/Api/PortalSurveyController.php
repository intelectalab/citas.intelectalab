<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ReviewPhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PortalSurveyController extends Controller
{
    public function index(Request $request)
    {
        $customer = $request->user();

        $tenant = $customer->tenant;

        if (!$tenant instanceof \App\Models\Tenant || !\App\Support\Surveys::available($tenant)) {
            return response()->json(['surveys' => []]);
        }

        $rows = DB::table('surveys as s')
            ->leftJoin('services as v', 'v.id', '=', 's.service_id')
            ->leftJoin('professionals as p', 'p.id', '=', 's.professional_id')
            ->where('s.tenant_id', $customer->tenant_id)->where('s.customer_id', $customer->id)
            ->whereIn('s.status', ['scheduled', 'sent'])->where('s.expires_at', '>', now()->toIso8601String())
            ->orderByDesc('s.created_at')->limit(3)
            ->get(['s.token', 'v.name as service', 'p.display_name as professional']);

        return response()->json(['surveys' => $rows->map(fn ($row) => [
            'url'          => '/encuesta/' . $row->token,
            'service'      => $row->service,
            'professional' => $row->professional,
        ])->values()]);
    }

    public function consent(Request $request, string $survey)
    {
        $customer = $request->user();
        $validated = $request->validate(['consent' => 'required|boolean']);
        $row = DB::table('surveys')->where('tenant_id', $customer->tenant_id)->where('customer_id', $customer->id)->where('id', $survey)->where('status', 'answered')->first();
        abort_unless($row !== null, 404, 'No encontramos esa reseña.');
        abort_if($validated['consent'] && $row->comment === null, 422, 'Esta calificación no tiene comentario para mostrar.');

        DB::table('surveys')->where('id', $row->id)->update($validated['consent']
            ? ['publish_consent' => true, 'updated_at' => now()]
            : ['publish_consent' => false, 'published' => false, 'updated_at' => now()]);
        \App\Support\Marketplace::touch($customer->tenant_id);

        return response()->json(['message' => $validated['consent'] ? 'Tu reseña se puede mostrar.' : 'Listo: tu reseña ya no se mostrará al público.']);
    }

    public function photo(Request $request, string $survey)
    {
        $row = $this->own($request, $survey);
        abort_unless((bool) $row->photo_path && \App\Support\Files::disk()->exists($row->photo_path), 404, 'Esta reseña no tiene foto.');

        return \App\Support\Files::serve($row->photo_path, ['Cache-Control' => 'private, no-store']);
    }

    public function uploadPhoto(Request $request, string $survey)
    {
        $row = $this->own($request, $survey);
        $validated = $request->validate(['photo' => 'required|' . ReviewPhoto::RULE], ['photo.required' => 'Elige una foto.'] + ReviewPhoto::MESSAGES);
        abort_unless($row->comment !== null && (bool) $row->publish_consent, 422, 'Para agregar una foto, primero deja que tu reseña se muestre.');
        ReviewPhoto::save($request->user()->tenant_id, $row, $validated['photo']);

        return response()->json(['message' => 'Foto agregada a tu reseña.'], 201);
    }

    public function removePhoto(Request $request, string $survey)
    {
        ReviewPhoto::remove($request->user()->tenant_id, $this->own($request, $survey));

        return response()->json(['message' => 'Listo: quitamos la foto de tu reseña.']);
    }

    private function own(Request $request, string $survey): object
    {
        $customer = $request->user();
        $row = DB::table('surveys')->where('tenant_id', $customer->tenant_id)->where('customer_id', $customer->id)->where('id', $survey)->where('status', 'answered')->first();
        abort_unless($row !== null, 404, 'No encontramos esa reseña.');

        return $row;
    }
}
