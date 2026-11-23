<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quality_form_documents', function (Blueprint $table) {
            $table->string('office_code', 8)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('quality_form_documents', function (Blueprint $table) {
            $table->dropIndex(['office_code']);
            $table->dropColumn('office_code');
        });
    }
};
