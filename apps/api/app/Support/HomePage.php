<?php

namespace App\Support;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HomePage
{
    public const DRAFT = 'site.home_draft';

    public const KEEP = 10;

    public const BIG = 4;

    public const SECTIONS = [
        'rubros'       => ['label' => 'Rubros', 'hint' => 'Los 16 tipos de negocio con su foto'],
        'agenda'       => ['label' => 'Agenda del equipo', 'hint' => 'La agenda de ejemplo con sus estados'],
        'funciones'    => ['label' => 'Lo que hoy haces a mano', 'hint' => 'WhatsApp, lista de espera y cobro'],
        'propia'       => ['label' => 'Tu página y tu app', 'hint' => 'El celular que cambia de color por rubro'],
        'clientes'     => ['label' => 'Conoces a cada cliente', 'hint' => 'La foto con los tres puntos de la ficha'],
        'results'      => ['label' => 'Resultados', 'hint' => 'Cifras reales de tus clientes'],
        'testimonials' => ['label' => 'Testimonios', 'hint' => 'Lo que dicen negocios reales'],
        'planes'       => ['label' => 'Precios', 'hint' => 'La tabla de planes'],
        'badges'       => ['label' => 'Sellos de confianza', 'hint' => 'Medios de pago, SUNAT y seguridad'],
        'blog'         => ['label' => 'Blog', 'hint' => 'Los tres últimos artículos'],
        'preguntas'    => ['label' => 'Preguntas frecuentes', 'hint' => 'Las preguntas del sitio'],
        'partners'     => ['label' => 'Distribuidores', 'hint' => 'La invitación para distribuidores'],
        'demo'         => ['label' => 'Te llamamos', 'hint' => 'El formulario corto de contacto'],
    ];

    public const TEXTS = [
        'agenda'    => ['title' => 'Todo tu equipo en una sola agenda', 'text' => 'Ves quién está atendiendo, quién confirmó y qué horarios puedes vender.'],
        'funciones' => ['title' => 'Lo que hoy haces a mano, resuelto', 'text' => null],
        'propia'    => ['title' => 'Tu negocio con su propia página y su propia app', 'text' => 'Tus clientes reservan en una página con tu nombre, tus fotos y tus colores. También pueden instalarla en su celular.'],
        'clientes'  => ['title' => 'Conoces a cada cliente antes de que llegue', 'text' => null],
        'blog'      => ['title' => 'Ideas para llenar tu agenda', 'text' => null],
        'preguntas' => ['title' => 'Preguntas frecuentes', 'text' => null],
        'demo'      => ['title' => 'Te llamamos', 'text' => 'Déjanos tu número y te mostramos el sistema con un ejemplo de tu negocio.'],
    ];

    public const LANDING = ['title', 'highlight', 'description', 'primary_button', 'secondary_button'];

    public const SITE = ['promo_enabled', 'promo_text', 'promo_coupon', 'sections', 'big_rubros', 'rubros_title', 'rubros_text', 'pricing_title', 'pricing_text', 'home_texts'];

    public const CONTENT = ['faq', 'results', 'testimonials', 'trust_badges', 'partners_enabled', 'partners_title', 'partners_text', 'partners_conditions', 'hero_video_url', 'video_url', 'video_title', 'video_chapters', 'cta_title', 'cta_text'];

    public static function sections(mixed $stored): array
    {
        $order = array_keys(self::SECTIONS);
        $on = [];

        foreach (is_array($stored) ? $stored : [] as $row) {
            $id = is_array($row) ? ($row['id'] ?? null) : null;

            if (is_string($id) && isset(self::SECTIONS[$id]) && !isset($on[$id])) {
                $on[$id] = (bool) ($row['on'] ?? true);
            }
        }

        $ids = array_keys($on);

        foreach ($order as $index => $id) {
            if (isset($on[$id])) {
                continue;
            }

            $before = $index > 0 ? array_search($order[$index - 1], $ids, true) : false;
            array_splice($ids, $before === false ? 0 : $before + 1, 0, [$id]);
            $on[$id] = true;
        }

        return array_map(fn ($id) => ['id' => $id, 'on' => $on[$id]], $ids);
    }

