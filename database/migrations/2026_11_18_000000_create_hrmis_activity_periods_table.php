<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'qams_warehouse';

    public function up(): void
    {
        Schema::connection($this->connection)->create('hrmis_activity_periods', function (Blueprint $table) {
            $table->id();
            $table->string('period_type', 10);
            $table->date('period_start');
            $table->integer('source_campus_id')->default(-1);
            $table->string('activity', 30);
            $table->unsignedInteger('employees');
            $table->timestamp('loaded_at');
            $table->unique(['period_type', 'period_start', 'source_campus_id', 'activity'], 'hrmis_activity_period_unique');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('hrmis_activity_periods');
    }
};
