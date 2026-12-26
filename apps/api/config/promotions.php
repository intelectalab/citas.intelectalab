<?php

return [
    'from'         => (int) env('PROMOTIONS_FROM', 9),
    'until'        => (int) env('PROMOTIONS_UNTIL', 20),
    'text_version' => env('PROMOTIONS_TEXT_VERSION', '2026-12'),
];
