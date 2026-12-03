<?php

use App\Exceptions\DomainRuleException;
use App\Support\ErrorLogs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    ErrorLogs::forget();
    Route::middleware('api')->prefix('api')->group(function () {
        Route::get('/prueba-base/falla', fn () => throw new RuntimeException('SQLSTATE[42P01] tabla rota en /var/www/app/Algo.php'));
        Route::get('/prueba-base/regla', fn () => throw DomainRuleException::rule('booking.min_notice', 'Esa cita necesita al menos 2 horas de anticipación.'));
        Route::get('/prueba-base/conflicto', fn () => response()->json(['message' => 'La caja ya está cerrada.', 'code' => 'CASH_CLOSED'], 409));
        Route::post('/prueba-base/validar', fn () => request()->validate(['nombre' => 'required']));
        Route::get('/prueba-base/bien', fn () => response()->json(['code' => 'ABC-1', 'ok' => true]));
    });
});

it('responde 401 en JSON al pedir el usuario sin sesión y sin cabecera JSON', function () {
    $response = $this->call('GET', '/api/user');

    expect($response->status())->toBe(401);
    expect($response->headers->get('Content-Type'))->toContain('application/json');
    expect($response->json('error.code'))->toBe('UNAUTHENTICATED');
    expect($response->json('message'))->toBe($response->json('error.message'));
});

it('devuelve un identificador de solicitud en cada respuesta y respeta el que llega', function () {
    $nuevo = $this->getJson('/api/prueba-base/bien');
    expect($nuevo->headers->get('X-Request-Id'))->toMatch('/^[0-9a-f-]{36}$/');

    $propio = $this->getJson('/api/prueba-base/bien', ['X-Request-Id' => 'abc12345-prueba']);
    expect($propio->headers->get('X-Request-Id'))->toBe('abc12345-prueba');

    $malo = $this->getJson('/api/prueba-base/bien', ['X-Request-Id' => '<script>']);
    expect($malo->headers->get('X-Request-Id'))->not->toBe('<script>');
});

it('no toca las respuestas correctas aunque traigan un campo code', function () {
    $this->getJson('/api/prueba-base/bien')->assertOk()->assertExactJson(['code' => 'ABC-1', 'ok' => true]);
});

it('envuelve los errores de validación con el formato del contrato y mantiene lo que la web ya lee', function () {
    $response = $this->postJson('/api/prueba-base/validar', []);

    $response->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION')
        ->assertJsonStructure(['message', 'errors' => ['nombre'], 'error' => ['code', 'message', 'errors' => ['nombre'], 'request_id']]);
    expect($response->json('error.request_id'))->toBe($response->headers->get('X-Request-Id'));
});

it('convierte las excepciones de dominio a su código y su estado', function () {
    $this->getJson('/api/prueba-base/regla')
        ->assertStatus(409)
        ->assertJsonPath('code', 'RULE_VIOLATION')
        ->assertJsonPath('error.code', 'RULE_VIOLATION')
        ->assertJsonPath('error.rule', 'booking.min_notice')
        ->assertJsonPath('error.message', 'Esa cita necesita al menos 2 horas de anticipación.');

    $this->getJson('/api/prueba-base/conflicto')->assertStatus(409)->assertJsonPath('error.code', 'CASH_CLOSED');
});

it('una dirección que no existe responde NOT_FOUND sin detalles internos', function () {
    $response = $this->getJson('/api/prueba-base/no-existe');

    $response->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    expect($response->json('message'))->not->toContain('route');
});

it('un error interno responde en español, sin detalles técnicos y queda registrado con su identificador', function () {
    config(['app.debug' => false]);

    $response = $this->getJson('/api/prueba-base/falla', ['X-Request-Id' => 'falla-1234567']);

    $response->assertStatus(500)->assertJsonPath('error.code', 'SERVER_ERROR')->assertJsonPath('error.request_id', 'falla-1234567');
    expect(json_encode($response->json()))->not->toContain('SQLSTATE')->not->toContain('.php');

    $row = DB::table('error_logs')->latest('last_seen_at')->first();
    expect(json_decode($row->sample, true)['request_id'])->toBe('falla-1234567');
});

it('envía el error a Sentry con su identificador cuando SENTRY_DSN está puesto y no hace nada sin clave', function () {
    config(['app.debug' => false]);
    Http::fake(['*' => Http::response(['id' => 'x'])]);

    $this->getJson('/api/prueba-base/falla')->assertStatus(500);
    Http::assertNothingSent();

    config(['services.sentry.dsn' => 'https://clave@o123.ingest.sentry.io/456']);
    $this->getJson('/api/prueba-base/falla', ['X-Request-Id' => 'sentry-1234567'])->assertStatus(500);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'o123.ingest.sentry.io/api/456/store')
        && $request['tags']['request_id'] === 'sentry-1234567');
});
