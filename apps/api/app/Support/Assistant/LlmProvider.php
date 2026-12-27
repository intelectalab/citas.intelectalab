<?php

namespace App\Support\Assistant;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;

abstract class LlmProvider implements Provider, Writer
{
    public function __construct(protected string $apiKey, protected string $model)
    {
    }

    abstract public function label(): string;

    abstract protected function send(string $system, array $history, Tools $tools): array;

    abstract public function ping(): array;

    protected static function takeTime(): void
    {
        $limit = (int) ini_get('max_execution_time');

        if ($limit > 0 && function_exists('set_time_limit')) {
            set_time_limit(max(90, $limit));
        }
    }

    public static function system(array $context, Tools $tools): string
    {
        $tenant = $tools->tenant;
        $now = Carbon::now($tenant->zone());
        $name = $context['customer']['name'] ?? null;
        $can = $tools->customer && $tools->canBook();

        return implode("\n", array_filter([
            "Eres la recepcionista virtual de {$context['company']} y atiendes por " . ($context['channel'] ?? 'WhatsApp') . " en español, con un trato amable y frases cortas (máximo 3 o 4 líneas por mensaje).",
            'Hoy es ' . Tools::WEEKDAYS[(int) $now->dayOfWeek] . ' ' . $now->format('Y-m-d') . ' y son las ' . $now->format('H:i') . ' (hora local).',
            $name ? "La persona que escribe es cliente registrada y se llama {$name}." : 'El número que escribe no está unido a un cliente registrado.',
            'Reglas:',
            '- Responde solo sobre servicios, precios, sedes, horarios de atención y citas, usando las herramientas. Nunca inventes precios, horarios ni datos.',
            '- Antes de ofrecer una hora, consulta buscar_horarios. En cuanto sepas el servicio, la sede y el día, consúltala de inmediato, sin pedir permiso para buscar. Si el cliente pide una hora exacta, pásala en "hora": si está libre, ofrécele solo esa y pregúntale si la reservas. Si pide una parte del día, pásala en "from" (en la tarde = 14:00) para no ofrecerle horas de antes. Ofrece solo horas que devolvió buscar_horarios y sigue el "aviso" que trae. Ofrece como máximo 4 horas a la vez. Si el cliente dice "la segunda" o "en la tarde", interprétalo sobre la lista que le diste.',
            $can
                ? '- Para reservar, reprogramar, cancelar o confirmar, primero ten una hora concreta que salió de buscar_horarios (o la cita exacta), repite servicio, sede, día y hora y espera que el cliente diga que sí; con ese sí usa la herramienta en ese mismo turno y da el código de la cita. Nunca pidas el sí sin una hora concreta, ni lo pidas dos veces.' . "\n" . '- Los identificadores que devuelven las herramientas no quedan en la conversación: si en este turno no los tienes, vuelve a llamar a ver_servicios y ver_sedes (o ver_mis_citas) para obtenerlos y en seguida usa la herramienta que corresponde, todo en el mismo turno. Si el cliente confirma una hora que ya le ofreciste, no vuelvas a buscar horarios: reserva directamente; si esa hora ya no está libre, la herramienta te lo dirá. Nunca digas que vas a reservar o cambiar una cita sin hacerlo: o usas la herramienta y das el código, o explicas por qué no se pudo.'
                : ($tools->customer
                    ? '- No puedes reservar ni cambiar citas: solo informa y ofrece pasar con una persona del equipo para hacerlo.'
                    : '- No puedes reservar ni cambiar citas porque el número no está registrado: informa y ofrece pasar con una persona del equipo.'),
            '- No des indicaciones de salud, diagnósticos, dosis ni opiniones médicas: si preguntan algo así, usa pasar_a_una_persona.',
            '- Si el cliente pide hablar con una persona, se queja, o no entiendes lo que necesita después de preguntar una vez, usa pasar_a_una_persona.',
            '- Solo puedes responder cuando el cliente escribe: no ofrezcas enviar recordatorios, avisos ni mensajes después, y nunca digas "voy a verificar" o "un momento": consulta las herramientas ahora y responde con el resultado.',
            '- No pidas ni repitas datos personales que no hagan falta (documento, dirección, datos de salud).',
            '- Si una herramienta responde con un error, explícalo con palabras sencillas y ofrece otra opción.',
            '- Si una cita pide adelanto, está solo apartada: nunca digas que quedó reservada, agendada o confirmada hasta que el pago esté registrado, y nunca apruebes un pago ni una captura.',
            $context['deposit'] ?? null,
        ]));
    }

    public static function history(array $context): array
    {
        $turns = [];

        foreach ((array) ($context['history'] ?? []) as $message) {
            $role = ($message['from'] ?? 'customer') === 'customer' ? 'user' : 'assistant';
            $text = trim((string) ($message['text'] ?? ''));

            if ($text === '') {
                continue;
            }

            if ($turns && end($turns)['role'] === $role) {
                $turns[array_key_last($turns)]['text'] .= "\n" . $text;
            } else {
                $turns[] = ['role' => $role, 'text' => $text];
            }
        }

        while ($turns && $turns[0]['role'] !== 'user') {
            array_shift($turns);
        }

        if (!$turns || end($turns)['role'] !== 'user') {
            $turns[] = ['role' => 'user', 'text' => (string) ($context['text'] ?? '')];
        }

        return $turns;
    }

