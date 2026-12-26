<?php

use App\Support\Files;
use App\Support\PlatformLook;
use App\Support\SiteImages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('platform_images')) {
            Schema::create('platform_images', function (Blueprint $table) {
                $table->string('slot', 60)->primary();
                $table->string('path', 255);
                $table->smallInteger('focus_x')->default(50);
                $table->smallInteger('focus_y')->default(50);
                $table->string('alt', 160)->nullable();
                $table->uuid('updated_by')->nullable();
                $table->timestampTz('updated_at')->useCurrent();
                $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
            });

            DB::statement('ALTER TABLE platform_images ADD CONSTRAINT platform_images_focus_x_check CHECK (focus_x BETWEEN 0 AND 100)');
            DB::statement('ALTER TABLE platform_images ADD CONSTRAINT platform_images_focus_y_check CHECK (focus_y BETWEEN 0 AND 100)');
        }

        $this->copyCurrent();
    }

    private function copyCurrent(): void
    {
        $value = DB::table('platform_settings')->where('key', 'site_rubros')->value('value');
        $rubros = is_string($value) ? json_decode($value, true) : $value;
        $photos = ['portada' => PlatformLook::filePath('landing')];

        foreach (is_array($rubros) ? $rubros : [] as $slug => $row) {
            $photos[SiteImages::RUBRO . $slug] = $row['image_path'] ?? null;
        }

        foreach (array_filter($photos) as $slot => $path) {
            if (!SiteImages::find($slot) || DB::table('platform_images')->where('slot', $slot)->exists() || !Files::disk()->exists($path)) {
                continue;
            }

            try {
                SiteImages::save($slot, (string) Files::disk()->get($path));
            } catch (\Throwable $e) {
                Log::warning("No se pudo copiar la foto de {$slot}: " . $e->getMessage());
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('platform_images')) {
            foreach (Files::disk()->files(SiteImages::FOLDER) as $file) {
                Files::disk()->delete($file);
            }
        }

        Schema::dropIfExists('platform_images');
    }
};
