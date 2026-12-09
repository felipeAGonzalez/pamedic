<?php

namespace App\Services;

use App\Models\Patient;
use Illuminate\Support\Facades\DB;

class PatientExpedientService
{
    public function suggest(): string
    {
        $last = (int) DB::table('patient_expedient_sequences')->where('id', 1)->value('last_number');
        foreach (Patient::whereNotNull('expedient_number')->pluck('expedient_number') as $expedient) {
            if (preg_match('/^PM-UH[\/-]EC([0-9]+)$/i', trim($expedient), $matches)) {
                $last = max($last, (int) $matches[1]);
            }
        }

        return 'PM-UH/EC'.($last + 1);
    }

    public function reserve(?string $suggestion = null): ?string
    {
        // The caller holds a transaction through the patient write.
        DB::table('patient_expedient_sequences')->where('id', 1)->lockForUpdate()->first();
        $next = $this->suggest();
        if ($suggestion !== null && $next !== $suggestion) {
            return null;
        }
        DB::table('patient_expedient_sequences')->where('id', 1)
            ->update(['last_number' => (int) substr($next, strlen('PM-UH/EC'))]);

        return $next;
    }
}