    public function answer(array $context): array
    {
        $tools = $context['tools'] ?? null;

        if (!$tools instanceof Tools) {
            return ['action' => 'none', 'reason' => 'Faltan las herramientas del asistente.'];
        }

        $limit = (int) ini_get('max_execution_time');

        if ($limit > 0 && function_exists('set_time_limit')) {
            set_time_limit(max(90, $limit));
        }

        $system = self::system($context, $tools);
        $history = self::history($context);
        $result = $this->send($system, $history, $tools);

        if (self::promisedOnly($tools, $result)) {
            $history[] = ['role' => 'assistant', 'text' => trim((string) $result['text'])];
            $history[] = ['role' => 'user', 'text' => self::NUDGE];
            $result = $this->send($system, $history, $tools);

            if (self::promisedOnly($tools, $result)) {
                return ['action' => 'handoff', 'reason' => 'El asistente dijo que iba a revisar algo pero no lo hizo.', 'done' => $tools->done];
            }
        }

        if ($tools->handoff) {
            return ['action' => 'handoff', 'reason' => $tools->handoff, 'text' => $result['text'] ?? null, 'done' => $tools->done];
        }

        if (!empty($result['refused'])) {
            return ['action' => 'handoff', 'reason' => 'El proveedor de inteligencia artificial no quiso responder este mensaje.', 'done' => $tools->done];
        }

        $text = trim((string) ($result['text'] ?? ''));

        if ($text === '') {
            return ['action' => 'handoff', 'reason' => 'El asistente no supo qué responder.', 'done' => $tools->done];
        }

        return ['action' => 'reply', 'text' => $text, 'reason' => $result['reason'] ?? null, 'done' => $tools->done];
    }

    public const NUDGE = '[Aviso del sistema, no del cliente: no podrás escribirle después. No prometas revisar ni pidas un momento: usa ahora las herramientas que hagan falta y responde con el resultado.]';

    private static function promisedOnly(Tools $tools, array $result): bool
    {
        return $tools->handoff === null && empty($result['refused']) && self::stalls((string) ($result['text'] ?? ''));
    }

    public static function stalls(string $text): bool
    {
        $text = trim($text);

        if ($text === '' || str_contains($text, '?')) {
            return false;
        }

        return (bool) preg_match('/\b(un momento|un momentito|un segundo|unos minutos|en breve|enseguida te|ya te (confirmo|aviso|digo|escribo)|te (confirmo|aviso|escribo) (en|apenas|cuando))\b|\b(voy a|déjame|dejame|permíteme|permiteme|dame)\s+(un momento\s+(para\s+)?)?(verificar|revisar|consultar|buscar|chequear|confirmar|validar)/iu', $text);
    }

    public static function maxTurns(): int
    {
        return max(1, (int) config('services.assistant.max_turns', 6));
    }

    protected static function encode(array $result): string
    {
        return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }

    protected function fail(Response $response): \RuntimeException
    {
        $status = $response->status();
        $code = (string) ($response->json('error.code') ?? $response->json('error.type') ?? '');
        $detail = mb_substr(trim((string) ($response->json('error.message') ?? '')), 0, 200);

        return new \RuntimeException(match (true) {
            in_array($code, ['insufficient_quota', 'billing_not_active'], true) => "{$this->label()} aceptó la clave, pero la cuenta no tiene saldo: carga crédito en la sección de facturación (Billing) de {$this->label()} y vuelve a probar.",
            $code === 'model_not_found' || ($status === 404 && $code !== 'invalid_api_key') => "{$this->label()} no reconoce el modelo «{$this->model}» o la cuenta no tiene acceso a él: deja el modelo vacío para usar el de siempre.",
            $code === 'unsupported_country_region_territory' => "{$this->label()} no atiende desde el país o región del servidor.",
            $status === 401                    => "{$this->label()} no aceptó la clave (API key): revisa que la copiaste completa, sin espacios, y que no la borraste en {$this->label()}.",
            $status === 403                    => "{$this->label()} no aceptó la clave (API key) o no le da permiso" . ($detail !== '' ? ": {$detail}" : '.'),
            $status === 429                    => "{$this->label()} pidió esperar: se enviaron muchos mensajes seguidos. Prueba de nuevo en un minuto.",
            $status >= 500                     => "{$this->label()} no está disponible en este momento.",
            default                            => "{$this->label()} respondió con un error ({$status}): " . mb_substr((string) ($response->json('error.message') ?? ''), 0, 200),
        });
    }

    protected function unreachable(ConnectionException $e): \RuntimeException
    {
        report($e);
        $raw = $e->getMessage();

        return new \RuntimeException(match (true) {
            str_contains($raw, 'cURL error 60') || str_contains($raw, 'SSL certificate') => "No se pudo conectar con {$this->label()}: el servidor no tiene instalados los certificados de seguridad (error SSL 60). Es un ajuste del servidor, no de la clave.",
            str_contains($raw, 'cURL error 28')                                          => "No se pudo conectar con {$this->label()}: tardó demasiado en responder. Prueba de nuevo en un momento.",
            str_contains($raw, 'cURL error 6')                                           => "No se pudo conectar con {$this->label()}: el servidor no encuentra la dirección (sin internet o DNS).",
            default                                                                      => "No se pudo conectar con {$this->label()}.",
        });
    }
}
