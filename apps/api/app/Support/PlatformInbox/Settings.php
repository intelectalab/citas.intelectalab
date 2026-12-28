<?php

namespace App\Support\PlatformInbox;

use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\Inbox\InboxSettings;
use App\Support\Inbox\Sources;
use App\Support\LeadCrm;
use App\Support\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Settings
{
    public const KEY = 'inbox';

    public const SENDING = 'growth.console';

    public const LOCK = 'platform-inbox';

    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'messenger' => 'Messenger', 'web' => 'Chat del sitio'];

    public const SOURCES = ['ad', 'campaign', 'web', 'direct'];

    private static function read(string $key): mixed
    {
        $value = DB::table('platform_settings')->where('key', $key)->value('value');

        return is_string($value) ? json_decode($value, true) : $value;
    }

    public static function all(): array
    {
        $stored = self::read(self::KEY);
        $stored = is_array($stored) ? $stored : [];

        return [
            'categories'    => $stored['categories'] ?? self::starting(),
            'quick_replies' => $stored['quick_replies'] ?? [],
            'rules'         => $stored['rules'] ?? [],
            'share'         => isset(InboxSettings::SHARES[$stored['share'] ?? '']) ? $stored['share'] : 'none',
            'ai'            => (bool) ($stored['ai'] ?? false),
            'last_user'     => $stored['last_user'] ?? null,
        ];
    }

    private static function starting(): array
    {
        return array_map(fn ($category) => [
            'id'           => Str::slug($category['name']),
            'name'         => $category['name'],
            'color'        => $category['color'],
            'is_complaint' => (bool) ($category['complaint'] ?? false),
            'archived'     => false,
        ], (array) config('inbox.platform_categories'));
    }

    public static function put(array $values): void
    {
        DB::transaction(function () use ($values) {
            InboxSettings::lock(self::LOCK);
            PlatformSetting::put([self::KEY => array_merge(self::all(), $values)]);
        });
    }

    public static function sending(): bool
    {
        return (bool) self::read(self::SENDING);
    }

    public static function ai(): bool
    {
        return self::all()['ai'];
    }

    public static function active(): array
    {
        return array_values(array_filter(self::all()['categories'], fn ($category) => empty($category['archived'])));
    }

    public static function category(?string $id): ?array
    {
        $found = $id === null ? null : collect(self::all()['categories'])->firstWhere('id', $id);

        return $found ? ['id' => $found['id'], 'name' => $found['name'], 'color' => $found['color'], 'is_complaint' => (bool) $found['is_complaint']] : null;
    }

    public static function isComplaint(?string $id): bool
    {
        return (bool) (self::category($id)['is_complaint'] ?? false);
    }

    public static function save(array $data): void
    {
        $names = array_map(fn ($category) => Str::lower(trim($category['name'])), $data['categories']);

        if (count($names) !== count(array_unique($names))) {
            throw ValidationException::withMessages(['categories' => 'Hay dos categorías con el mismo nombre.']);
        }

        $quick = array_map(fn ($reply) => ['shortcut' => ltrim($reply['shortcut'], '/'), 'body' => trim($reply['body'])], array_values($data['quick_replies']));

        if (count($quick) !== count(array_unique(array_column($quick, 'shortcut')))) {
            throw ValidationException::withMessages(['quick_replies' => 'Hay dos respuestas con el mismo atajo.']);
        }

        DB::transaction(function () use ($data, $quick) {
            InboxSettings::lock(self::LOCK);
            $current = collect(self::all()['categories'])->keyBy('id');
            $ids = [];
            $categories = [];

            foreach (array_values($data['categories']) as $item) {
                $name = trim($item['name']);
                $sent = $item['id'] ?? null;
                $before = $sent ? $current->get($sent) : null;
                $id = $before['id'] ?? 'c' . Str::lower(Str::random(10));
                $ids[$sent ?: $id] = $id;
                $categories[] = [
                    'id'           => $id,
                    'name'         => $name,
                    'color'        => strtoupper((string) ($item['color'] ?? config('inbox.default_color'))),
                    'is_complaint' => $before ? (bool) $before['is_complaint'] : Str::lower($name) === 'reclamo',
                    'archived'     => false,
                ];
            }

            $kept = array_column($categories, 'id');
            $used = DB::table('platform_conversations')->whereNotNull('category')->distinct()->pluck('category')->all();

            foreach ($current as $id => $category) {
                if (!in_array($id, $kept, true) && in_array($id, $used, true)) {
                    $categories[] = ['archived' => true] + $category;
                }
            }

            PlatformSetting::put([self::KEY => array_merge(self::all(), [
                'categories'    => $categories,
                'quick_replies' => $quick,
                'rules'         => self::rules($data['rules'], $ids, $kept),
                'share'         => $data['share'],
            ])]);
        });
    }

    private static function rules(array $rules, array $ids, array $kept): array
    {
        $team = LeadCrm::team()->pluck('id')->all();
        $values = ['source' => self::SOURCES, 'channel' => array_keys(self::CHANNELS), 'category' => $kept];
        $clean = [];

        foreach (array_values($rules) as $position => $rule) {
            $value = $rule['match_field'] === 'category' ? ($ids[$rule['match_value']] ?? null) : $rule['match_value'];

            if (!in_array($value, $values[$rule['match_field']], true)) {
                throw ValidationException::withMessages(["rules.{$position}.match_value" => 'Una regla usa una opción que ya no existe: cámbiala o quítala.']);
            }

            if (!empty($rule['assign_to']) && !in_array($rule['assign_to'], $team, true)) {
                throw ValidationException::withMessages(["rules.{$position}.assign_to" => 'Esa persona ya no es parte del equipo: elige a otra.']);
            }

            $clean[] = ['match_field' => $rule['match_field'], 'match_value' => $value, 'assign_to' => ($rule['assign_to'] ?? null) ?: null];
        }

        return $clean;
    }

    public static function present(User $user): array
    {
        $settings = self::all();
        $team = LeadCrm::team();
        $ids = $team->pluck('id')->all();
        $pairs = fn (array $list) => collect($list)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all();

        return [
            'categories'    => array_map(fn ($category) => self::category($category['id']), self::active()),
            'quick_replies' => $settings['quick_replies'],
            'rules'         => array_map(fn ($rule) => ['assign_to' => in_array($rule['assign_to'], $ids, true) ? $rule['assign_to'] : null] + $rule, $settings['rules']),
            'share'         => $settings['share'],
            'shares'        => $pairs(InboxSettings::SHARES),
            'sources'       => $pairs(array_intersect_key(Sources::LABELS, array_flip(self::SOURCES))),
            'channels'      => $pairs(self::CHANNELS),
            'team'          => $team->map(fn (User $person) => ['id' => $person->id, 'name' => Person::name($person) ?: (string) $person->email])->values()->all(),
            'colors'        => array_values(array_unique([...array_column((array) config('inbox.platform_categories'), 'color'), (string) config('inbox.default_color')])),
            'limits'        => ['categories' => (int) config('inbox.max_categories'), 'quick_replies' => (int) config('inbox.max_quick_replies'), 'rules' => (int) config('inbox.max_rules')],
            'links'         => ['microsite' => null, 'qr' => null],
            'can_edit'      => $user->isSaasAdmin(),
            'ai'            => $settings['ai'],
            'ai_ready'      => ReplySuggester::ready(),
            'sending'       => self::sending(),
        ];
    }
}
