<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Tenant;
use App\Support\AccountSecurity;
use App\Support\PasswordRule;
use App\Support\PlatformMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class RegisterCustomerController extends Controller
{
    public function register(Request $request)
    {
        $validated = $request->validate([
            'tenant_code' => 'required|digits:' . Tenant::CODE_LENGTH,
            'first_name'  => 'required|string|max:100',
            'last_name'   => 'required|string|max:100',
            'email'       => 'required|email|max:190',
            'password'    => PasswordRule::rules(72),
            'phone'       => 'nullable|string|max:30',
            'accept_privacy' => 'accepted',
        ], [
            'accept_privacy.accepted' => 'Para crear tu cuenta, acepta la política de privacidad de la empresa.',
        ] + PasswordRule::messages('password', 'Escribe una contraseña.'));

        $tenant = Tenant::with('settings')
            ->where('code', $validated['tenant_code'])
            ->where('status', 'active')
            ->first();

        if (!$tenant || $tenant->settings?->allow_customer_signup === false) {
            return response()->json([
                'message' => 'El código de empresa no es válido.',
                'errors'  => ['tenant_code' => ['El código de empresa no es válido.']],
            ], 422);
        }

        $email = trim($validated['email']);

        $existing = Customer::where('tenant_id', $tenant->id)
            ->whereRaw('lower(email) = ?', [mb_strtolower($email)])
            ->first();

        $byCode = AccountSecurity::ready() && PlatformMail::ready();

        if ($existing && !$byCode) {
            return response()->json([
                'message' => 'Ya estás registrado en esta empresa. Ingresa con tu correo y tu contraseña; si es tu primer ingreso, tu contraseña es tu número de documento.',
            ], 409);
        }

        if ($existing && !$existing->password_hash && $existing->portal_enabled !== false && AccountSecurity::inviteCustomer($existing, $tenant)) {
            return response()->json([
                'message'      => 'Ya estabas registrado en esta empresa. Te enviamos a ' . PlatformMail::mask($existing->email) . ' un enlace para crear tu contraseña.',
                'invite_sent'  => true,
            ], 202);
        }

        if ($existing) {
            return self::checkEmail($request, $existing);
        }

        return DB::transaction(function () use ($request, $validated, $tenant, $email, $byCode) {
            $customer = Customer::create([
                'tenant_id'  => $tenant->id,
                'first_name' => $validated['first_name'],
                'last_name'  => $validated['last_name'],
                'email'      => $email,
                'phone'      => \App\Support\Phones::normalize($validated['phone'] ?? null, \App\Support\Phones::prefixFor($tenant)) ?? ($validated['phone'] ?? null),
            ]);

            \App\Http\Controllers\Api\PortalController::acceptPrivacy($tenant->id, $customer->id, 'portal_signup');

            $customer->forceFill([
                'password_hash'        => Hash::make($validated['password']),
                'must_change_password' => false,
                'password_changed_at'  => now(),
                'last_login_at'        => now(),
            ] + ($byCode && AccountSecurity::locksReady() ? ['verify_email_on_login' => true] : []))->save();

            if ($byCode) {
                return self::checkEmail($request, $customer);
            }

            $token = $customer->createToken('auth_token')->plainTextToken;

            return response()->json([
                'message'      => 'Cuenta creada con éxito',
                'access_token' => $token,
                'token_type'   => 'Bearer',
                'user'         => LoginController::sessionUser($customer),
            ], 201);
        });
    }

    private static function checkEmail(Request $request, Customer $customer)
    {
        $challenge = AccountSecurity::challenge($request, $customer);

        return response()->json($challenge + [
            'message' => 'Te enviamos un código a ' . $challenge['email_hint'] . '. Escríbelo para entrar a tu cuenta.',
        ], 202);
    }
}
