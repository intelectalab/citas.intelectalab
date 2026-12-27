<?php

namespace App\Support\Inbox;

use App\Models\Tenant;
use App\Support\AppointmentFlow;
use App\Support\Assistant;
use App\Support\Currency;
use App\Support\CustomerTransfers;
use App\Support\Files;
use App\Support\PaymentLinks;
use App\Support\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChatDeposits
{
    public const VOUCHER_MIMES = ['image/jpeg' => 'jpeg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public const NO_NUMBER = 'Por chat, sin número';

    public static function waiting(string $tenantId, ?string $customerId): ?object
    {
        return $customerId ? DB::table('payment_links')->where('tenant_id', $tenantId)->where('customer_id', $customerId)->where('purpose', 'deposit')
            ->where(fn ($q) => $q->whereIn('status', ['review', 'confirming'])->orWhere(fn ($w) => $w->where('status', 'pending')->where('expires_at', '>', now())))
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('created_at')->first() : null;
    }

    public static function wallets(string $tenantId, ?string $branchId): array
    {
        return CustomerTransfers::enabled($tenantId)
            ? array_values(array_filter(CustomerTransfers::methods($tenantId, $branchId), fn ($m) => in_array($m['method'], ['yape', 'plin'], true) && !empty($m['phone'])))
            : [];
    }

    public static function walletText(string $tenantId, ?string $branchId): string
    {
        $wallets = array_map(fn ($m) => CustomerTransfers::METHODS[$m['method']] . ' al ' . $m['phone'] . (!empty($m['holder']) ? " (a nombre de {$m['holder']})" : ''), self::wallets($tenantId, $branchId));

        return $wallets ? 'También puedes pagar por ' . implode(' o por ', $wallets) . ' y enviarme la captura por este mismo chat: el equipo la revisa y te avisa.' : '';
    }

    public static function text(object $link): string
    {
        if ($link->status !== 'pending') {
            return 'Ya recibimos tu pago o tu captura y se está revisando. Tu cita todavía no está confirmada: te avisamos apenas se apruebe.';
        }

        return Assistant::depositText([
            'amount' => (float) $link->amount, 'currency' => $link->currency, 'url' => PaymentLinks::url($link->token), 'token' => $link->token,
            'minutes' => max(1, (int) ceil(now()->diffInSeconds(Carbon::parse($link->expires_at), false) / 60)),
        ]);
    }

    public static function claims(string $text): bool
    {
        $plain = Assistant::plain($text);
        $plain = (string) preg_replace('/\b(no|aun no|todavia no|sin|falta|para|antes de|hasta)\b[^.!?\n]{0,60}?\b(reserva|confirma|agenda|separa)\w*/u', ' ', $plain);

        return (bool) preg_match('/\b(reservad|confirmad|agendad|separad)[oa]s?\b|\b(reserve|agende|confirme|separe) tu\b|\btu (cita|reserva) (ya )?(esta|quedo|queda) (lista|hecha)\b|\bte esperamos\b/u', $plain);
    }

    public static function guard(Tenant $tenant, object $conversation, string $text): string
    {
        $link = self::waiting($tenant->id, $conversation->customer_id);

        if (!$link) {
            return $text;
        }

        if (self::claims($text)) {
            $other = DB::table('appointments')->where('tenant_id', $tenant->id)->where('customer_id', $conversation->customer_id)
                ->where('starts_at', '>=', now()->toIso8601String())->whereNotIn('status', [AppointmentFlow::CANCELLED, AppointmentFlow::COMPLETED])->exists();

            return $other ? trim($text) . "\n\nSobre la cita que falta pagar: " . self::text($link) : self::text($link);
        }

        $url = PaymentLinks::url($link->token);

        return $link->status === 'pending' && !str_contains($text, $url) && preg_match('/\b(adelanto|pag(o|a|ar|ue|ues|alo)|yape|plin|enlace|link)\b/u', Assistant::plain($text))
            ? trim($text) . "\n\nEnlace para pagar el adelanto: {$url}"
            : $text;
    }

    public static function prompt(Tenant $tenant, ?string $customerId): ?string
    {
        $link = self::waiting($tenant->id, $customerId);

        if (!$link) {
            return null;
        }

        $amount = Currency::format((float) $link->amount, $link->currency);

        return $link->status === 'pending'
            ? "- El cliente tiene un horario apartado que espera un adelanto de {$amount}. NO está reservado ni confirmado hasta que se registre el pago. Enlace: " . PaymentLinks::url($link->token) . '. ' . self::walletText($tenant->id, $link->branch_id) . ' Nunca des un pago por bueno ni apruebes capturas: las revisa el equipo.'
            : "- El cliente ya mandó el pago o la captura de su adelanto de {$amount} y el equipo lo está revisando. La cita NO está confirmada todavía. Nunca apruebes pagos.";
    }

    private static function method(object $conversation, object $row, array $methods): array
    {
        $said = Assistant::plain($row->body . ' ' . DB::table('whatsapp_messages')->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('created_at')->orderByDesc('id')->limit(4)->pluck('body')->implode(' '));

        return collect($methods)->first(fn ($m) => str_contains($said, $m['method']))
            ?? collect($methods)->first(fn ($m) => $m['method'] !== 'transfer') ?? $methods[0];
    }

    public static function voucher(Tenant $tenant, object $conversation, object $row): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $row->media_mime)[0]));

        if (!isset(self::VOUCHER_MIMES[$mime]) || !$conversation->customer_id || !Assistant::enabled($tenant)) {
            return null;
        }

        $link = self::waiting($tenant->id, $conversation->customer_id);

        if (!$link || $link->status !== 'pending') {
            return null;
        }

        $methods = CustomerTransfers::enabled($tenant->id) ? CustomerTransfers::methods($tenant->id, $link->branch_id) : [];

        if (!$methods) {
            return null;
        }

        try {
            CustomerTransfers::submit($link->token, [
                'method_id'        => self::method($conversation, $row, $methods)['id'],
                'operation_number' => self::NO_NUMBER,
                'paid_on'          => now($tenant->zone())->toDateString(),
                'voucher'          => 'data:image/' . self::VOUCHER_MIMES[$mime] . ';base64,' . base64_encode((string) Files::disk()->get($row->media_path)),
            ]);
        } catch (\Throwable $e) {
            $reason = $e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : 'No se pudo registrar la captura.';
            Assistant::handoff($tenant, $conversation, 'Mandó una captura de pago que no se pudo registrar: ' . $reason, true);

            return 'handoff';
        }

        Notes::event($conversation, 'La captura del adelanto quedó en «Comprobantes por revisar». Nadie la ha aprobado todavía.');

        if ($conversation->status !== 'needs_human' && WhatsApp::windowOpen($conversation)) {
            WhatsApp::reply($tenant, $conversation, 'Recibimos tu captura. El equipo la va a revisar ' . CustomerTransfers::config($tenant->id)['review_text'] . '. Tu horario sigue apartado, pero la cita todavía no está confirmada: te avisamos apenas se apruebe el pago.', null, true);
            DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['unread' => 0]);
        }

        return 'review';
    }
}
