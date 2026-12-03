<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('business_types') || Schema::hasTable('business_type_versions')) {
            return;
        }

        Schema::create('business_type_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_type_id');
            $table->unsignedInteger('number');
            $table->string('reason', 30);
            $table->jsonb('snapshot');
            $table->uuid('actor_user_id')->nullable();
            $table->string('actor_name', 150)->nullable();
            $table->unsignedInteger('restored_from')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('business_type_id')->references('id')->on('business_types')->cascadeOnDelete();
            $table->unique(['business_type_id', 'number']);
        });

        foreach (DB::table('business_types')->get() as $row) {
            DB::table('business_type_versions')->insert([
                'id'               => (string) Str::uuid(),
                'business_type_id' => $row->id,
                'number'           => 1,
                'reason'           => 'initial',
                'snapshot'         => json_encode(\App\Support\BusinessTemplates::snapshot($row), JSON_UNESCAPED_UNICODE),
                'created_at'       => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('business_type_versions');
    }
};
