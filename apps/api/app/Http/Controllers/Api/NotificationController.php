<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use App\Support\Notifier;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        if ((!$user->tenant_id && !$user->isPlatformUser()) || !Notifier::available()) {
            return response()->json(['unread' => 0, 'total' => 0, 'items' => []]);
        }

        if (!$user->tenant_id && \Illuminate\Support\Facades\Cache::add('complaint-notices:platform', 1, 900)) {
            \App\Support\Complaints::notices(null);
        }

        $validated = $request->validate([
            'unread' => 'nullable|boolean',
            'limit'  => 'nullable|integer|min:1|max:300',
        ]);

        if ($user->tenant) {
            Notifier::upcomingAbsences($user->tenant);
            \App\Support\DueNotices::run($user->tenant);
            \App\Support\Confirmations::process($user->tenant);
            \App\Support\Waitlist::advance($user->tenant);
            \App\Support\Messaging::generate($user->tenant);
            \App\Support\Announcements::deliver($user);

            if (\App\Support\Messaging::ready() && \App\Support\Messaging::due($user->tenant_id)->exists()) {
                \App\Support\Messaging::kick($user->tenant_id);
            }
        }

        $mine = fn () => $this->mine($user);
        $timezone = $user->tenant?->timezone ?: 'America/Lima';

        $items = $mine()
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('created_at')
            ->limit($validated['limit'] ?? 30)
            ->get()
            ->map(fn (UserNotification $n) => [
                'id'          => $n->id,
                'type'        => $n->type,
                'title'       => $n->title,
                'body'        => $n->body,
                'link'        => $n->link,
                'entity_type' => $n->entity_type,
                'entity_id'   => $n->entity_id,
                'read'        => $n->read_at !== null,
                'created_at'  => $n->created_at->copy()->setTimezone($timezone)->format('Y-m-d\TH:i'),
                'seconds_ago' => (int) $n->created_at->diffInSeconds(now(), true),
            ]);

        return response()->json([
            'unread' => $mine()->whereNull('read_at')->count(),
            'total'  => $mine()->count(),
            'items'  => $items,
        ]);
    }

    public function settings(Request $request)
    {
        $user = $request->user();
        abort_unless($user->tenant_id !== null, 404);

        return response()->json(Notifier::settingsOf($user));
    }

    public function saveSettings(Request $request)
    {
        $user = $request->user();
        abort_unless($user->tenant_id !== null, 404);
        abort_unless(Notifier::personalReady(), 422, 'Falta actualizar la base de datos para guardar qué avisos recibes.');

        $validated = $request->validate([
            'categories'   => 'sometimes|array',
            'categories.*' => 'nullable|boolean',
            'emails'       => 'sometimes|array',
            'emails.*'     => 'nullable|boolean',
            'absence_days' => 'sometimes|nullable|integer|min:0|max:30',
        ], [
            'absence_days.max' => 'Elige hasta 30 días de anticipación.',
        ]);

        $saved = $user->getAttribute('notice_settings');
        $current = is_array($saved) ? $saved : [];
        $on = $current['on'] ?? [];

        foreach ($validated['categories'] ?? [] as $key => $value) {
            if (!isset(Notifier::CATEGORIES[$key])) {
                continue;
            }

            if ($value === null) {
                unset($on[$key]);
            } else {
                $on[$key] = (bool) $value;
            }
        }

        $email = $current['email'] ?? [];

        foreach ($validated['emails'] ?? [] as $key => $value) {
            if (!isset(Notifier::CATEGORIES[$key])) {
                continue;
            }

            if ($value === null) {
                unset($email[$key]);
            } else {
                $email[$key] = (bool) $value;
            }
        }

        $settings = ['on' => (object) $on, 'email' => (object) $email];

        if (array_key_exists('absence_days', $validated)) {
            if ($validated['absence_days'] !== null) {
                $settings['absence_days'] = (int) $validated['absence_days'];
            }
        } elseif (isset($current['absence_days'])) {
            $settings['absence_days'] = $current['absence_days'];
        }

        $user->forceFill(['notice_settings' => $settings])->save();

        return response()->json(Notifier::settingsOf($user->refresh()) + ['message' => 'Listo: se guardó qué avisos recibes.']);
    }

    private function mine($user)
    {
        return UserNotification::where('user_id', $user->id)
            ->when($user->tenant_id, fn ($q) => $q->where('tenant_id', $user->tenant_id), fn ($q) => $q->whereNull('tenant_id'));
    }

    public function read(Request $request, string $notification)
    {
        $user = $request->user();

        $this->mine($user)
            ->whereNull('read_at')
            ->findOrFail($notification)
            ->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function readAll(Request $request)
    {
        $user = $request->user();

        if (($user->tenant_id || $user->isSaasAdmin()) && Notifier::available()) {
            $this->mine($user)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }
}