    public static function texts(mixed $stored): array
    {
        $out = self::TEXTS;

        foreach ($out as $id => $default) {
            $row = is_array($stored) && is_array($stored[$id] ?? null) ? $stored[$id] : [];

            foreach (['title', 'text'] as $key) {
                if (array_key_exists($key, $row) && ($key === 'text' || trim((string) $row[$key]) !== '')) {
                    $out[$id][$key] = trim((string) $row[$key]) ?: null;
                }
            }
        }

        return $out;
    }

    public static function big(mixed $stored): array
    {
        $slugs = array_values(array_unique(array_filter(is_array($stored) ? $stored : [], 'is_string')));

        return array_slice($slugs, 0, self::BIG);
    }

    public static function live(): array
    {
        $site = WebSite::settings();

        return ['landing' => array_intersect_key(PlatformLook::section('landing'), array_flip(self::LANDING))]
            + array_merge(array_intersect_key($site, array_flip(self::SITE)), [
                'sections'   => self::sections($site['sections']),
                'big_rubros' => self::big($site['big_rubros']),
                'home_texts' => self::texts($site['home_texts']),
            ]);
    }

    public static function draft(): ?array
    {
        $stored = PlatformSetting::value(self::DRAFT);

        return is_array($stored) && is_array($stored['values'] ?? null) ? $stored : null;
    }

    public static function values(): array
    {
        $draft = self::draft();
        $live = self::live();

        if (!$draft) {
            return $live;
        }

        $values = array_merge($live, array_intersect_key($draft['values'], $live));
        $values['sections'] = self::sections($values['sections']);
        $values['home_texts'] = self::texts($values['home_texts']);

        return $values;
    }

    public static function saveDraft(array $values): void
    {
        if (self::clean($values) == self::live()) {
            self::discard();

            return;
        }

        PlatformSetting::put([self::DRAFT => ['values' => self::clean($values), 'at' => now()->toIso8601String()]]);
    }

    public static function discard(): void
    {
        PlatformSetting::put([self::DRAFT => null]);
    }

    private static function clean(array $values): array
    {
        $line = fn (mixed $value) => trim((string) $value) !== '' ? trim((string) $value) : null;
        $live = self::live();
        $out = array_merge($live, array_intersect_key($values, $live));
        $out['landing'] = array_map($line, array_merge($live['landing'], array_intersect_key($values['landing'] ?? [], $live['landing'])));

        foreach (['promo_text', 'rubros_title', 'rubros_text', 'pricing_title', 'pricing_text'] as $key) {
            $out[$key] = $line($out[$key]);
        }

        $out['promo_enabled'] = (bool) $out['promo_enabled'];
        $out['promo_coupon'] = $line($out['promo_coupon']) ? mb_strtoupper((string) $line($out['promo_coupon'])) : null;
        $out['sections'] = self::sections($out['sections']);
        $out['big_rubros'] = self::big($out['big_rubros']);
        $out['home_texts'] = self::texts($out['home_texts']);

        return $out;
    }

    private static function snapshot(): array
    {
        return self::live() + array_intersect_key(WebSite::settings(), array_flip(self::CONTENT));
    }

    private static function keep(array $content, ?string $note, ?string $userId): void
    {
        DB::table('site_home_versions')->insert(['id' => (string) Str::uuid(), 'content' => json_encode($content, JSON_UNESCAPED_UNICODE), 'note' => $note, 'created_by' => $userId]);
        $kept = DB::table('site_home_versions')->orderByDesc('created_at')->limit(self::KEEP)->pluck('id');
        DB::table('site_home_versions')->whereNotIn('id', $kept)->delete();
    }

    private static function keepCurrent(?string $userId, string $note): void
    {
        $current = self::snapshot();
        $last = DB::table('site_home_versions')->orderByDesc('created_at')->value('content');

        if (!$last || json_decode($last, true) != json_decode((string) json_encode($current), true)) {
            self::keep($current, $note, $userId);
        }
    }

