<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Support\Assistant\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BlogStudio
{
    public const IDEAS = 'site.blog_ideas';

    public const MAX_IDEAS = 120;

    private const START = [
        'salon'        => [['Cómo repartir los turnos largos de color sin dejar huecos', 'turnos de color'], ['Qué anotar en la ficha de color de cada clienta', 'ficha de color']],
        'barber'       => [['Cómo ordenar los sábados cuando llegan todos juntos', 'sábados en la barbería'], ['Membresía de cortes: a quién ofrecerla', 'membresía de cortes']],
        'aesthetics'   => [['Cómo explicar un paquete de sesiones sin presionar', 'paquete de sesiones'], ['Qué debe decir un consentimiento bien escrito', 'consentimiento informado']],
        'nails'        => [['Cada cuánto recordar el retoque', 'retoque de uñas'], ['Cómo cobrar los diseños que toman más tiempo', 'precio de diseños']],
        'tattoo'       => [['Qué preguntar antes de cotizar un tatuaje', 'cotizar un tatuaje'], ['Cuidados que conviene enviar por escrito', 'cuidados del tatuaje']],
        'dental'       => [['Cómo presentar un presupuesto para que se entienda', 'presupuesto dental'], ['Cómo recordar el control de cada seis meses', 'control dental']],
        'medical'      => [['Cómo ordenar los controles de tus pacientes', 'controles médicos'], ['Qué pedir antes de una consulta por videollamada', 'consulta por videollamada']],
        'physio'       => [['Cómo ayudar a que el paciente termine su plan', 'plan de sesiones'], ['Qué registrar en cada sesión', 'evolución de fisioterapia']],
        'psychology'   => [['Cómo comunicar tu política de cancelación', 'política de cancelación'], ['Cómo cuidar la privacidad de tus notas', 'notas de sesión']],
        'fitness'      => [['Cómo llenar las clases de los horarios difíciles', 'clases grupales'], ['Qué hacer cuando alguien deja de venir', 'alumnos que no vuelven']],
        'podiatry'     => [['Cómo organizar las atenciones a domicilio', 'podología a domicilio'], ['Cada cuánto recordar el siguiente control', 'control de podología']],
        'kids_therapy' => [['Cómo mantener informados a los papás', 'terapia infantil'], ['Cómo ordenar varias terapias en una semana', 'horario de terapias']],
        'nutrition'    => [['Qué pedir antes de la primera consulta', 'consulta de nutrición'], ['Cómo mantener el contacto entre controles', 'control de nutrición']],
        'vet'          => [['Cómo separar urgencias y citas en el día', 'agenda veterinaria'], ['Qué datos tener a la mano de cada mascota', 'ficha de mascota']],
        'grooming'     => [['Cómo calcular el tiempo según el tamaño', 'baño por tamaño'], ['Qué preguntar antes del primer baño', 'primer baño']],
        'dog_training' => [['Cómo mostrar el avance de cada perro', 'avance del adiestramiento'], ['Clases grupales o personales: cómo ofrecerlas', 'clases de adiestramiento']],
    ];

    private const HEALTH = ['dental', 'medical', 'physio', 'psychology', 'podiatry', 'kids_therapy', 'nutrition', 'aesthetics', 'vet'];

    public static function ideas(): array
    {
        $stored = PlatformSetting::value(self::IDEAS);
        $rows = is_array($stored) ? $stored : collect(self::START)->flatMap(fn ($ideas, $slug) => collect($ideas)->map(fn ($idea) => ['id' => substr(md5($slug . $idea[0]), 0, 12), 'business_type' => $slug, 'topic' => $idea[0], 'keyword' => $idea[1]]))->values()->all();
        $titles = DB::table('web_posts')->pluck('title')->merge(DB::table('web_posts')->whereNotNull('keyword')->pluck('keyword'))->map(fn ($text) => Str::ascii(mb_strtolower((string) $text)))->flip();

        return array_map(fn ($row) => $row + ['used' => isset($titles[Str::ascii(mb_strtolower($row['topic']))]) || ($row['keyword'] && isset($titles[Str::ascii(mb_strtolower($row['keyword']))]))], $rows);
    }

    public static function saveIdeas(array $ideas): void
    {
        PlatformSetting::put([self::IDEAS => array_values(array_map(fn ($idea) => [
            'id'            => $idea['id'] ?? Str::lower(Str::random(12)),
            'business_type' => $idea['business_type'] ?? null,
            'topic'         => trim($idea['topic']),
            'keyword'       => trim((string) ($idea['keyword'] ?? '')) !== '' ? mb_strtolower(trim($idea['keyword'])) : null,
        ], $ideas))]);
    }

    public static function writer(): ?Writer
    {
        $provider = Assistant::provider();

        return $provider instanceof Writer ? $provider : null;
    }

    public static function instructions(?string $businessType): string
    {
        $type = $businessType ? DB::table('business_types')->where('slug', $businessType)->value('name') : null;
        $product = (string) PlatformSetting::value('product_name');

        return implode("\n", array_filter([
            "Escribes artículos cortos en español del Perú para el blog de {$product}, un sistema de citas para negocios de servicios.",
            $type ? "El artículo es para dueños y equipos del rubro «{$type}»." : 'El artículo es para dueños de negocios que atienden con cita.',
            'Escribe con palabras sencillas, sin jerga ni exageraciones, con consejos que se puedan aplicar hoy. Entre 350 y 600 palabras, con 3 a 5 subtítulos.',
            'Prohibido inventar: no des cifras, porcentajes, estudios, precios, testimonios, nombres de negocios ni de personas. Si un dato hace falta, escribe [completar] en su lugar.',
            'No prometas resultados y no afirmes que el sistema hace algo que no te dijeron.',
            in_array($businessType, self::HEALTH, true) ? 'Es un rubro de salud: habla solo de la organización del negocio. No des indicaciones, diagnósticos, dosis, tratamientos ni consejos médicos o veterinarios; para eso remite siempre al profesional.' : null,
            'Una persona del equipo revisará el texto antes de publicarlo.',
            'Responde solo con un objeto JSON, sin texto alrededor, con estas claves: title (hasta 65 letras), keyword, excerpt (hasta 160 letras), seo_title (hasta 65 letras), seo_description (hasta 160 letras), body (HTML que use solo h2, p, ul, li y strong).',
        ]));
    }

    public static function parse(string $answer): ?array
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        $data = $start !== false && $end !== false && $end > $start ? json_decode(substr($answer, $start, $end - $start + 1), true) : null;

        if (!is_array($data) || !is_string($data['title'] ?? null) || !is_string($data['body'] ?? null) || trim($data['title']) === '' || trim(strip_tags($data['body'])) === '') {
            return null;
        }

        $line = fn (string $key, int $max) => is_string($data[$key] ?? null) && trim(strip_tags($data[$key])) !== '' ? mb_substr(trim(strip_tags($data[$key])), 0, $max) : null;

        return [
            'title'           => (string) $line('title', 160),
            'keyword'         => ($keyword = $line('keyword', 80)) ? mb_strtolower($keyword) : null,
            'excerpt'         => $line('excerpt', 300),
            'seo_title'       => $line('seo_title', 120),
            'seo_description' => $line('seo_description', 300),
            'body'            => RichText::cleanForSite($data['body']),
        ];
    }

    public static function doubts(string $body): array
    {
        preg_match_all('/[^.!?¡¿]*(?:\d+\s?%|S\/\s?\d|\$\s?\d|\bpor ciento\b|\[completar\]|\bestudios?\b)[^.!?]*[.!?]?/iu', RichText::toText((string) preg_replace('/<\/(h[1-6]|p|li|td|blockquote)>/i', '. $0', $body)), $found);

        return array_slice(array_unique(array_filter(array_map(fn ($text) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, 160), $found[0]))), 0, 5);
    }

    public static function freeSlug(string $title, ?string $except = null): string
    {
        $base = WebPosts::slug($title) ?: 'articulo';
        $slug = $base;

        for ($number = 2; DB::table('web_posts')->where('slug', $slug)->when($except, fn ($q) => $q->where('id', '!=', $except))->exists(); $number++) {
            $slug = mb_substr($base, 0, 76) . '-' . $number;
        }

        return $slug;
    }
}
