<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EssentialDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::unprepared(file_get_contents(database_path('seeders/sql/essential.sql')));
        \App\Support\BusinessTemplates::applyExtras();
        \App\Support\PlatformPassword::ensure($this->command);

        if ($bad = \App\Support\TemplateSchema::checkAll()) {
            throw new \RuntimeException('Hay plantillas de rubro que no cumplen el esquema: ' . collect($bad)->map(fn ($errors, $slug) => "{$slug}: " . implode(' | ', array_slice($errors, 0, 3)))->implode(' · '));
        }
        $this->call(HelpGuidesSeeder::class);
    }
}
