<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'qams_warehouse';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasColumn('quality_form_document_catalog', 'preview_drive_file_id')) {
            $schema->table('quality_form_document_catalog', function (Blueprint $table) {
                $table->string('preview_drive_file_id')->nullable();
            });
        }
        if (! $schema->hasColumn('quality_form_document_catalog', 'preview_source_key')) {
            $schema->table('quality_form_document_catalog', function (Blueprint $table) {
                $table->char('preview_source_key', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $columns = array_filter(['preview_drive_file_id', 'preview_source_key'], fn ($column) => $schema->hasColumn('quality_form_document_catalog', $column));
        if ($columns) {
            $schema->table('quality_form_document_catalog', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
