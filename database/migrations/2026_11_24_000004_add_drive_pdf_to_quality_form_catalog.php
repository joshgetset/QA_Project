<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'qams_warehouse';

    public function up(): void
    {
        Schema::connection($this->connection)->table('quality_form_documents', function (Blueprint $table) {
            $table->string('preview_drive_file_id')->nullable();
            $table->char('preview_source_key', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('quality_form_documents', function (Blueprint $table) {
            $table->dropColumn(['preview_drive_file_id', 'preview_source_key']);
        });
    }
};
