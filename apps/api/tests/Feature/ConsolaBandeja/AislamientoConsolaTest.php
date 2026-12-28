<?php

use App\Models\User;
use App\Support\PlatformInbox\Conversations;
use App\Support\Rls;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../Rls/helpers.php';

const CB_TABLES = ['platform_conversations', 'platform_conversation_notes', 'platform_contact_consents', 'platform_campaigns', 'platform_automations', 'platform_automation_runs', 'platform_messages'];

it('una empresa no ve ni escribe en las tablas de la plataforma, ni siquiera lo que habla de ella', function () {
    $co = $this->company();
    $row = Conversations::open('whatsapp', '51987000111', ['contact_name' => 'Dueño']);
    DB::table('platform_conversations')->where('id', $row->id)->update(['tenant_ref' => $co->tenant->id]);
    Conversations::record(Conversations::row($row->id), ['direction' => 'in', 'status' => 'received', 'body' => 'Hola']);
    DB::table('platform_contact_consents')->insert(['channel' => 'email', 'address' => 'a@b.test', 'granted' => true, 'source' => 'prueba']);

    appRole();

    try {
        Rls::tenant($co->tenant->id);

        foreach (CB_TABLES as $table) {
            expect(DB::table($table)->count())->toBe(0, $table);
        }

        expect(failsInsert(fn () => DB::table('platform_contact_consents')->insert(['channel' => 'email', 'address' => 'c@d.test', 'granted' => true, 'source' => 'x'])))->toBeTrue()
            ->and(DB::table('platform_conversations')->update(['contact_name' => 'x']))->toBe(0)
            ->and(DB::table('platform_messages')->delete())->toBe(0);

        Rls::platform();
        DB::statement("SELECT set_config('app.rls_bypass', 'on', false)");
    } finally {
        superRole();
    }

    Rls::bypass(fn () => expect(DB::table('platform_messages')->count())->toBe(1));
});

it('ningún usuario de un negocio entra a la bandeja, campañas ni automatizaciones de la plataforma', function () {
    $co = $this->company();
    $row = Conversations::open('whatsapp', '51987000111');

    foreach (["/api/admin/inbox", "/api/admin/inbox/{$row->id}", '/api/admin/inbox/settings', '/api/admin/inbox/waiting', '/api/admin/inbox/channels'] as $url) {
        cbAs($this, $co->owner)->getJson($url)->assertForbidden();
    }

    cbAs($this, $co->owner)->postJson("/api/admin/inbox/{$row->id}/messages", ['body' => 'Hola'])->assertForbidden();
});

it('las tablas de la plataforma tienen el candado encendido y forzado', function () {
    foreach (CB_TABLES as $table) {
        $flags = DB::selectOne('SELECT relrowsecurity AS on, relforcerowsecurity AS forced FROM pg_class WHERE relname = ?', [$table]);
        expect($flags->on)->toBeTrue($table)->and($flags->forced)->toBeTrue($table);
    }

    appRole();

    try {
        $this->artisan('db:aislamiento')->assertExitCode(0);
    } finally {
        superRole();
    }
});

it('la migración se deshace y se rehace', function () {
    $migration = require database_path('migrations/2026_12_27_1301_01_bandeja_y_campanas_de_la_plataforma.php');
    $migration->down();
    expect(DB::selectOne("SELECT to_regclass('platform_messages') AS t")->t)->toBeNull();
    $migration->up();
    expect(DB::table('platform_messages')->count())->toBe(0);
});
