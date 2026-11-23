<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quality_form_documents', function (Blueprint $table) {
            $table->id();
            $table->string('filename');
            $table->string('source_folder', 1024)->nullable();
            $table->string('storage_path');
            $table->char('sha256', 64)->unique();
            $table->unsignedBigInteger('size');
            $table->foreignId('imported_by')->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_form_documents');
    }
};
