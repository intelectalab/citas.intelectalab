<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (!Schema::hasColumn('customers', 'email_verified_at')) {
                $table->timestampTz('email_verified_at')->nullable();
            }

            if (!Schema::hasColumn('customers', 'verify_email_on_login')) {
                $table->boolean('verify_email_on_login')->default(false);
            }

            if (!Schema::hasColumn('customers', 'pending_email')) {
                $table->string('pending_email', 190)->nullable();
            }

            if (!Schema::hasColumn('customers', 'portal_invited_at')) {
                $table->timestampTz('portal_invited_at')->nullable();
            }
        });

        if (Schema::hasTable('account_tokens')) {
            DB::statement('ALTER TABLE account_tokens DROP CONSTRAINT IF EXISTS account_tokens_kind_check');
            DB::statement("ALTER TABLE account_tokens ADD CONSTRAINT account_tokens_kind_check CHECK (kind IN ('reset', 'invite', 'login_code', 'trusted_device', 'email_change', 'login_lock'))");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('account_tokens')) {
            DB::table('account_tokens')->whereIn('kind', ['email_change', 'login_lock'])->delete();
            DB::statement('ALTER TABLE account_tokens DROP CONSTRAINT IF EXISTS account_tokens_kind_check');
            DB::statement("ALTER TABLE account_tokens ADD CONSTRAINT account_tokens_kind_check CHECK (kind IN ('reset', 'invite', 'login_code', 'trusted_device'))");
        }

        Schema::table('customers', function (Blueprint $table) {
            foreach (['email_verified_at', 'verify_email_on_login', 'pending_email', 'portal_invited_at'] as $column) {
                if (Schema::hasColumn('customers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
