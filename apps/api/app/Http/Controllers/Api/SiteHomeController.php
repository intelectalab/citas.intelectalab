<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\DemoPage;
use App\Support\HomePage;
use Illuminate\Http\Request;

class SiteHomeController extends Controller
{
    public function show()
    {
        return response()->json(HomePage::present());
    }

    public function update(Request $request)
    {
        $values = $request->validate([
            'landing'                  => 'required|array',
            'landing.title'            => 'required|string|max:120',
            'landing.highlight'        => 'nullable|string|max:80',
            'landing.description'      => 'nullable|string|max:300',
            'landing.primary_button'   => 'required|string|max:30',
            'landing.secondary_button' => 'required|string|max:30',
            'promo_enabled'            => 'boolean',
            'promo_text'               => 'nullable|required_if_accepted:promo_enabled|string|max:160',
            'promo_coupon'             => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/'],
            'sections'                 => 'present|array|max:40',
            'sections.*.id'            => 'required|string|max:30',
            'sections.*.on'            => 'required|boolean',
            'big_rubros'               => 'present|array|max:' . HomePage::BIG,
            'big_rubros.*'             => 'string|distinct|exists:business_types,slug',
            'rubros_title'             => 'required|string|max:120',
            'rubros_text'              => 'nullable|string|max:300',
            'pricing_title'            => 'required|string|max:120',
            'pricing_text'             => 'nullable|string|max:300',
            'home_texts'               => ['present', 'array:' . implode(',', array_keys(HomePage::TEXTS))],
            'home_texts.*.title'       => 'required|string|max:120',
            'home_texts.*.text'        => 'nullable|string|max:300',
        ], [
            'landing.title.required'            => 'Escribe el título de la portada.',
            'landing.primary_button.required'   => 'Escribe el texto del botón principal.',
            'landing.secondary_button.required' => 'Escribe el texto del segundo botón.',
            'promo_text.required_if_accepted'   => 'Escribe el texto de la barra de promoción o apágala.',
            'promo_coupon.regex'                => 'El cupón lleva solo letras, números y guiones.',
            'big_rubros.max'                    => 'Puedes destacar hasta ' . HomePage::BIG . ' rubros.',
            'home_texts.*.title.required'       => 'Escribe el título de la sección.',
        ]);
        HomePage::saveDraft($values);

        return $this->show();
    }

    public function discard()
    {
        HomePage::discard();

        return $this->show();
    }

    public function publish(Request $request)
    {
        abort_unless(HomePage::draft() !== null, 422, 'No hay cambios por publicar.');
        HomePage::publish($request->user()->id);
        Audit::log($request, 'web.home_published');

        return $this->show();
    }

    public function restore(Request $request, string $version)
    {
        abort_unless(HomePage::restore($version, $request->user()->id), 404, 'Esa versión ya no está guardada.');
        Audit::log($request, 'web.home_restored');

        return $this->show();
    }

    public function demo()
    {
        return response()->json(['values' => DemoPage::values()]);
    }

    public function saveDemo(Request $request)
    {
        DemoPage::save($request->validate(DemoPage::rules(), DemoPage::MESSAGES));
        Audit::log($request, 'web.demo_page_changed');

        return $this->demo();
    }

    public function restoreDemo(Request $request)
    {
        DemoPage::save(null);
        Audit::log($request, 'web.demo_page_changed', ['after' => ['textos' => 'originales']]);

        return $this->demo();
    }
}
