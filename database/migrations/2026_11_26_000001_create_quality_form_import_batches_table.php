<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quality_form_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('office_code', 8);
            $table->unsignedSmallInteger('total');
            $table->unsignedSmallInteger('processed')->default(0);
            $table->unsignedSmallInteger('imported')->default(0);
            $table->unsignedSmallInteger('duplicates')->default(0);
            $table->unsignedSmallInteger('skipped')->default(0);
            $table->unsignedSmallInteger('failed')->default(0);
            $table->string('status', 16)->default('queued')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_form_import_batches');
    }
};
