<?php

return [
    'max_categories'    => 20,
    'max_quick_replies' => 50,
    'max_rules'         => 30,
    'campaign_hours'    => 72,
    'booking_days'      => 7,
    'page_size'         => 50,
    'chat_messages'     => 60,
    'chat_days'         => 30,
    'default_color'     => '#E2E8F0',
    'categories' => [
        ['name' => 'Quiere reservar', 'color' => '#CDF1FA'],
        ['name' => 'Pregunta precio', 'color' => '#FFDF9E'],
        ['name' => 'Cambiar cita', 'color' => '#DCD3FA'],
        ['name' => 'Reclamo', 'color' => '#FFD0CA', 'complaint' => true],
        ['name' => 'Después de atención', 'color' => '#CFF1E1'],
    ],
    'platform_categories' => [
        ['name' => 'Interesado', 'color' => '#CDF1FA'],
        ['name' => 'Soporte', 'color' => '#DCD3FA'],
        ['name' => 'Cobranza', 'color' => '#FFDF9E'],
        ['name' => 'Reclamo', 'color' => '#FFD0CA', 'complaint' => true],
    ],
];
