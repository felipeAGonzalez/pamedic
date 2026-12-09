<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE patient MODIFY expedient_number VARCHAR(255) NULL');
        Schema::table('patient', function (Blueprint $table) {
            $table->foreignId('linked_patient_id')->nullable()->constrained('patient');
            $table->timestamp('linked_at')->nullable();
            $table->foreignId('linked_by')->nullable()->constrained('users');
        });
        Schema::create('patient_expedient_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('last_number');
        });
        DB::table('patient_expedient_sequences')->insert(['id' => 1, 'last_number' => 737]);
    }

    public function down(): void
    {
        if (DB::table('patient')->whereNull('expedient_number')->exists()) {
            throw new RuntimeException('No se puede revertir mientras existan pacientes sin expediente.');
        }
        Schema::dropIfExists('patient_expedient_sequences');
        Schema::table('patient', function (Blueprint $table) {
            $table->dropConstrainedForeignId('linked_by');
            $table->dropConstrainedForeignId('linked_patient_id');
            $table->dropColumn('linked_at');
        });
        DB::statement('ALTER TABLE patient MODIFY expedient_number VARCHAR(255) NOT NULL');
    }
};
