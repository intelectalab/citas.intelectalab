<?php

use App\Exceptions\WalletException;
use App\Models\Tenant;
use App\Support\MessageWallet;
use App\Support\PlanBilling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$job = json_decode((string) file_get_contents($argv[1]), true);
$app->make('db')->connection()->getPdo();
$tenant = Tenant::findOrFail($job['tenant']);
file_put_contents($argv[1] . '.ready', '1');
$limit = microtime(true) + 120;

while (!file_exists($job['go']) && microtime(true) < $limit) {
    usleep(500);
}

try {
    $body = match ($job['op']) {
        'reserve' => MessageWallet::reserve($tenant, 'email', 'marketing', $job['count'] ?? 1, $job['options'] ?? []),
        'settle'  => MessageWallet::settle($job['charge']),
        'release' => MessageWallet::release($job['charge']),
        'topup'   => MessageWallet::topup($tenant->id, $job['amount'], $job['payment']),
        'webhook' => (function () use ($job) {
            Http::fake(fn () => Http::response($job['remote']));

            return PlanBilling::webhook(Request::create('/x', 'POST', ['type' => 'charge.creation.succeeded', 'data' => json_encode(['object' => 'charge', 'id' => $job['remote']['id']])]), 'culqi');
        })(),
    };
    echo json_encode(['status' => 200, 'body' => $body]);
} catch (WalletException $e) {
    echo json_encode(['status' => 422, 'body' => ['code' => $e->reason, 'message' => $e->getMessage()]]);
} catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
    echo json_encode(['status' => $e->getStatusCode(), 'body' => ['message' => $e->getMessage()]]);
}
