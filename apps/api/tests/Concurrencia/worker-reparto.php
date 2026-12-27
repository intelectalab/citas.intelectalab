<?php

use App\Models\Tenant;
use App\Support\Inbox\Share;
use App\Support\WhatsApp;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$job = json_decode((string) file_get_contents($argv[1]), true);
$app->make('db')->connection()->getPdo();
$tenant = Tenant::with('settings')->findOrFail($job['tenant']);
file_put_contents($argv[1] . '.ready', '1');
$limit = microtime(true) + 120;

while (!file_exists($job['go']) && microtime(true) < $limit) {
    usleep(500);
}

$done = [];

foreach ($job['conversations'] ?? [] as $id) {
    $done[] = Share::run($tenant, $id);
}

foreach ($job['messages'] ?? [] as $message) {
    $done[] = WhatsApp::inbound($tenant, $message['from'], null, $message['id'], ['type' => 'text', 'text' => ['body' => 'Hola']]) !== null;
}

echo json_encode(['status' => 200, 'body' => $done]);
