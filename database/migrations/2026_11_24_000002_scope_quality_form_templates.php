<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quality_form_templates', function (Blueprint $table) {
            $table->foreignId('document_id')->nullable()->constrained('quality_form_documents')->cascadeOnDelete();
            $table->boolean('applies_to_files')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('quality_form_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('document_id');
            $table->dropColumn('applies_to_files');
        });
    }
};
