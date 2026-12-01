<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quality_form_documents', function (Blueprint $table) {
            $table->uuid('import_batch_id')->nullable()->index();
        });

        Schema::create('quality_form_branding_updates', function (Blueprint $table) {
            $table->unsignedBigInteger('document_id')->primary();
            $table->string('filename');
            $table->char('source_key', 64);
            $table->string('status', 16)->default('queued')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_form_branding_updates');
        Schema::table('quality_form_documents', function (Blueprint $table) {
            $table->dropIndex(['import_batch_id']);
            $table->dropColumn('import_batch_id');
        });
    }
};
