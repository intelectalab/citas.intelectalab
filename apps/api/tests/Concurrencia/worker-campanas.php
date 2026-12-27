<?php

use App\Models\Tenant;
use App\Support\CampaignSender;
use App\Support\Rls;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$job = json_decode((string) file_get_contents($argv[1]), true);
$app->make('db')->connection()->getPdo();
Http::fake(fn () => Http::response(['messageId' => uniqid('correo-', true)], 201));
file_put_contents($argv[1] . '.ready', '1');
$limit = microtime(true) + 120;

while (!file_exists($job['go']) && microtime(true) < $limit) {
    usleep(500);
}

Rls::asTenant($job['tenant'], function () use ($job) {
    CampaignSender::dispatch(Tenant::findOrFail($job['tenant']), DB::table('marketing_campaigns')->where('id', $job['campaign'])->first());
});
echo json_encode(['status' => 200, 'body' => DB::table('marketing_campaigns')->where('id', $job['campaign'])->value('status')]);
