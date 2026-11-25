<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'qams_warehouse';

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasTable('quality_form_document_catalog')) {
            return;
        }

        Schema::connection($this->connection)->create('quality_form_document_catalog', function (Blueprint $table) {
            $table->unsignedBigInteger('document_id')->primary();
            $table->string('drive_file_id')->unique();
            $table->string('drive_url');
            $table->string('current_drive_file_id');
            $table->string('filename');
            $table->string('source_folder', 1024)->nullable();
            $table->string('office_code', 8)->nullable()->index();
            $table->string('status', 16)->nullable();
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('imported_by');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable('quality_form_documents')) {
            $schema->dropIfExists('quality_form_document_catalog');
        }
    }
};
