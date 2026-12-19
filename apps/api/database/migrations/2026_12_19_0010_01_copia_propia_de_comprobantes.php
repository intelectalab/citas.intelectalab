<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = ['pdf_path', 'xml_path', 'cdr_path', 'files_attempts', 'files_next_at'];

    private const PLAN_COLUMNS = ['doc_xml_url', 'doc_cdr_url', 'doc_pdf_path', 'doc_xml_path', 'doc_cdr_path', 'files_attempts', 'files_next_at'];

    public function up(): void
    {
        if (Schema::hasColumn('invoices', 'pdf_path')) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('pdf_path', 255)->nullable();
            $table->string('xml_path', 255)->nullable();
            $table->string('cdr_path', 255)->nullable();
            $table->smallInteger('files_attempts')->default(0);
            $table->timestampTz('files_next_at')->nullable();
        });

        Schema::table('subscription_invoices', function (Blueprint $table) {
            $table->string('doc_xml_url', 500)->nullable();
            $table->string('doc_cdr_url', 500)->nullable();
            $table->string('doc_pdf_path', 255)->nullable();
            $table->string('doc_xml_path', 255)->nullable();
            $table->string('doc_cdr_path', 255)->nullable();
            $table->smallInteger('files_attempts')->default(0);
            $table->timestampTz('files_next_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('subscription_invoices', 'doc_pdf_path')) {
            Schema::table('subscription_invoices', fn (Blueprint $table) => $table->dropColumn(self::PLAN_COLUMNS));
        }

        if (Schema::hasColumn('invoices', 'pdf_path')) {
            Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
        }
    }
};
