<?php

namespace App\Support\Assistant;

class FakeProvider implements Provider, Classifier, Writer
{
    public static array $answers = [];

    public static array $received = [];

    public static array $texts = [];

    public static array $prompts = [];

    public static string $category = '';

    public static array $classified = [];

    public function classify(string $instructions, string $text): string
    {
        self::$classified[] = ['instructions' => $instructions, 'text' => $text];

        return self::$category;
    }

    public function key(): string
    {
        return 'fake';
    }

    public function write(string $system, string $prompt): string
    {
        self::$prompts[] = ['system' => $system, 'prompt' => $prompt];

        return array_shift(self::$texts) ?? '{"title":"Artículo de prueba","keyword":"prueba","excerpt":"Resumen de prueba.","seo_title":"Artículo de prueba","seo_description":"Resumen de prueba.","body":"<h2>Primer paso</h2><p>Texto de prueba.</p>"}';
    }

    public function answer(array $context): array
    {
        self::$received[] = $context;

        return array_shift(self::$answers) ?? ['action' => 'reply', 'text' => 'Hola, soy el asistente de prueba.'];
    }
}
