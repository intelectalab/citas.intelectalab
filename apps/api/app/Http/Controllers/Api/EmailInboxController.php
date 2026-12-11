<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\EmailInbox;
use App\Support\Rls;
use Illuminate\Http\Request;

class EmailInboxController extends Controller
{
    public function inbound(Request $request, string $token)
    {
        $secret = (string) config('services.inbound_mail.secret');

        abort_unless(EmailInbox::ready() && EmailInbox::inboundReady() && hash_equals($secret, $token), 404);

        $to = (string) ($request->input('to') ?? $request->input('recipient') ?? $request->input('To') ?? $request->input('OriginalRecipient') ?? '');
        $fromRaw = (string) ($request->input('from') ?? $request->input('sender') ?? $request->input('From') ?? '');
        $subject = $request->input('subject') ?? $request->input('Subject');
        $text = (string) ($request->input('text') ?? $request->input('body-plain') ?? $request->input('TextBody') ?? $request->input('stripped-text') ?? '');

        preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $fromRaw, $address);
        $name = trim((string) preg_replace('/<[^>]*>/', '', $fromRaw), " \"'") ?: null;

        if (empty($address[0]) || trim($text) === '') {
            return response()->json(['ok' => false, 'message' => 'Falta el remitente o el texto.'], 422);
        }

        return Rls::bypass(function () use ($to, $address, $name, $subject, $text) {
            $tenant = EmailInbox::tenantFrom($to);

            if (!$tenant) {
                return response()->json(['ok' => false, 'message' => 'No se reconoce a qué empresa va el correo.'], 404);
            }

            $message = EmailInbox::receive($tenant, $address[0], $name === $address[0] ? null : $name, is_string($subject) ? $subject : null, $text);

            return response()->json(['ok' => true, 'id' => $message->id]);
        });
    }
}
