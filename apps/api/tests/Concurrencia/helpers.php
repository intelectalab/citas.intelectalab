<?php

use Illuminate\Support\Str;

function aLaVez(array $jobs, string $worker = 'worker.php'): array
{
    $dir = storage_path('framework/testing/concurrencia-' . Str::random(8));
    @mkdir($dir, 0777, true);
    $go = $dir . DIRECTORY_SEPARATOR . 'go';
    $procs = [];

    foreach (array_values($jobs) as $i => $job) {
        $file = $dir . DIRECTORY_SEPARATOR . "job-{$i}.json";
        file_put_contents($file, json_encode($job + ['go' => $go]));
        $pipes = [];
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', __DIR__ . DIRECTORY_SEPARATOR . $worker, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());
        $procs[] = [$process, $pipes, $file];
    }

    $limit = microtime(true) + 120;

    while (microtime(true) < $limit && collect($procs)->contains(fn ($p) => !file_exists($p[2] . '.ready'))) {
        usleep(20000);
    }

    file_put_contents($go, '1');
    $results = [];

    foreach ($procs as [$process, $pipes, $file]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $decoded = json_decode(trim((string) $out), true);

        if (!is_array($decoded)) {
            throw new RuntimeException('Un proceso paralelo no respondió: ' . mb_substr($out . ' ' . $err, 0, 2000));
        }

        $results[] = $decoded;
    }

    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);

    return $results;
}

function estados(array $results): array
{
    $codes = array_map(fn ($r) => $r['status'], $results);
    sort($codes);

    return $codes;
}
