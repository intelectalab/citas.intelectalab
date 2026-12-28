<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Support\Audit;
use App\Support\Currency;
use App\Support\OnlineGiftCards;
use App\Support\Person;
use Illuminate\Http\Request;

class PortalGiftCardController extends Controller
{
    use ResolvesTenant;

    private const NO_LINKS = 'not_regex:~(https?:|www\.|://|[a-z0-9]\.(?:com|net|org|pe|info|xyz|link|io|co)\b|[<>\[\]])~i';

    private function customer(Request $request): Customer
    {
        $customer = $request->getUserResolver()();
        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }

    public function index(Request $request)
    {
        $tenant = $this->currentTenant($request);
        $customer = $this->customer($request);

        return response()->json([
            'offer'       => OnlineGiftCards::offer($tenant),
            'sender_name' => Person::name($customer),
            'bought'      => OnlineGiftCards::boughtBy($tenant, $customer->id),
        ]);
    }

    public function buy(Request $request)
    {
        $tenant = $this->currentTenant($request);
        $customer = $this->customer($request);
        $today = now($tenant->zone())->toDateString();
        $last = now($tenant->zone())->addDays(OnlineGiftCards::MAX_DAYS_AHEAD)->toDateString();
        $days = 'Elige un día desde hoy hasta dentro de ' . OnlineGiftCards::MAX_DAYS_AHEAD . ' días.';
        $data = $request->validate([
            'amount'          => 'required|numeric|min:1|max:99999999',
            'sender_name'     => ['required', 'string', 'max:80', self::NO_LINKS],
            'recipient_name'  => ['required', 'string', 'max:80', self::NO_LINKS],
            'recipient_email' => 'required|email|max:250',
            'message'         => ['nullable', 'string', 'max:200', self::NO_LINKS],
            'deliver_on'      => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$today}", "before_or_equal:{$last}"],
        ], [
            'amount.required'          => 'Elige el monto.',
            'sender_name.required'     => 'Escribe de parte de quién va.',
            'recipient_name.required'  => 'Escribe para quién es.',
            'recipient_email.required' => 'Escribe el correo de quien la recibe.',
            'recipient_email.email'    => 'Escribe un correo válido.',
            'message.max'              => 'El mensaje puede tener hasta 200 letras.',
            'not_regex'                => 'No se permiten enlaces ni símbolos raros aquí.',
            'deliver_on.date_format'     => $days,
            'deliver_on.after_or_equal'  => $days,
            'deliver_on.before_or_equal' => $days,
        ]);

        $result = OnlineGiftCards::buy($tenant, $customer, $data);

        if (!$result['reused']) {
            Audit::log($request, 'gift_card.online_started', [
                'tenant' => $tenant->id, 'entity_type' => 'sale', 'entity_id' => $result['sale']->id, 'entity_label' => $result['sale']->code, 'branch_id' => $result['sale']->branch_id,
                'after'  => array_filter(['amount' => Currency::format((float) $result['sale']->total, $result['sale']->currency ?? Currency::of($tenant)), 'recipient' => $data['recipient_name'], 'deliver_on' => $data['deliver_on'] ?? null]),
            ]);
        }

        unset($result['sale']);

        return response()->json($result, $result['reused'] ? 200 : 201);
    }

    public function resend(Request $request, string $giftCard)
    {
        $tenant = $this->currentTenant($request);
        $customer = $this->customer($request);
        $email = $request->validate(['recipient_email' => 'required|email|max:250'], ['recipient_email.required' => 'Escribe el correo de quien la recibe.', 'recipient_email.email' => 'Escribe un correo válido.'])['recipient_email'];
        $card = OnlineGiftCards::resend($tenant, $giftCard, $email, $customer->id);
        Audit::log($request, 'gift_card.resent', ['tenant' => $tenant->id, 'entity_type' => 'gift_card', 'entity_id' => $card->id, 'after' => ['recipient' => $card->recipient_name]]);

        return $this->index($request);
    }
}
