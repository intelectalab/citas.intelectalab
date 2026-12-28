<?php

namespace App\Support\PlatformGrowth;

class Recipes
{
    private const ALL = [
        'trial' => ['trigger' => 'trial_started', 'name' => 'Acompañar la prueba', 'hint' => 'Lo recibe al empezar, a los 3 días y antes de que termine. Se detiene si paga.', 'steps' => [
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'Bienvenido a [Producto]', 'body' => "Hola [Nombre]:\n\nTu prueba de [Producto] para [Negocio] ya está lista. Para empezar, crea tu primer servicio y agenda una cita de ejemplo.\n\nEntra aquí: [Panel]"],
            ['type' => 'wait', 'mode' => 'for', 'minutes' => 4320],
            ['type' => 'send', 'purpose' => 'notice', 'subject' => '¿Te ayudamos a configurar [Negocio]?', 'body' => "Hola [Nombre]:\n\n¿Cómo vas con [Producto]? Si algo no quedó claro, responde este mensaje y una persona del equipo te ayuda.\n\nEntra aquí: [Panel]"],
            ['type' => 'wait', 'mode' => 'for', 'minutes' => 5760],
            ['type' => 'stop_if', 'what' => 'paid'],
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'Tu prueba termina el [Vence]', 'body' => "Hola [Nombre]:\n\nLa prueba de [Negocio] termina el [Vence]. Para seguir usando el sistema sin cortes, activa tu plan en Mi empresa, en la pestaña Tu plan.\n\nEntra aquí: [Panel]"],
        ]],
        'demo' => ['trigger' => 'demo_scheduled', 'name' => 'Recordar la demostración', 'hint' => 'Un recordatorio el día anterior y otro una hora antes.', 'steps' => [
            ['type' => 'wait', 'mode' => 'appointment', 'direction' => 'before', 'minutes' => 1440],
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'Tu demostración de [Producto]', 'body' => "Hola [Nombre]:\n\nTe recordamos tu demostración de [Producto]: [Demo].\n\nSi necesitas cambiar la hora, responde este mensaje."],
            ['type' => 'wait', 'mode' => 'appointment', 'direction' => 'before', 'minutes' => 60],
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'Tu demostración empieza en una hora', 'body' => "Hola [Nombre]:\n\nTu demostración de [Producto] empieza en una hora. Te esperamos."],
        ]],
        'no_services' => ['trigger' => 'no_services', 'name' => 'Ayudar a crear el primer servicio', 'hint' => 'Para quien lleva 3 días de prueba y todavía no creó servicios.', 'steps' => [
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'Te falta un paso para agendar', 'body' => "Hola [Nombre]:\n\n[Negocio] todavía no tiene servicios. Créalos en Servicios para poder agendar tus primeras citas.\n\nEntra aquí: [Panel]"],
        ]],
        'trial_ending' => ['trigger' => 'trial_ending', 'name' => 'Avisar que la prueba termina', 'hint' => 'Tres días antes. Reemplaza al correo de siempre: nadie recibe los dos.', 'steps' => [
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'Tu prueba termina el [Vence]', 'body' => "Hola [Nombre]:\n\nLa prueba de [Negocio] termina el [Vence]. Activa tu plan en Mi empresa, en la pestaña Tu plan, para seguir usando el sistema.\n\nEntra aquí: [Panel]"],
        ]],
        'payment_failed' => ['trigger' => 'payment_failed', 'name' => 'Avisar que el cobro no pasó', 'hint' => 'Una hora después del cobro fallido. Reemplaza al recordatorio de pago de siempre.', 'steps' => [
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'No pudimos cobrar tu plan', 'body' => "Hola [Nombre]:\n\nEl cobro del plan [Plan] de [Negocio] no pasó. Revisa tu tarjeta o paga de otra forma en Mi empresa, en la pestaña Tu plan.\n\nEntra aquí: [Panel]"],
        ]],
        'low_wallet' => ['trigger' => 'low_wallet', 'name' => 'Avisar que queda poco saldo', 'hint' => 'Cuando el saldo del negocio baja de su aviso.', 'steps' => [
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'A [Negocio] le queda poco saldo', 'body' => "Hola [Nombre]:\n\nA [Negocio] le queda poco saldo para campañas y automatizaciones por correo. Recárgalo en Saldo de mensajes. Los avisos de cita siguen saliendo siempre.\n\nEntra aquí: [Panel]"],
        ]],
        'whatsapp_no_card' => ['trigger' => 'whatsapp_no_card', 'name' => 'Avisar que falta la tarjeta en Meta', 'hint' => 'Su WhatsApp está conectado, pero Meta no tiene con qué cobrarle.', 'steps' => [
            ['type' => 'send', 'purpose' => 'notice', 'subject' => 'Falta un paso en tu WhatsApp', 'body' => "Hola [Nombre]:\n\nEl WhatsApp de [Negocio] está conectado, pero en Meta falta una tarjeta. Sin ella no salen los mensajes.\n\nEntra aquí: [Panel]"],
        ]],
        'lead_unanswered' => ['trigger' => 'lead_unanswered', 'name' => 'Avisar de un interesado sin respuesta', 'hint' => 'Crea una tarea y le avisa al responsable. El interesado no recibe nada.', 'steps' => [
            ['type' => 'task', 'title' => 'Responder a [Nombre]: lleva 2 horas esperando', 'assigned_to' => null, 'due_hours' => 1],
        ]],
        'idle' => ['trigger' => 'idle', 'name' => 'Recuperar a quien no entra', 'hint' => 'A los 7 días sin entrar. Es una promoción: solo a quienes las aceptaron.', 'steps' => [
            ['type' => 'send', 'purpose' => 'promo', 'subject' => 'Te extrañamos en [Producto]', 'body' => "Hola [Nombre]:\n\nHace unos días que no entras a [Producto]. Si algo no te funcionó, responde este mensaje y lo vemos juntos.\n\nEntra aquí: [Panel]"],
        ]],
    ];

    public static function list(): array
    {
        return collect(self::ALL)->map(fn ($recipe, $key) => ['key' => $key, 'trigger' => $recipe['trigger'], 'name' => $recipe['name'], 'hint' => $recipe['hint'], 'steps' => count($recipe['steps']), 'area' => Triggers::ALL[$recipe['trigger']]['area']])->values()->all();
    }

    public static function get(string $key): ?array
    {
        $recipe = self::ALL[$key] ?? null;

        return $recipe ? ['steps' => array_map(fn ($step) => $step + ($step['type'] === 'send' ? ['channel' => 'email', 'template' => null] : []), $recipe['steps'])] + $recipe : null;
    }

    public static function keys(): array
    {
        return array_keys(self::ALL);
    }
}
