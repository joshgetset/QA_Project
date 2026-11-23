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
        $schema->table('fact_gad_proposal', function (Blueprint $table) {
            $table->text('proposal_pdf')->nullable();
        });
        $schema->table('fact_gad_accomplishment', function (Blueprint $table) {
            $table->text('accomplishment_pdf_file')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->table('fact_gad_accomplishment', function (Blueprint $table) {
            $table->dropColumn('accomplishment_pdf_file');
        });
        $schema->table('fact_gad_proposal', function (Blueprint $table) {
            $table->dropColumn('proposal_pdf');
        });
    }
};