    private static function write(array $content): void
    {
        $landing = PlatformSetting::query()->where('key', 'look.landing')->value('value');
        PlatformSetting::updateOrCreate(['key' => 'look.landing'], ['value' => array_merge(is_array($landing) ? $landing : [], array_intersect_key($content['landing'], array_flip(self::LANDING)))]);
        $site = PlatformSetting::value('site');
        PlatformSetting::put(['site' => array_merge(is_array($site) ? $site : [], array_intersect_key($content, array_flip(array_merge(self::SITE, self::CONTENT)))), self::DRAFT => null]);
        PlatformLook::forget();
    }

    public static function publish(?string $userId): void
    {
        DB::transaction(function () use ($userId) {
            DB::select("select pg_advisory_xact_lock(hashtext('site_home'))");
            $next = self::values();
            self::keepCurrent($userId, 'Como estaba antes de publicar');
            self::write($next);
            self::keepCurrent($userId, 'Publicada');
        });
    }

    public static function restore(string $id, ?string $userId): bool
    {
        return DB::transaction(function () use ($id, $userId) {
            DB::select("select pg_advisory_xact_lock(hashtext('site_home'))");
            $row = DB::table('site_home_versions')->where('id', $id)->first();

            if (!$row) {
                return false;
            }

            self::keepCurrent($userId, 'Como estaba antes de volver atrás');
            self::write(json_decode($row->content, true));
            self::keepCurrent($userId, 'Versión anterior recuperada');

            return true;
        });
    }

    public static function versions(): array
    {
        $current = json_decode((string) json_encode(self::snapshot()), true);

        return DB::table('site_home_versions as v')->leftJoin('users as u', 'u.id', '=', 'v.created_by')->orderByDesc('v.created_at')
            ->get(['v.id', 'v.note', 'v.created_at', 'v.content', 'u.first_name', 'u.last_name'])
            ->map(fn ($row) => [
                'id'      => $row->id,
                'note'    => $row->note,
                'at'      => $row->created_at,
                'by'      => trim("{$row->first_name} {$row->last_name}") ?: null,
                'title'   => json_decode($row->content, true)['landing']['title'] ?? null,
                'current' => json_decode($row->content, true) == $current,
            ])->values()->all();
    }

    public static function filled(): array
    {
        $site = WebSite::settings();
        $content = WebSite::publicContent($site);

        return array_merge(array_fill_keys(array_keys(self::SECTIONS), true), [
            'results'      => $content['results'] !== [],
            'testimonials' => $content['testimonials'] !== [],
            'badges'       => $content['trust_badges'] !== [],
            'partners'     => $content['partners'] !== null,
            'planes'       => DB::table('saas_plans')->where('status', 'active')->where('is_public_catalog', true)->exists(),
            'blog'         => WebPosts::visible()->exists(),
            'preguntas'    => $site['faq'] !== [],
            'demo'         => (bool) $site['contact_form'],
        ]);
    }

    public static function present(): array
    {
        $draft = self::draft();
        $filled = self::filled();

        return [
            'values'    => self::values(),
            'has_draft' => $draft !== null,
            'draft_at'  => $draft['at'] ?? null,
            'sections'  => collect(self::SECTIONS)->map(fn ($info, $id) => ['id' => $id] + $info + ['filled' => $filled[$id], 'texts' => isset(self::TEXTS[$id])])->values()->all(),
            'versions'  => self::versions(),
            'rubros'    => collect(WebSite::businessTypes())->map(fn ($type) => ['value' => $type['slug'], 'label' => $type['name']])->values()->all(),
            'token'     => SitePreview::token('home'),
        ];
    }

    public static function preview(): array
    {
        $values = self::values();

        return [
            'site'    => array_merge(WebSite::settings(), array_diff_key($values, ['landing' => true])),
            'landing' => $values['landing'],
        ];
    }
}
