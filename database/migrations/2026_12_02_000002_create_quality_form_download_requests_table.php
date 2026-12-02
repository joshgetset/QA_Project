<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quality_form_download_requests')) {
            Schema::create('quality_form_download_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('quality_form_document_id')->constrained()->cascadeOnDelete();
                $table->string('status', 16)->default('pending')->index();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
            });
        }

        Schema::table('quality_form_download_requests', function (Blueprint $table) {
            $table->unique(['user_id', 'quality_form_document_id'], 'qf_download_user_doc_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_form_download_requests');
    }
};
