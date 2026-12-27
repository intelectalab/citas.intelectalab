<?php

use App\Support\WebPosts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const POSTS = [
        [
            'business_type' => 'salon', 'title' => 'Cómo bajar las faltas sin incomodar a tus clientes', 'keyword' => 'faltas a citas',
            'excerpt' => 'Tres ajustes que puedes hacer hoy: confirmar con tiempo, pedir adelanto solo donde duele y ofrecer el turno que se libera.',
            'body' => '<p>Una falta no es solo un turno vacío: es una persona del equipo esperando y otro cliente que no encontró hora.</p><h2>Confirma con tiempo para reaccionar</h2><p>Envía el recordatorio un día antes, no una hora antes. Así, si alguien cancela, todavía puedes ofrecer ese turno.</p><h2>Pide adelanto solo en lo largo</h2><p>No hace falta pedirlo en todo. Empieza por los servicios que ocupan más de una hora, como color o tratamientos. Explica que se descuenta del total.</p><h2>Ten una lista de espera</h2><p>Anota a quien pidió hora y no encontró. Cuando se libera un turno, avísale primero. Muchas personas prefieren venir antes.</p><h2>Mide una sola cosa</h2><p>Cuenta cuántas faltas tuviste esta semana y compárala con la siguiente. Si baja, sigue. Si no, cambia un solo ajuste a la vez.</p>',
        ],
        [
            'business_type' => 'barber', 'title' => 'Cola o cita: cómo combinar las dos en tu barbería', 'keyword' => 'citas para barbería',
            'excerpt' => 'No tienes que elegir. Reserva una parte del día para citas y deja espacio para quien llega sin avisar.',
            'body' => '<p>Muchos clientes de barbería llegan sin avisar, y otros solo vienen si tienen hora segura. Puedes atender a los dos.</p><h2>Separa por barbero o por horario</h2><p>Una opción es que un barbero atienda con cita y otro por orden de llegada. Otra es dejar las mañanas para citas y las tardes para la cola.</p><h2>Di cuánto falta</h2><p>La espera molesta menos cuando se sabe cuánto dura. Anota a quien llega y dile su turno.</p><h2>Invita a reservar la próxima</h2><p>Al cobrar, propone la siguiente fecha. Quien viene cada tres semanas agradece no tener que acordarse.</p>',
        ],
        [
            'business_type' => 'nails', 'title' => 'Cobrar un adelanto por Yape sin perder a la clienta', 'keyword' => 'adelanto por yape',
            'excerpt' => 'Cómo explicarlo, cuánto pedir y qué hacer si cancela.',
            'body' => '<p>Pedir adelanto da vergüenza al inicio. Con reglas claras, la mayoría lo entiende.</p><h2>Explica para qué sirve</h2><p>Un texto corto basta: «Con S/ 20 separas tu turno. Se descuentan del total».</p><h2>Pide un monto razonable</h2><p>Tiene que ser suficiente para que importe y bajo para que no espante. Prueba con una quinta parte del servicio.</p><h2>Escribe tu regla de cancelación</h2><p>Decide con cuánta anticipación devuelves o mueves el adelanto, y ponlo donde se reserva. Lo que está escrito no se discute.</p>',
        ],
        [
            'business_type' => 'dental', 'title' => 'Qué preguntar antes de la primera consulta dental', 'keyword' => 'primera consulta dental',
            'excerpt' => 'Un formulario corto antes de la cita ahorra tiempo en el sillón y evita olvidos.',
            'body' => '<p>Los primeros minutos de una consulta se van en datos que el paciente pudo dar desde su casa.</p><h2>Pide solo lo necesario</h2><p>Motivo de la visita, alergias, medicinas que toma y si está en tratamiento médico. El resto se conversa.</p><h2>Cuida la privacidad</h2><p>Son datos de salud. Pide permiso por escrito, di para qué los usas y limita quién puede verlos.</p><h2>Revísalo antes de que entre</h2><p>Leer el formulario dos minutos antes cambia la conversación: el paciente siente que lo esperabas.</p>',
        ],
        [
            'business_type' => 'vet', 'title' => 'Recordar vacunas sin llamar uno por uno', 'keyword' => 'recordatorio de vacunas',
            'excerpt' => 'Con la fecha de la última dosis puedes avisar a cada tutor en el momento correcto.',
            'body' => '<p>Llamar a cada tutor toma horas y casi siempre se posterga.</p><h2>Registra la próxima fecha en el momento</h2><p>Cuando aplicas una vacuna, anota ahí mismo cuándo toca la siguiente. Es el dato que hace posible todo lo demás.</p><h2>Avisa dos veces</h2><p>Una semana antes y el mismo día. Incluye el nombre de la mascota y un enlace para reservar.</p><h2>Pon al veterinario a decidir</h2><p>El aviso recuerda; el esquema de cada mascota lo define su veterinario.</p>',
        ],
    ];

    public function up(): void
    {
        foreach (self::POSTS as $post) {
            $slug = WebPosts::slug($post['title']);

            if (DB::table('web_posts')->where('slug', $slug)->exists()) {
                continue;
            }

            DB::table('web_posts')->insert($post + [
                'id'              => (string) Str::uuid(),
                'slug'            => $slug,
                'seo_title'       => $post['title'],
                'seo_description' => $post['excerpt'],
                'status'          => 'draft',
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (self::POSTS as $post) {
            DB::table('web_posts')->where('slug', WebPosts::slug($post['title']))->where('status', 'draft')->where('body', $post['body'])->delete();
        }
    }
};
