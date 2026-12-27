<?php

namespace App\Support\Meta;

use App\Support\WhatsApp\CloudApiProvider;
use App\Support\WhatsApp\SendFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class GraphClient
{
    public const MEDIA_HOSTS = ['fbcdn.net', 'fbsbx.com', 'cdninstagram.com'];

    public function __construct(private readonly array $config)
    {
    }

    private function http()
    {
        return Http::withToken((string) ($this->config['token'] ?? ''))->acceptJson()->timeout(15)->connectTimeout(5);
    }

    private function url(string $path): string
    {
        return CloudApiProvider::base() . '/' . $path;
    }

    public static function failure(Response $response): SendFailed
    {
        $code = (string) ($response->json('error.code') ?? $response->status());
        $subcode = (string) ($response->json('error.error_subcode') ?? '');
        $message = match (true) {
            $code === '190'                         => 'Meta no aceptó el token de la página: venció o es incorrecto. Genera uno nuevo y guárdalo en Configuración → Mensajes.',
            $subcode === '2018278'                  => 'Pasaron más de 24 horas desde el último mensaje de la persona: Meta ya no deja responder.',
            in_array($code, ['10', '200', '3'], true) => 'A la página le faltan permisos de Meta para leer y responder mensajes.',
            $code === '551'                         => 'Esa persona ya no recibe mensajes de tu página.',
            in_array($code, ['4', '613', '80006'], true) => 'Meta pidió esperar porque se enviaron muchos mensajes seguidos. Inténtalo en unos minutos.',
            default                                 => 'Meta respondió con un error (' . $code . ').',
        };

        return new SendFailed($message, true, $code);
    }

    public function sendText(string $to, string $text): ?string
    {
        try {
            $response = $this->http()->post($this->url($this->config['page_id'] . '/messages'), [
                'recipient' => ['id' => $to], 'messaging_type' => 'RESPONSE', 'message' => ['text' => $text],
            ]);
        } catch (ConnectionException $e) {
            throw new SendFailed('No se pudo conectar con Meta. Inténtalo de nuevo en unos minutos.');
        }

        if ($response->failed()) {
            throw self::failure($response);
        }

        return $response->json('message_id');
    }

    public function name(string $channel, string $id): ?string
    {
        try {
            $response = $this->http()->timeout(5)->get($this->url(rawurlencode($id)), ['fields' => $channel === 'instagram' ? 'name,username' : 'first_name,last_name']);
        } catch (ConnectionException) {
            return null;
        }

        if ($response->failed()) {
            return null;
        }

        $name = $channel === 'instagram'
            ? ($response->json('name') ?: ($response->json('username') ? '@' . $response->json('username') : ''))
            : trim($response->json('first_name') . ' ' . $response->json('last_name'));

        return trim((string) $name) !== '' ? mb_substr(trim((string) $name), 0, 190) : null;
    }

    public function check(): array
    {
        try {
            $page = $this->http()->get($this->url($this->config['page_id']), ['fields' => 'name,instagram_business_account']);

            if ($page->failed()) {
                return ['ok' => false, 'message' => self::failure($page)->getMessage(), 'name' => null];
            }

            $name = (string) $page->json('name');
            $instagram = (string) ($page->json('instagram_business_account.id') ?? '');

            if (!empty($this->config['instagram_id']) && $instagram !== '' && $instagram !== $this->config['instagram_id']) {
                return ['ok' => false, 'message' => 'La cuenta de Instagram que escribiste no es la que está unida a esta página.', 'name' => $name];
            }

            $subscribed = $this->http()->post($this->url($this->config['page_id'] . '/subscribed_apps'), ['subscribed_fields' => 'messages']);
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => 'No se pudo conectar con Meta. Revisa que haya internet e inténtalo de nuevo.', 'name' => null];
        }

        if ($subscribed->failed() || !$subscribed->json('success')) {
            return ['ok' => false, 'message' => $subscribed->failed() ? self::failure($subscribed)->getMessage() : 'Meta reconoció la página, pero no aceptó avisarnos de los mensajes.', 'name' => $name];
        }

        return ['ok' => true, 'message' => "Conectado: los mensajes de la página {$name} llegarán a la bandeja.", 'name' => $name];
    }

    public static function safeMediaUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        foreach (self::MEDIA_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }

    public static function download(string $url): ?array
    {
        if (!self::safeMediaUrl($url)) {
            return null;
        }

        try {
            $file = Http::withoutRedirecting()->timeout(30)->connectTimeout(5)->get($url);
        } catch (ConnectionException) {
            return null;
        }

        return $file->successful() ? ['body' => $file->body(), 'mime' => (string) ($file->header('Content-Type') ?: 'application/octet-stream')] : null;
    }
}
