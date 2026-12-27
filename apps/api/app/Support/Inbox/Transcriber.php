<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Support\Assistant;
use App\Support\Files;
use App\Support\IntegrationLog;
use Illuminate\Support\Facades\Http;

class Transcriber
{
    public const MAX_BYTES = 4 * 1024 * 1024;

    public const MAX_CHARS = 2000;

    private const EXTENSIONS = ['ogg' => 'ogg', 'mpeg' => 'mp3', 'mp3' => 'mp3', 'mp4' => 'mp4', 'm4a' => 'm4a', 'wav' => 'wav', 'webm' => 'webm'];

    public static function key(Tenant $tenant): ?string
    {
        foreach ([Assistant::tenantConfig($tenant->id), Assistant::platformConfig()] as $config) {
            if (($config['provider'] ?? null) === 'openai') {
                return (string) $config['api_key'];
            }
        }

        return filled(config('services.assistant.transcribe_key')) ? (string) config('services.assistant.transcribe_key') : null;
    }

    private static function extension(string $mime): ?string
    {
        foreach (self::EXTENSIONS as $part => $extension) {
            if (str_contains($mime, $part)) {
                return $extension;
            }
        }

        return null;
    }

    public static function run(Tenant $tenant, object $row): array
    {
        $key = self::key($tenant);

        if (!$key) {
            return ['reason' => 'Mandó un audio y no hay una clave para pasarlo a texto: escúchalo y responde tú.'];
        }

        if (!$row->media_path || !Files::disk()->exists($row->media_path)) {
            return ['reason' => 'Mandó un audio que no se pudo descargar: pídele que lo repita o que escriba.'];
        }

        if (Files::disk()->size($row->media_path) > self::MAX_BYTES) {
            return ['reason' => 'Mandó un audio muy largo: escúchalo y responde tú.'];
        }

        $extension = self::extension((string) $row->media_mime);

        if (!$extension) {
            return ['reason' => 'Mandó un audio en un formato que no se puede pasar a texto: escúchalo y responde tú.'];
        }

        try {
            $response = Http::withToken($key)->acceptJson()->timeout(45)->connectTimeout(8)
                ->attach('file', (string) Files::disk()->get($row->media_path), "audio.{$extension}")
                ->post(rtrim((string) config('services.assistant.openai_url'), '/') . '/v1/audio/transcriptions', [
                    'model' => (string) config('services.assistant.transcribe_model'), 'language' => 'es', 'response_format' => 'json',
                ]);
        } catch (\Throwable $e) {
            IntegrationLog::write($tenant->id, 'ai', 'openai', 'media', false, 'No se pudo conectar para pasar el audio a texto.');

            return ['reason' => 'Mandó un audio y no se pudo pasar a texto: escúchalo y responde tú.'];
        }

        $text = trim((string) $response->json('text'));

        if ($response->failed()) {
            IntegrationLog::write($tenant->id, 'ai', 'openai', 'media', false, "Pasar el audio a texto falló ({$response->status()}).");

            return ['reason' => 'Mandó un audio y no se pudo pasar a texto: escúchalo y responde tú.'];
        }

        if (mb_strlen($text) > self::MAX_CHARS) {
            return ['reason' => 'Mandó un audio muy largo: escúchalo y responde tú.'];
        }

        return preg_match('/\p{L}{2,}|\d/u', $text) ? ['text' => $text] : ['reason' => 'Mandó un audio que no se entiende: escúchalo y responde tú.'];
    }
}
