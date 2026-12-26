<?php

use App\Models\User;
use App\Support\PlatformWhatsApp;
use App\Support\SignupGuard;
use App\Support\WebLeads;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

if (!function_exists('crmUser')) {
    function crmUser(string $name = 'Ana', bool $support = false): User
    {
        $user = User::forceCreate([
            'id' => (string) Str::uuid(), 'first_name' => $name, 'last_name' => 'Equipo', 'email' => Str::lower($name) . '.' . Str::lower(Str::random(6)) . '@plataforma.test',
            'password_hash' => bcrypt('clave-de-prueba-123'), 'status' => 'active', 'tenant_id' => null,
        ]);

        if ($support) {
            DB::table('user_roles')->insert(['tenant_id' => null, 'user_id' => $user->id, 'role_id' => DB::table('roles')->where('slug', 'saas_support')->value('id')]);
        }

        return $user;
    }

    function crmLead(array $values = []): string
    {
        return WebLeads::create($values + ['name' => 'Rosa Quispe', 'phone' => '987654321', 'business' => 'Barbería Norte', 'business_type' => 'salon', 'source' => 'manual', 'stage' => 'new']);
    }

    function crmRow(string $id): object
    {
        return DB::table('web_leads')->where('id', $id)->first();
    }

    function crmCoupon(array $values = []): string
    {
        $id = (string) Str::uuid();
        DB::table('saas_coupons')->insert($values + ['id' => $id, 'code' => 'FERIA20', 'percent_off' => 20, 'months' => 3, 'max_uses' => 10, 'used' => 0, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    function crmSignup($test, array $extra = [])
    {
        app('auth')->forgetGuards();
        TestCase::forgetCaches();

        return $test->postJson('/api/register-tenant', $extra + [
            'ruc' => '20123456786', 'company_name' => 'Spa Nuevo ' . Str::upper(Str::random(4)), 'department' => 'Lima',
            'first_name' => 'Rosa', 'last_name' => 'Quispe', 'email' => 'rosa.' . Str::lower(Str::random(6)) . '@correo.test',
            'password' => 'Clave-segura-123', 'accept_terms' => true, 'plan_id' => TestCase::PLAN_PROFESIONAL,
            'form_token' => SignupGuard::token(now()->subMinute()),
        ]);
    }

    function crmWhatsApp(array $templates = []): void
    {
        PlatformWhatsApp::save(['provider' => 'simulated', 'templates' => $templates]);
        PlatformWhatsApp::forget();
    }

    function crmIncoming(string $lead, string $body = 'Hola, quiero información'): void
    {
        WebLeads::event($lead, 'whatsapp', null, null, $body, null, ['direction' => 'in']);
    }
}
