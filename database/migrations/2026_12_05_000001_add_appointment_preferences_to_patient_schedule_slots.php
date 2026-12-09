<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_schedule_slots', function (Blueprint $table) {
            $table->string('attendance_mode', 20)->nullable();
            $table->string('dialyzer_use', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('patient_schedule_slots', function (Blueprint $table) {
            $table->dropColumn(['attendance_mode', 'dialyzer_use']);
        });
    }
};
