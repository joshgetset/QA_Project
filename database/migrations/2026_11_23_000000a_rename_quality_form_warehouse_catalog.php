<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'qams_warehouse';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        if ($schema->hasTable('quality_form_documents') && ! $schema->hasTable('quality_form_document_catalog')) {
            $schema->rename('quality_form_documents', 'quality_form_document_catalog');
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        if ($schema->hasTable('quality_form_document_catalog') && ! $schema->hasTable('quality_form_documents')) {
            $schema->rename('quality_form_document_catalog', 'quality_form_documents');
        }
    }
};
