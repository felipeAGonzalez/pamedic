<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Validator;
use App\Models\NursePatient;
use App\Models\ActivePatient;
use App\Models\DialysisMonitoring;
use App\Models\DialysisPrescription;
use App\Models\TransHemodialysis;
use App\Models\PreHemodialysis;
use App\Models\PostHemoDialysis;
use App\Models\EvaluationRisk;
use App\Models\NurseEvaluation;
use App\Models\MedicationAdministration;
use App\Models\TimeOut;
use App\Models\Verification;
use App\Models\OxygenTherapy;
use App\Models\DoubleVerification;
use App\Models\User;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\SchedulePatients;
use App\Services\TransHemodialysisScheduleService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class TreatmentController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */

     private $diagnostics = [
        'B15 - Hepatitis aguda tipo A',
        'B16 - Hepatitis aguda tipo B',
        'B18 - Hepatitis viral crónica',
        'B24 - Enfermedad por virus de la inmunodeficiencia humana [VIH], sin otra especificación',
        'E10 - Diabetes mellitus insulinodependiente',
        'E11 - Diabetes mellitus no insulinodependiente',
        'E12 - Diabetes mellitus asociada con desnutrición',
        'E13 - Otras diabetes mellitus especificadas',
        'E14 - Diabetes mellitus, no especificada',
        'E66 - Obesidad',
        'I10 - Hipertensión esencial (primaria)',
        'I11 - Enfermedad cardíaca hipertensiva',
        'I12 - Enfermedad renal hipertensiva',
        'I13 - Enfermedad cardiorrenal hipertensiva',
        'I15 - Hipertensión secundaria',
        'I95 - Hipotensión',
        'N17 - Insuficiencia renal aguda',
        'N18 - Insuficiencia renal crónica',
        'N19 - Insuficiencia renal no especificada',
        'Q60.3 - Hipoplasia renal, unilateral',
        'Q60.4 - Hipoplasia renal, bilateral',
        'Q60.5 - Hipoplasia renal, no especificada',
    ];
    public function index()
    {
        $user = Auth::user();
        $patientsWithSavedClinicalData = collect();
        if ($user->position == 'NURSE' || $user->position == 'MANAGER') {
            $nursePatients = NursePatient::where(['user_id' => Auth::user()->id,'history' => 0])->get();
            $patients = $nursePatients->map(function ($nursePatient) {
                $patient = $nursePatient->active_patient->patient;
                $patient->setRelation('activePatient', $nursePatient->active_patient);
                return $patient;
            });
            $patientsWithSavedClinicalData = $this->patientsWithSavedClinicalData($patients->pluck('id'));

            return view('treatment.index', compact('patients','user','patientsWithSavedClinicalData'));
        }
        $nursePatients = NursePatient::where(['history' => 0])->whereNotNull('user_id')->get();
        $patients = $nursePatients->map(function ($nursePatient) {
            $patient = $nursePatient->active_patient->patient;
            $patient->setRelation('activePatient', $nursePatient->active_patient);
            return $patient;
        });
        return view('treatment.index', compact('patients','user','patientsWithSavedClinicalData'));
    }

    public function undoAssignment(Request $request, $id)
    {
        try {
            \DB::transaction(function () use ($request, $id) {
                $activePatient = ActivePatient::whereKey($id)->lockForUpdate()->first();

                if (!$activePatient) {
                    throw ValidationException::withMessages(['Error' => 'La asignación ya no se encuentra activa.']);
                }

                $nursePatient = NursePatient::where([
                    'active_patient_id' => $activePatient->id,
                    'history' => 0,
                ])->lockForUpdate()->first();

                if (!$nursePatient) {
                    throw ValidationException::withMessages(['Error' => 'La asignación ya no se encuentra activa.']);
                }

                if ((int) $nursePatient->user_id !== (int) $request->user()->id) {
                    abort(403, 'No tiene permiso para deshacer esta asignación.');
                }

                if ($this->hasActiveClinicalData($activePatient->patient_id)) {
                    throw ValidationException::withMessages([
                        'Error' => 'No se puede deshacer la asignación porque el tratamiento ya tiene información clínica registrada.',
                    ]);
                }

                $nursePatient->delete();
                $activePatient->update(['active' => 1]);
            }, 3);
        } catch (ValidationException $e) {
            $message = $e->errors()['Error'][0] ?? 'No fue posible deshacer la asignación.';

            return redirect()->route('treatment.index')->with('Error', $message);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Log::error('Error inesperado al deshacer asignación de tratamiento.', [
                'active_patient_id' => $id,
                'user_id' => $request->user()->id,
            ]);

            return redirect()->route('treatment.index')->with('Error', 'No fue posible deshacer la asignación.');
        }

        return redirect()->route('treatment.index')->with('success', 'Asignación deshecha correctamente.');
    }

    private function hasActiveClinicalData($patientId)
    {
        foreach ($this->clinicalModels() as $model) {
            if ($model::where(['patient_id' => $patientId, 'history' => 0])->exists()) {
                return true;
            }
        }

        return false;
    }

    private function patientsWithSavedClinicalData($patientIds)
    {
        $patientIds = $patientIds->all();
        $patientsWithData = collect();

        if (empty($patientIds)) {
            return $patientsWithData;
        }

        foreach ($this->clinicalModels() as $model) {
            $patientsWithData = $patientsWithData->merge(
                $model::whereIn('patient_id', $patientIds)->where('history', 0)->pluck('patient_id')
            );
        }

        return $patientsWithData->unique()->values();
    }

    private function clinicalModels()
    {
        return [
            DialysisMonitoring::class,
            DialysisPrescription::class,
            PreHemodialysis::class,
            TransHemodialysis::class,
            PostHemoDialysis::class,
            EvaluationRisk::class,
            NurseEvaluation::class,
            TimeOut::class,
            Verification::class,
            MedicationAdministration::class,
            OxygenTherapy::class,
            DoubleVerification::class,
        ];
    }

    public function copyPreviousTreatment(Request $request, ActivePatient $activePatient)
    {
        abort_unless($request->user()->position === 'ROOT', 403);

        try {
            \DB::transaction(function () use ($activePatient) {
                $currentTreatment = ActivePatient::whereKey($activePatient->id)
                    ->where('active', 0)
                    ->lockForUpdate()
                    ->first();

                if (! $currentTreatment) {
                    throw ValidationException::withMessages([
                        'Error' => 'Tratamiento activo no encontrado.',
                    ]);
                }

                $currentAssignment = NursePatient::where([
                    'active_patient_id' => $currentTreatment->id,
                    'history' => 0,
                ])->lockForUpdate()->first();

                if (! $currentAssignment) {
                    throw ValidationException::withMessages([
                        'Error' => 'Tratamiento activo no encontrado.',
                    ]);
                }

                $currentDate = Carbon::parse($currentTreatment->date)->startOfDay();
                $previousAssignment = NursePatient::query()
                    ->select('nurse_patient.*')
                    ->join('active_patient as previous_active', 'previous_active.id', '=', 'nurse_patient.active_patient_id')
                    ->where('previous_active.patient_id', $currentTreatment->patient_id)
                    ->where('nurse_patient.history', 1)
                    ->whereDate('previous_active.date', '<', $currentDate->toDateString())
                    ->whereDate('previous_active.date', '>=', $currentDate->copy()->subDays(30)->toDateString())
                    ->orderByDesc('previous_active.date')
                    ->orderByDesc('nurse_patient.id')
                    ->first();

                if (! $previousAssignment) {
                    throw ValidationException::withMessages([
                        'Error' => 'No existe un tratamiento anterior dentro de los últimos 30 días.',
                    ]);
                }

                $previousActivePatient = ActivePatient::findOrFail($previousAssignment->active_patient_id);
                $sessionStart = $previousAssignment->created_at
                    ?? Carbon::parse($previousActivePatient->date)->startOfDay();
                $sessionEnd = $previousAssignment->finalized_at
                    ?? $previousAssignment->updated_at
                    ?? Carbon::parse($previousActivePatient->date)->endOfDay();

                $this->copyPreviousClinicalSections(
                    $currentTreatment,
                    $previousAssignment,
                    Carbon::parse($sessionStart),
                    Carbon::parse($sessionEnd)
                );
            }, 3);
        } catch (ValidationException $exception) {
            $message = $exception->errors()['Error'][0]
                ?? 'No fue posible llenar el tratamiento con la sesión anterior.';

            return redirect()->route('treatment.index')->with('Error', $message);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            \Log::error('Error al copiar el tratamiento anterior.', [
                'active_patient_id' => $activePatient->id,
                'user_id' => $request->user()->id,
            ]);

            return redirect()->route('treatment.index')
                ->with('Error', 'No fue posible llenar el tratamiento con la sesión anterior.');
        }

        return redirect()->route('treatment.index')
            ->with('success', 'Tratamiento llenado con la información clínica del tratamiento anterior.');
    }

    private function copyPreviousClinicalSections(
        ActivePatient $currentTreatment,
        NursePatient $previousAssignment,
        Carbon $sessionStart,
        Carbon $sessionEnd
    ): void {
        $patientId = $currentTreatment->patient_id;
        $now = now();

        $monitoringSource = $this->previousSessionQuery(
            DialysisMonitoring::class,
            $patientId,
            $sessionStart,
            $sessionEnd
        )->latest('id')->first();

        $scheduledPatient = SchedulePatients::where('patient_id', $patientId)
            ->whereDate('date', $currentTreatment->date)
            ->with('machine')
            ->first();
        $machineNumber = $scheduledPatient
            ? ($scheduledPatient->machine?->machine_number ?? $scheduledPatient->machine_id)
            : ($monitoringSource?->machine_number ?? '');

        $monitoring = $this->copySingleClinicalRecord(
            $monitoringSource,
            DialysisMonitoring::where(['patient_id' => $patientId, 'history' => 0])
                ->lockForUpdate()
                ->first(),
            $patientId,
            ['date_hour', 'machine_number', 'session_number'],
            [
                'date_hour' => $now,
                'machine_number' => $machineNumber,
                'session_number' => $monitoringSource
                    ? (int) $monitoringSource->session_number + 1
                    : 1,
            ]
        );

        $prescriptionSource = $this->previousSessionQuery(
            DialysisPrescription::class,
            $patientId,
            $sessionStart,
            $sessionEnd
        )->latest('id')->first();
        $copiedPrescription = $this->copySingleClinicalRecord(
            $prescriptionSource,
            DialysisPrescription::where(['patient_id' => $patientId, 'history' => 0])
                ->lockForUpdate()
                ->first(),
            $patientId
        );
        $assignedDialyzer = $this->assignedDialyzer($patientId);
        if ($copiedPrescription && $assignedDialyzer !== null) {
            $copiedPrescription->update(['type_dialyzer' => $assignedDialyzer]);
        }

        $preSource = $this->previousSessionQuery(
            PreHemodialysis::class,
            $patientId,
            $sessionStart,
            $sessionEnd
        )->latest('id')->first();
        $postSource = $this->previousSessionQuery(
            PostHemoDialysis::class,
            $patientId,
            $sessionStart,
            $sessionEnd
        )->latest('id')->first();
        $this->copySingleClinicalRecord(
            $preSource,
            PreHemodialysis::where(['patient_id' => $patientId, 'history' => 0])
                ->lockForUpdate()
                ->first(),
            $patientId,
            [
                'previous_initial_weight',
                'previous_final_weight',
                'previous_weight_gain',
                'initial_weight',
                'dry_weight',
                'weight_gain',
                'reuse_number',
            ],
            [
                'reuse_number' => $preSource ? (int) $preSource->reuse_number + 1 : 1,
            ]
        );

        $this->copySingleClinicalRecord(
            $postSource,
            PostHemoDialysis::where(['patient_id' => $patientId, 'history' => 0])
                ->lockForUpdate()
                ->first(),
            $patientId
        );

        $monitoringTime = $monitoring?->date_hour
            ? Carbon::parse($monitoring->date_hour)
            : $now;

        $transSources = $this->previousSessionQuery(
            TransHemodialysis::class,
            $patientId,
            $sessionStart,
            $sessionEnd
        )->orderBy('time')->orderBy('id')->get();
        $transTargets = TransHemodialysis::where(['patient_id' => $patientId, 'history' => 0])
            ->orderBy('time')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        foreach ($transSources as $index => $source) {
            $this->copyClinicalRecord(
                $source,
                $transTargets->get($index),
                $patientId,
                [
                    'time',
                    'arterial_pressure',
                    'mean_pressure',
                    'arterial_pressure_monitor',
                    'venous_pressure_monitor',
                    'transmembrane_pressure_monitor',
                ],
                [
                    'time' => $monitoringTime->copy()->addMinutes($index * 15)->format('H:i:s'),
                    'arterial_pressure' => 0,
                    'mean_pressure' => 0,
                    'arterial_pressure_monitor' => -200,
                    'venous_pressure_monitor' => 100,
                    'transmembrane_pressure_monitor' => 100,
                ]
            );
        }

        $evaluationSources = $this->previousSessionQuery(
            EvaluationRisk::class,
            $patientId,
            $sessionStart,
            $sessionEnd
        )->orderBy('hour')->orderBy('id')->get();
        $evaluationTargets = EvaluationRisk::where(['patient_id' => $patientId, 'history' => 0])
            ->lockForUpdate()
            ->get();
        foreach ($evaluationSources as $index => $source) {
            $target = $evaluationTargets->firstWhere('fase', $source->fase)
                ?? $evaluationTargets->get($index);
            $this->copyClinicalRecord(
                $source,
                $target,
                $patientId,
                ['hour'],
                ['hour' => $monitoringTime->copy()->addHours($index)->format('H:i:s')]
            );
        }

        $nurseSources = $this->previousSessionQuery(
            NurseEvaluation::class,
            $patientId,
            $sessionStart,
            $sessionEnd
        )->orderBy('id')->get();
        $nurseTargets = NurseEvaluation::where(['patient_id' => $patientId, 'history' => 0])
            ->lockForUpdate()
            ->get();
        foreach ($nurseSources as $index => $source) {
            $target = $nurseTargets->firstWhere('fase', $source->fase)
                ?? $nurseTargets->get($index);
            $this->copyClinicalRecord($source, $target, $patientId);
        }

        foreach ([TimeOut::class, Verification::class] as $model) {
            $source = $this->previousSessionQuery(
                $model,
                $patientId,
                $sessionStart,
                $sessionEnd
            )->latest('id')->first();
            $target = $model::where(['patient_id' => $patientId, 'history' => 0])
                ->lockForUpdate()
                ->first();
            $this->copySingleClinicalRecord($source, $target, $patientId);
        }

        app(TransHemodialysisScheduleService::class)->syncForPatient($patientId);

        \Log::info('Tratamiento anterior copiado por ROOT.', [
            'active_patient_id' => $currentTreatment->id,
            'previous_nurse_patient_id' => $previousAssignment->id,
            'user_id' => Auth::id(),
        ]);
    }

    private function previousSessionQuery(
        string $model,
        int $patientId,
        Carbon $sessionStart,
        Carbon $sessionEnd
    ) {
        return $model::where('patient_id', $patientId)
            ->where('history', 1)
            ->whereBetween('created_at', [$sessionStart, $sessionEnd]);
    }

    private function copySingleClinicalRecord(
        ?Model $source,
        ?Model $target,
        int $patientId,
        array $excluded = [],
        array $currentValues = []
    ): ?Model {
        if (! $source) {
            return $target;
        }

        return $this->copyClinicalRecord($source, $target, $patientId, $excluded, $currentValues);
    }

    private function copyClinicalRecord(
        Model $source,
        ?Model $target,
        int $patientId,
        array $excluded = [],
        array $currentValues = []
    ): Model {
        $excluded = array_merge(
            ['id', 'patient_id', 'history', 'created_at', 'updated_at'],
            $excluded
        );
        $values = collect($source->getAttributes())->except($excluded)->all();

        if ($target) {
            foreach ($values as $field => $value) {
                if ($this->clinicalValueIsBlank($target->getAttribute($field))) {
                    $target->setAttribute($field, $value);
                }
            }
            foreach ($currentValues as $field => $value) {
                if ($this->clinicalValueIsBlank($target->getAttribute($field))) {
                    $target->setAttribute($field, $value);
                }
            }
            if ($target->isDirty()) {
                $target->save();
            }

            return $target;
        }

        $model = $source->newInstance();
        $model->forceFill(array_merge($values, $currentValues, [
            'patient_id' => $patientId,
            'history' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
        $model->save();

        return $model;
    }

    private function clinicalValueIsBlank($value): bool
    {
        return $value === null || $value === '';
    }

    public function createWeight(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();
        $preHemodialysis = PreHemodialysis::where(['patient_id' => $id, 'history' =>  0])->first();
        $prevPreHemodialysis = PreHemodialysis::where(['patient_id' => $id, 'history' =>  1])->orderBy('id','DESC')->first();
        $prevPostHemoDialysis = PostHemoDialysis::where(['patient_id' => $id, 'history' =>  1])->orderBy('created_at','DESC')->first();
        if ($preHemodialysis) {
            return view('treatment.formWeight', compact('preHemodialysis','prevPreHemodialysis','prevPostHemoDialysis','patient'));
        }else{
            if ($prevPreHemodialysis) {
                return view('treatment.formWeight', compact('prevPreHemodialysis','prevPostHemoDialysis','patient'));
            }
            return view('treatment.formWeight', compact('id','patient'));
        }
    }
    public function create(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();
        $activePatient = ActivePatient::where(['patient_id' => $id, 'active' => 0])
            ->whereHas('nursePatient', function ($query) {
                $query->where('history', 0);
            })
            ->orderBy('date', 'DESC')
            ->first();
        $scheduledPatient = $activePatient
            ? SchedulePatients::where(['patient_id' => $id, 'date' => $activePatient->date])->with('machine')->first()
            : null;
        $assignedMachineNumber = $scheduledPatient
            ? ($scheduledPatient->machine?->machine_number ?? $scheduledPatient->machine_id)
            : null;
        $dialysisMonitoring = DialysisMonitoring::where(['patient_id' => $patient->id, 'history' =>  0])->first();
        if ($dialysisMonitoring) {
            $diagnostic = explode(',', $dialysisMonitoring->diagnostic);
            $diagnostic = array_map(function($diag) {
                return trim($diag);
            }, $diagnostic);

            $diagnostic = array_filter($this->diagnostics, function($diag) use ($diagnostic) {
                return in_array(explode(' - ', $diag)[0], $diagnostic);
            });
        }
        if ($dialysisMonitoring) {
            return view('treatment.form', compact('dialysisMonitoring','patient','diagnostic','assignedMachineNumber'));
        }else{
            $dialysisMonitoring = DialysisMonitoring::where(['patient_id' => $patient->id, 'history' =>  1])->orderBy('date_hour','DESC')->first();
            if ($dialysisMonitoring) {
                $dialysisMonitoring = $dialysisMonitoring->replicate();
                $dialysisMonitoring->created_at = now();
                $dialysisMonitoring->updated_at = now();
                $dialysisMonitoring->date_hour = date('Y-m-d H:i');
                $dialysisMonitoring->machine_number = $assignedMachineNumber ?? "";
                $dialysisMonitoring->session_number = $dialysisMonitoring->session_number + 1;
                $dialysisMonitoring->history = 0;
                $dialysisMonitoring->save();
                return view('treatment.form', compact('dialysisMonitoring','patient','assignedMachineNumber'));
            }
            return view('treatment.form', compact('patient','id','assignedMachineNumber'));
        }
    }
    public function createPres(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();
        $assignedDialyzer = $this->assignedDialyzer($id);
        $dialysisPrescription = DialysisPrescription::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
        if ($dialysisPrescription) {
            return view('treatment.formPres', compact('dialysisPrescription','patient','assignedDialyzer'));
        }
        return view('treatment.formPres', compact('id','patient','assignedDialyzer'));
    }

    private function assignedDialyzer(int $patientId): ?string
    {
        $session = ActivePatient::where('patient_id', $patientId)
            ->whereHas('nursePatient', fn ($query) => $query->where('history', 0))
            ->latest('date')->latest('id')->first();

        $appointment = $session ? SchedulePatients::where('patient_id', $patientId)
            ->whereDate('date', $session->date)->first() : null;

        return match ($appointment?->dialyzer_use) {
            'reusable' => 'HF80S',
            'disposable' => 'F6ELISIO21H',
            default => null,
        };
    }
    public function createPreHemo(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();
        $noReuse = 0;
        $preHemodialysis = PreHemodialysis::where(['patient_id' => $id, 'history' =>  0])->first();
        $dialysisPrescription = DialysisPrescription::where(['patient_id' => $id, 'history' =>  0])->first();
        if (!$dialysisPrescription) {
            return redirect()->route('treatment.index')->with('Error', 'Primero debe llenar la prescripción de diálisis');
        }
        if ($dialysisPrescription->type_dialyzer == 'F6ELISIO21H' || $dialysisPrescription->type_dialyzer == 'F6ELISIO19H') {
            $noReuse = 1;
        }
        if ($preHemodialysis) {
            return view('treatment.formPreH', compact('preHemodialysis','noReuse','patient'));
        }
        return view('treatment.formPreH', compact('id','noReuse','patient'));
    }
    public function createTransHemo(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();
        $dialysisPrescription = DialysisPrescription::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
        if (!$dialysisPrescription) {
            return redirect()->route('treatment.index')->with('Error', 'Primero debe llenar la prescripción de diálisis');
        }
        $dialysisMonitoring = DialysisMonitoring::where(['patient_id' => $id, 'history' =>  0])->orderBy('date_hour','DESC')->first();
        if (!$dialysisMonitoring) {
            return redirect()->route('treatment.index')->with('Error', 'Primero debe llenar el monitoreo de diálisis');
        }
        $scheduleService = app(TransHemodialysisScheduleService::class);
        $transHemodialysis = $scheduleService->inSessionOrder(TransHemodialysis::where([
            'patient_id' => $id,
            'history' => 0,
        ]), Carbon::parse($dialysisMonitoring->date_hour))->get();

        if ($transHemodialysis->isEmpty()) {
            $transHemodialysis = $scheduleService->syncForPatient($id);
        }

        return view('treatment.formTransH', compact('transHemodialysis','patient'));
        }

    public function createPostHemo(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();

        $postHemoDialysis = PostHemoDialysis::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
        if ($postHemoDialysis) {
            return view('treatment.formPostH', compact('postHemoDialysis','patient'));
        }
        return view('treatment.formPostH', compact('id','patient'));
    }
    public function createTimeOut(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();

        $timeOut = TimeOut::where(['patient_id' => $id,'history' =>  0])->orderBy('created_at','DESC')->first();
        $verification = Verification::where(['patient_id' => $id, 'history' =>  0])->orderBy('created_at','DESC')->first();
        $dialysisMonitoring = DialysisMonitoring::where(['patient_id' => $patient->id, 'history' =>  0])->first();
         if (!$dialysisMonitoring) {
            return redirect()->route('treatment.index')->with('Error', 'Primero debe llenar el monitoreo de diálisis');
        }
        $dialysisPrescription = DialysisPrescription::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
         if (!$dialysisPrescription) {
            return redirect()->route('treatment.index')->with('Error', 'Primero debe llenar la prescripción de diálisis');
        }
        if ($timeOut || $verification) {
            return view('treatment.formTimeOut', compact('timeOut','patient','verification','dialysisMonitoring','dialysisPrescription'));
        }
        return view('treatment.formTimeOut', compact('id','patient','dialysisMonitoring','dialysisPrescription'));
    }
    public function createOxygenTherapy(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();
        $oxygenTherapy = OxygenTherapy::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
        if ($oxygenTherapy) {
            return view('treatment.formOx', compact('oxygenTherapy','patient'));
        }
        $preHemodialysis = PreHemodialysis::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();

        $oxygenTherapy = OxygenTherapy::create([
            'patient_id' => $id,
            'initial_oxygen_saturation' => $preHemodialysis->oxygen_saturation,
            'final_oxygen_saturation' => 0,
            'start_time' => '00:00',
            'end_time' => '00:00',
            'oxygen_flow' => 0,
        ]);
        $oxygenTherapy = OxygenTherapy::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
        return view('treatment.formOx', compact('oxygenTherapy','patient'));
    }
    public function createEvaluation(Request $request,$id)
    {
        $patient = Patient::where('id',$id)->first();
        $fase = [0 => 'Pre-Hemodiálisis',
                 1 => 'Trans-Hemodiálisis',
                 2 => 'Post-Hemodiálisis'
                ];

        $evaluationRisk = EvaluationRisk::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','ASC')->get();
        if (($evaluationRisk->count() > 0)) {

            return view('treatment.formEvaluation', compact('evaluationRisk','patient'));
            }
            $dialysisMonitoring = DialysisMonitoring::where(['patient_id' => $id, 'history' =>  0])->orderBy('date_hour','ASC')->first();
        if (!$dialysisMonitoring) {
            return redirect()->route('treatment.index')->with('Error', 'Primero debe llenar el monitoreo de diálisis');
        }
        $hour = date('H:i', strtotime($dialysisMonitoring->date_hour));
        for ($i=0; $i < 3 ; $i++) {
            EvaluationRisk::create([
                	'patient_id' => $id,
                	'fase' => $fase[$i],
                    'hour' => date('H:i', strtotime($hour) + ($i * 60 * 60)),
                	'result' => '0',
                	'fall_risk_trans' => 'low'
                ]);
            }
            $evaluationRisk = EvaluationRisk::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','ASC')->get();
            return view('treatment.formEvaluation', compact('evaluationRisk','patient'));
    }
    public function createEvaluationNurse(Request $request,$id)
    {
       $patient = Patient::where('id',$id)->first();
       $fase = [ 0 => 'Pre-Hemodiálisis',
                 1 => 'Trans-Hemodiálisis',
                 2 => 'Post-Hemodiálisis'
                ];

        $nurseValo = NurseEvaluation::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','ASC')->get();
        if (($nurseValo->count() > 0)) {
            return view('treatment.formNurseValo', compact('nurseValo','patient'));
            }
        for ($i=0; $i < 3 ; $i++) {
            NurseEvaluation::create([
                	'patient_id' => $id,
                    'nurse_valuation' => '',
                	'fase' => $fase[$i],
                    'nurse_intervention' => '',
                ]);
            }
            $nurseValo = NurseEvaluation::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','ASC')->get();
            return view('treatment.formNurseValo', compact('nurseValo','patient'));
    }
    public function createMedicineAdmin(Request $request,$id)
    {
        $medicineAdministration = MedicationAdministration::where(['patient_id' => $id, 'history' =>  0])
            ->whereDate('created_at', now())
            ->orderBy('created_at','DESC')
            ->get();
        $patient = Patient::where('id',$id)->first();
        $users = User::where('position','NURSE')->get();
        $doubleVerification = DoubleVerification::where(['patient_id' =>  $patient->id, 'history' =>  0])
        ->whereDate('created_at', now())
        ->first();
        $medicines = Medicine::all();
        if ($medicineAdministration) {
            return view('treatment.formMedicineA', compact('id','medicineAdministration','users','medicines','patient','doubleVerification'))->with('success', 'Medicamento asignado exitosamente');
        }
        return view('treatment.formMedicineA', compact('id','users','medicines','patient'));
    }
    public function fill(Request $request)
    {
        $validator = $request->validate([
            'date_hour' => 'required|date',
            'vascular_access' => 'required|in:fistula,catheter',
            'catheter_type' => 'nullable|in:tunneling,no_tunneling',
            'implantation' => 'required|in:femoral,yugular,subclavia,brazo,antebrazo',
            'needle_mesure' => 'nullable|integer',
            'machine_number' => 'required|string',
            'session_number' => 'required|integer',
            'side' => 'required|in:right,left',
            'collocation_date' => 'required|date',
            'serology' => 'required|in:positivo,negativo',
            'serology_date' => 'required|date',
            'blood_type' => 'required|string',
            'allergy' => 'required|string',
            'diagnostic' => 'required|array',
        ]);
        $diagnostic = implode(',', array_map(function($item) {
            return explode('-', $item)[0];
        }, $request->input('diagnostic')));
        $dialysisMonitoring = DialysisMonitoring::updateOrCreate(
            ['patient_id' => $request->input('patient_id'), 'history' => 0],
            [
                'date_hour' => $request->input('date_hour'),
                'machine_number' => $request->input('machine_number'),
                'session_number' => $request->input('session_number'),
                'vascular_access' => $request->input('vascular_access'),
                'catheter_type' => $request->input('catheter_type'),
                'implantation' => $request->input('implantation'),
                'needle_mesure' => $request->input('needle_mesure'),
                'side' => $request->input('side'),
                'collocation_date' => $request->input('collocation_date'),
                'serology' => $request->input('serology'),
                'serology_date' => $request->input('serology_date'),
                'blood_type' => $request->input('blood_type'),
                'allergy' => $request->input('allergy'),
                'diagnostic' => $diagnostic,
            ]
        );
        return redirect()->route('treatment.index')->with('success', 'Monitoreo de diálisis guardado exitosamente');

    }
    public function fillPres(Request $request)
    {
        $patient = $request->validate(['patient_id' => 'required|integer|exists:patient,id']);
        $assignedDialyzer = $this->assignedDialyzer($patient['patient_id']);
        if ($assignedDialyzer !== null) {
            $request->merge(['type_dialyzer' => $assignedDialyzer]);
        }

       $validator = $request->validate([
            'type_dialyzer' => 'required|in:HF80S,F6ELISIO21H,F6ELISIO19H',
            'time' => 'required|numeric|min:10|max:300',
            'blood_flux' => 'required|string',
            'flux_dialyzer' => 'required|string',
            'heparin' => 'required|string',
            'schedule_ultrafilter' => 'required|numeric',
            'profile_ultrafilter' => 'nullable|string',
            'sodium_profile' => 'nullable|string',
            'machine_temperature' => 'required|string',
        ]);
        $dialysisPrescription = DialysisPrescription::updateOrCreate(
            ['patient_id' => $request->input('patient_id'), 'history' => 0],
            [
            'type_dialyzer' => $request->input('type_dialyzer'),
            'time' => $request->input('time'),
            'blood_flux' => $request->input('blood_flux'),
            'flux_dialyzer' => $request->input('flux_dialyzer'),
            'heparin' => $request->input('heparin'),
            'schedule_ultrafilter' => $request->input('schedule_ultrafilter'),
            'profile_ultrafilter' => $request->input('profile_ultrafilter'),
            'sodium_profile' => $request->input('sodium_profile'),
            'machine_temperature' => $request->input('machine_temperature'),
            ]
        );

        return redirect()->route('treatment.index')->with('success', 'Prescripción de diálisis guardada exitosamente');
    }
    public function fillPreHemo(Request $request){
        $validator = $request->validate([
            'reuse_number' => 'nullable|numeric',
            'sitting_blood_pressure' => 'nullable|string',
            'standing_blood_pressure' => 'nullable|string',
            'body_temperature' => 'nullable|numeric',
            'heart_rate' => 'nullable|numeric',
            'respiratory_rate' => 'nullable|numeric',
            'oxygen_saturation' => 'nullable|numeric',
            'conductivity' => 'nullable|numeric',
            'destrostix' => '|numeric',
            'pallor_skin' => 'nullable|in:low,medium,high,N/A,N/P',
            'itchiness' => 'nullable|in:low,medium,high,N/A,N/P',
            'edema' => 'nullable|in:low,medium,high,N/A,N/P',
            'vascular_access_conditions' => 'nullable|string',
            'fall_risk' => 'nullable|in:low,medium,high',
            'observations' => 'nullable|string',
        ]);
        $preHemodialysis = PreHemodialysis::updateOrCreate(
            ['patient_id' => $request->input('patient_id'), 'history' => 0],
            [
            'reuse_number' => $request->input('reuse_number'),
            'sitting_blood_pressure' => $request->input('sitting_blood_pressure'),
            'standing_blood_pressure' => $request->input('standing_blood_pressure'),
            'body_temperature' => $request->input('body_temperature'),
            'heart_rate' => $request->input('heart_rate'),
            'respiratory_rate' => $request->input('respiratory_rate'),
            'oxygen_saturation' => $request->input('oxygen_saturation'),
            'conductivity' => $request->input('conductivity'),
            'dextrostix' => $request->input('dextrostix',0),
            'itchiness' => $request->input('itchiness'),
            'pallor_skin' => $request->input('pallor_skin'),
            'edema' => $request->input('edema'),
            'vascular_access_conditions' => $request->input('vascular_access_conditions'),
            'fall_risk' => $request->input('fall_risk'),
            'observations' => $request->input('observations'),
            ]
        );
        return redirect()->route('treatment.index')->with('success', 'Datos de la pre-diálisis guardada exitosamente');

    }
    public function fillWeight(Request $request){
        $data = $request->validate([
            'patient_id' => 'required|integer|exists:patient,id',
            'previous_initial_weight' => 'numeric',
            'previous_final_weight' => 'numeric',
            'previous_weight_gain' => 'numeric',
            'initial_weight' => 'nullable|numeric',
            'dry_weight' => 'numeric',
            'weight_gain' => 'numeric',
        ]);

        \DB::transaction(function () use ($data) {
            $patientId = $data['patient_id'];
            $preHemodialysis = PreHemodialysis::where([
                'patient_id' => $patientId,
                'history' => 0,
            ])->lockForUpdate()->first();

            if (!$preHemodialysis) {
                $previousPreHemodialysis = PreHemodialysis::where([
                    'patient_id' => $patientId,
                    'history' => 1,
                ])->orderBy('id', 'DESC')->lockForUpdate()->first();

                $preHemodialysis = new PreHemodialysis();
                $preHemodialysis->patient_id = $patientId;
                $preHemodialysis->history = 0;
                $preHemodialysis->reuse_number = $previousPreHemodialysis
                    ? (int) $previousPreHemodialysis->reuse_number + 1
                    : 1;
            }

            $preHemodialysis->fill([
                'previous_initial_weight' => $data['previous_initial_weight'] ?? 0,
                'previous_final_weight' => $data['previous_final_weight'] ?? 0,
                'previous_weight_gain' => $data['previous_weight_gain'] ?? 0,
                'initial_weight' => $data['initial_weight'] ?? null,
                'dry_weight' => $data['dry_weight'] ?? 0,
                'weight_gain' => $data['weight_gain'] ?? 0,
            ]);
            $preHemodialysis->save();
        }, 3);

        return redirect()->route('treatment.index')->with('success', 'Pesos guardados correctamente.');

    }
    public function fillTransHemo(Request $request){

        $request->validate([
            'patient_id' => 'required|array',
            'patient_id.*' => 'required|integer|exists:patient,id',
            'time' => 'required|array',
            'time.*' => 'required|date_format:H:i',
            'arterial_pressure_sistolica.*' => 'nullable|numeric',
            'arterial_pressure_diastolica.*' => 'nullable|numeric',
            'mean_pressure.*' => 'nullable|numeric',
            'heart_rate.*' => 'nullable|numeric',
            'respiratory_rate.*' => 'nullable|numeric',
            'temperature.*' => 'nullable|numeric',
            'arterial_pressure_monitor.*' => 'nullable|numeric',
            'venous_pressure_monitor.*' => 'nullable|numeric',
            'transmembrane_pressure_monitor.*' => 'nullable|numeric',
            'blood_flow.*' => 'nullable|numeric',
            'ultrafiltration.*' => 'nullable|numeric',
            'heparin.*' => 'nullable|numeric',
            'observations.*' => 'nullable|string',
        ], [
            'time.*.required' => 'La hora de cada registro es obligatoria.',
            'time.*.date_format' => 'La hora debe tener un formato válido.',
            '*.numeric' => 'Los valores clínicos capturados deben ser numéricos.',
        ]);

        foreach ($request->input('time') as $key => $value) {
            $time = Carbon::createFromFormat('H:i', $value)->format('H:i:s');
            $transHemodialysis = TransHemodialysis::where([
                'patient_id' => $request->input("patient_id.$key"),
                'time' => $time,
                'history' => 0,
            ])->first();

            if (! $transHemodialysis) {
                continue;
            }

            $values = [];
            $systolic = $request->input("arterial_pressure_sistolica.$key");
            $diastolic = $request->input("arterial_pressure_diastolica.$key");
            if ($systolic !== null && $diastolic !== null) {
                $values['arterial_pressure'] = $systolic.'/'.$diastolic;
            }

            foreach ([
                'mean_pressure',
                'heart_rate',
                'respiratory_rate',
                'temperature',
                'arterial_pressure_monitor',
                'venous_pressure_monitor',
                'transmembrane_pressure_monitor',
                'blood_flow',
                'ultrafiltration',
                'heparin',
            ] as $field) {
                $fieldValue = $request->input("$field.$key");
                if ($fieldValue !== null) {
                    $values[$field] = $fieldValue;
                }
            }

            if ($request->has("observations.$key")) {
                $values['observations'] = $request->input("observations.$key", '');
            }

            if ($values) {
                $transHemodialysis->update($values);
            }
        }

        return redirect()->route('treatment.index')->with('success', 'Transhemodiálisis guardada correctamente.');
    }
    public function fillPostHemo(Request $request){
        $validator = $request->validate([
            'patient_id' => 'required|integer|exists:patient,id',
            'final_ultrafiltration' => 'nullable|numeric',
            'treated_blood' => 'nullable|numeric',
            'ktv' => 'nullable|numeric',
            'patient_temperature' => 'nullable|numeric',
            'blood_pressure_stand' => 'nullable|string',
            'blood_pressure_sit' => 'nullable|string',
            'respiratory_rate' => 'nullable|numeric',
            'heart_rate' => 'nullable|numeric',
            'weight_out' => 'nullable|numeric',
            'fall_risk' => 'required|string|in:high,medium,low',
        ], [
            'patient_id.required' => 'No se encontró el paciente del tratamiento.',
            'patient_id.exists' => 'No se encontró el paciente del tratamiento.',
            'fall_risk.required' => 'Debe seleccionar el riesgo de caída.',
            'fall_risk.in' => 'El riesgo de caída seleccionado no es válido.',
        ]);

        $postHemoDialysis = PostHemoDialysis::updateOrCreate(
            ['patient_id' => $request->input('patient_id'), 'history' => 0],
            [
            'final_ultrafiltration' => $request->input('final_ultrafiltration') ?? '',
            'treated_blood' => $request->input('treated_blood') ?? '',
            'ktv' => $request->input('ktv') ?? '',
            'patient_temperature' => $request->input('patient_temperature') ?? '',
            'blood_pressure_stand' => $request->input('blood_pressure_stand') ?? '',
            'blood_pressure_sit' => $request->input('blood_pressure_sit') ?? '',
            'respiratory_rate' => $request->input('respiratory_rate') ?? '',
            'heart_rate' => $request->input('heart_rate') ?? '',
            'weight_out' => $request->input('weight_out') ?? '',
            'fall_risk' => $request->input('fall_risk'),
            ]
        );
        return redirect()->route('treatment.index')->with('success', 'Datos de guardados exitosamente');
    }
    public function fillEvaluation(Request $request){
        $validator = $request->validate([
            'fase.*' => 'required|string',
            'hour.*' => 'required|date_format:H:i',
            'result.*' => 'required|numeric',
            // 'fall_risk_trans.*' => 'required|string',
        ]);

        foreach ($request->input('fase') as $key => $value) {
            EvaluationRisk::updateOrCreate(
            ['patient_id' => $request->input('patient_id')[$key],
             'fase' => $value,'history' => 0],
            [
            'hour' =>  $request->input('hour')[$key],
            'fase' => $request->input('fase')[$key],
            'result' => $request->input('score')[$key],
            // 'fall_risk_trans' => $request->input('fall_risk_trans')[$key] ?? null,
            ]
            );
        }
        return redirect()->route('treatment.index')->with('success', 'Datos de guardados exitosamente');
    }
    public function fillNurseEvaluation(Request $request){
        $validator = $request->validate([
            'fase.*' => 'required|string',
            'nurse_valuation' => 'nullable|array',
            'nurse_valuation.*' => 'nullable|string|max:800',
            'nurse_intervention' => 'nullable|array',
            'nurse_intervention.*' => 'nullable|string|max:800',
        ], [
            'nurse_valuation.*.max' => 'La valoración de enfermería no debe exceder los 800 caracteres.',
            'nurse_intervention.*.max' => 'La intervención de enfermería no debe exceder los 800 caracteres.',
        ]);
        foreach ($request->input('fase') as $key => $value) {
            NurseEvaluation::updateOrCreate(
            ['patient_id' => $request->input('patient_id')[$key],
            'history' => 0,
             'fase' => $value],
            [
            'nurse_valuation' => $request->input("nurse_valuation.$key") ?? '',
            'nurse_intervention' => $request->input("nurse_intervention.$key") ?? '',
            ]
            );
        }
        return redirect()->route('treatment.index')->with('success', 'Datos de guardados exitosamente');
    }
    public function fillOxygenTherapy(Request $request){
        $validator = $request->validate([
            'patient_id' => 'required|integer',
            'initial_oxygen_saturation' => 'nullable|numeric',
            'final_oxygen_saturation' => 'nullable|numeric',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
            'oxygen_flow' => 'nullable|numeric',
        ]);

        $oxygenTherapy = OxygenTherapy::updateOrCreate(
            ['patient_id' => $request->input('patient_id'), 'history' => 0],
            [
                'initial_oxygen_saturation' => $request->input('initial_oxygen_saturation'),
                'final_oxygen_saturation' => $request->input('final_oxygen_saturation'),
                'start_time' => $request->input('start_time'),
                'end_time' => $request->input('end_time'),
                'oxygen_flow' => $request->input('oxygen_flow'),
            ]
        );

        return redirect()->route('treatment.index')->with('success', 'Terapia de oxígeno guardada exitosamente');
    }
    public function fillMedicineAdmin(Request $request)
    {
        $validator = $request->validate([
            'nurse_prepare_id' => 'required|integer',
            'nurse_admin_id' => 'required|integer',
            'medicine_id' => 'required|integer',
            'dilution' => 'required|string',
            'velocity' => 'required|string',
            'hour' => 'required|date_format:H:i',
            'due_date' => 'required|date_format:Y-m',
        ]);

        $validator = $request->validate([
            'correct_medication' => 'nullable|boolean',
            'correct_dosage' => 'nullable|boolean',
            'correct_dilution' => 'nullable|boolean',
            'correct_time' => 'nullable|boolean',
            'expiration_verification' => 'nullable|boolean',
            'medication_record' => 'nullable|boolean',
            'patient_education' => 'nullable|boolean',
            'medication_identification' => 'nullable|boolean',
            'nurse_id' => 'nullable|integer|exists:users,id',
        ]);
        $medicineAdministration = MedicationAdministration::updateOrCreate(
            ['patient_id' => $request->input('patient_id'), 'medicine_id' => $request->input('medicine_id'), 'hour' => $request->input('hour'),'history' => 0],
            [
            'nurse_prepare_id' => $request->input('nurse_prepare_id'),
            'nurse_admin_id' => $request->input('nurse_admin_id'),
            'dilution' => $request->input('dilution'),
            'velocity' => $request->input('velocity'),
            'due_date' => $request->input('due_date') . '-01',
            ]
        );
        $doubleVerification = null;
        $medicine = Medicine::where('id',$request->input('medicine_id'))->first();
            if ($medicine->medicine_controlled ) {
                $doubleVerification = DoubleVerification::where(['patient_id' => $request->input('patient_id'), 'history' =>  0])
                ->whereDate('created_at', now())
                ->first();
                    if (!$doubleVerification) {
                        $doubleVerification = DoubleVerification::updateOrCreate(
                            ['patient_id' => $request->input('patient_id'), 'nurse_id' => $request->input('nurse_id'),'history' => 0],
                            [
                                'correct_medication' => $request->input('correct_medication', false),
                                'correct_dosage' => $request->input('correct_dosage', false),
                                'correct_dilution' => $request->input('correct_dilution', false),
                                'correct_time' => $request->input('correct_time', false),
                                'expiration_verification' => $request->input('expiration_verification', false),
                                'medication_record' => $request->input('medication_record', false),
                                'patient_education' => $request->input('patient_education', false),
                                'medication_identification' => $request->input('medication_identification', false),
                            ]
                        );
                        $doubleVerification = DoubleVerification::where(['patient_id' => $request->input('patient_id'), 'history' =>  0])
                        ->whereDate('created_at', now())
                        ->first();
                }
            }
        $patient = Patient::where('id',$medicineAdministration->patient_id)->first();
        $medicineAdministration = MedicationAdministration::where(['patient_id' => $request->input('patient_id'), 'history' =>  0])
            ->whereDate('created_at', now())
            ->orderBy('created_at','DESC')
            ->get();
        $doubleVerification = DoubleVerification::where(['patient_id' => $request->input('patient_id'), 'history' =>  0])
        ->whereDate('created_at', now())
        ->first();
        $users = User::where('position','NURSE')->get();
        $medicines = Medicine::all();
        return view('treatment.formMedicineA', compact('medicineAdministration','users','medicines','patient','doubleVerification'))->with('success', 'Medicamento asignado exitosamente');
    }
    public function fillTimeOut(Request $request)
    {
        $patientId = $request->input('patient_id');


        $validator = $request->validate([
                    'patient_name' => 'nullable|boolean',
                    'date_of_birth' => 'nullable|boolean',
                    'scheduled_procedure_2' => 'nullable|boolean',
                    'patient_id_badge' => 'nullable|boolean',
                    'nurse_sheet_identified' => 'nullable|boolean',
                    'hep_b_c_serology_m_4_months' => 'nullable|boolean',
                    'serology_m_6_months' => 'nullable|boolean',
                    'hd_machine_test_passed' => 'nullable|boolean',
                    'kit_per_vascular_access' => 'nullable|boolean',
                    'allergies' => 'nullable|boolean',
                    'dialyzer_per_prescription' => 'nullable|boolean',
                    'reprocessed_dialyzer_label' => 'nullable|boolean',
                    'vascular_access' => 'nullable|boolean',
                ]);
        $validator = $request->validate([
                    'patient_id_check' => 'nullable|boolean',
                    'scheduled_procedure' => 'nullable|boolean',
                    'dialysis_prescription' => 'nullable|boolean',
                    'dialyzer_check' => 'nullable|boolean',
                    'bleeding_check' => 'nullable|boolean',
                    'vascular_access_check' => 'nullable|boolean',
                ]);

        Verification::updateOrCreate(
            ['patient_id' => $patientId, 'history' => 0],
            [
                'patient_name' => $request->boolean('patient_name'),
                'date_of_birth' => $request->boolean('date_of_birth'),
                'scheduled_procedure' => $request->boolean('scheduled_procedure_2'),
                'patient_id_badge' => $request->boolean('patient_id_badge'),
                'nurse_sheet_identified' => $request->boolean('nurse_sheet_identified'),
                'hep_b_c_serology_m_4_months' => $request->boolean('hep_b_c_serology_m_4_months'),
                'serology_m_6_months' => $request->boolean('serology_m_6_months'),
                'hd_machine_test_passed' => $request->boolean('hd_machine_test_passed'),
                'kit_per_vascular_access' => $request->boolean('kit_per_vascular_access'),
                'allergies' => $request->boolean('allergies'),
                'dialyzer_per_prescription' => $request->boolean('dialyzer_per_prescription'),
                'reprocessed_dialyzer_label' => $request->boolean('reprocessed_dialyzer_label'),
                'vascular_access' => $request->boolean('vascular_access'),
            ]
        );

        TimeOut::updateOrCreate(
            ['patient_id' => $patientId, 'history' => 0],
            [
                'patient_identification' => $request->boolean('patient_id_check'),
                'scheduled_procedure' => $request->boolean('scheduled_procedure'),
                'dialysis_prescription' => $request->boolean('dialysis_prescription'),
                'dialyzer_check' => $request->boolean('dialyzer_check'),
                'bleeding_check' => $request->boolean('bleeding_check'),
                'vascular_access_check' => $request->boolean('vascular_access_check'),
            ]
        );

        return redirect()->route('treatment.index')->with('success', 'Verificación guardada correctamente.');
    }
    public function destroy($id)
    {
        $medicineAdministration = MedicationAdministration::findOrFail($id);
        $patient = Patient::where('id',$medicineAdministration->patient_id)->first();
        if ($medicineAdministration->medicine->medicine_controlled){
            $doubleVerification = DoubleVerification::where(['patient_id' =>  $patient->id, 'history' =>  0])
            ->whereDate('created_at', now())
            ->first();
            $doubleVerification->delete();
        }
        $doubleVerification = null;
        $medicineAdministration->delete();
        $users = User::where('position','NURSE')->get();
        $medicines = Medicine::all();

        $medicineAdministration = MedicationAdministration::where(['patient_id' => $patient->id, 'history' =>  0])
            ->whereDate('created_at', now())
            ->orderBy('created_at','DESC')
            ->get();
        return view('treatment.formMedicineA', compact('medicineAdministration','users','medicines','patient','doubleVerification'))->with('success', 'Medicamento eliminado exitosamente');
    }
    public function finaliceTreatment(Request $request,$id)
    {
        $selectedDate = $request->input('start_date');

        if ($selectedDate !== null) {
            if ($request->user()->position !== 'ROOT') {
                abort(403, 'Tratamiento de otra fecha no autorizado.');
            }

            $validator = Validator::make(
                $request->all(),
                ['start_date' => ['required', 'date_format:Y-m-d']],
                ['start_date.date_format' => 'La fecha seleccionada es inválida.']
            );

            if ($validator->fails()) {
                return redirect()->route('treatment.index')->with('Error', 'La fecha seleccionada es inválida.');
            }
        }

        try {
            \DB::beginTransaction();

            $today = today()->toDateString();
            $activePatient = null;

            if ($selectedDate !== null) {
                $activePatient = ActivePatient::where([
                    'patient_id' => $id,
                    'active' => 0,
                    'date' => $selectedDate,
                ])->lockForUpdate()->first();
            } else {
                $activePatient = ActivePatient::where([
                    'patient_id' => $id,
                    'active' => 0,
                    'date' => $today,
                ])->lockForUpdate()->first();

                if (!$activePatient) {
                    $emergencyDates = \App\Models\SchedulePatients::where([
                        'patient_id' => $id,
                        'schedules_id' => 5,
                    ])->toBase()->pluck('date');

                    $activePatient = ActivePatient::where([
                        'patient_id' => $id,
                        'active' => 0,
                    ])->whereIn('date', $emergencyDates)
                        ->whereHas('nursePatient', function ($query) {
                            $query->where('history', 0);
                        })
                        ->orderBy('date', 'DESC')
                        ->lockForUpdate()
                        ->first();
                }
            }

            if (!$activePatient) {
                $finishedQuery = ActivePatient::where('patient_id', $id)
                    ->where('active', 0)
                    ->whereHas('nursePatient', function ($query) {
                        $query->where('history', 1);
                    });

                if ($selectedDate !== null) {
                    $finishedQuery->whereDate('date', $selectedDate);
                } else {
                    $finishedQuery->where(function ($query) use ($today, $id) {
                        $query->whereDate('date', $today)
                            ->orWhereIn('date', \App\Models\SchedulePatients::where([
                                'patient_id' => $id,
                                'schedules_id' => 5,
                            ])->select('date'));
                    });
                }

                if ($finishedQuery->exists()) {
                    throw ValidationException::withMessages(['Error' => 'El tratamiento ya fue finalizado.']);
                }

                if ($selectedDate !== null) {
                    throw ValidationException::withMessages(['Error' => 'La fecha seleccionada no corresponde a un tratamiento activo.']);
                }

                $previousTreatment = ActivePatient::where([
                    'patient_id' => $id,
                    'active' => 0,
                ])->whereDate('date', '<', $today)
                    ->whereHas('nursePatient', function ($query) {
                        $query->where('history', 0);
                    })
                    ->exists();

                if ($previousTreatment) {
                    if ($request->user()->position !== 'ROOT') {
                        abort(403, 'Tratamiento de otra fecha no autorizado.');
                    }

                    throw ValidationException::withMessages(['Error' => 'Seleccione la fecha de inicio del tratamiento.']);
                }

                throw ValidationException::withMessages(['Error' => 'Tratamiento activo no encontrado.']);
            }

            $nursePatients = NursePatient::where([
                'active_patient_id' => $activePatient->id,
                'history' => 0,
            ])->lockForUpdate()->first();

            if (!$nursePatients) {
                throw ValidationException::withMessages(['Error' => 'El tratamiento ya fue finalizado.']);
            }

            if ($request->user()->position !== 'ROOT' && $nursePatients->user_id !== $request->user()->id) {
                abort(403, 'No tiene permiso para finalizar este tratamiento.');
            }

            $isEmergency = \App\Models\SchedulePatients::where([
                'patient_id' => $id,
                'schedules_id' => 5,
                'date' => $activePatient->date,
            ])->exists();

            $exceptionalStartDate = null;

            if ($activePatient->date !== $today && !$isEmergency) {
                if ($request->user()->position !== 'ROOT') {
                    abort(403, 'Tratamiento de otra fecha no autorizado.');
                }

                if ($selectedDate === null) {
                    throw ValidationException::withMessages(['Error' => 'Seleccione la fecha de inicio del tratamiento.']);
                }

                $exceptionalStartDate = $activePatient->date;
            }

            $dialysisMonitoring = DialysisMonitoring::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
            if (!$dialysisMonitoring) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar el monitoreo de diálisis']);
            }
            $dialysisMonitoring->history = 1;
            $dialysisMonitoring->save();

            $dialysisPrescription = DialysisPrescription::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
            if (!$dialysisPrescription) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar la prescripción de diálisis']);
            }
            $dialysisPrescription->history = 1;
            $dialysisPrescription->save();

            $preHemodialysis = PreHemodialysis::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
            if (!$preHemodialysis) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar la pre-diálisis']);
            }
            $preHemodialysis->history = 1;
            $preHemodialysis->save();

            $transHemodialysis = TransHemodialysis::where(['patient_id' => $id, 'history' =>  0])->orderBy('time','ASC')->get();
            if ($transHemodialysis->isEmpty()) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar la transhemodiálisis']);
            }
            foreach ($transHemodialysis as $trans) {
                $trans->history = 1;
                $trans->save();
            }

            $postHemoDialysis = PostHemoDialysis::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
            if (!$postHemoDialysis) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar la post-diálisis']);
            }
            $postHemoDialysis->history = 1;
            $postHemoDialysis->save();

            $evaluationRisk = EvaluationRisk::where(['patient_id' => $id, 'history' =>  0])->orderBy('hour','ASC')->get();
            if ($evaluationRisk->count() == 0) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar la evaluación de dolor']);
            }
            foreach ($evaluationRisk as $eval) {
                $eval->history = 1;
                $eval->save();
            }

            $nurseValo = NurseEvaluation::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','ASC')->get();
            if ($nurseValo->count() == 0) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar la evaluación de enfermería']);
            }
            foreach ($nurseValo as $nurse) {
                $nurse->history = 1;
                $nurse->save();
            }
             $timeOut = TimeOut::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
            if (!$timeOut) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar tiempo fuera']);
            }
            $timeOut->history = 1;
            $timeOut->save();

             $verification = Verification::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
            if (!$verification) {
                throw ValidationException::withMessages(['Error' => 'Primero debe llenar verificación pre procedimiento']);
            }
            $verification->history = 1;
            $verification->save();

            $medicineAdministration = MedicationAdministration::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','ASC')->get();
            foreach ($medicineAdministration as $medicine) {
                $medicine->history = 1;
                $medicine->save();
            }
            $oxygenTherapy = OxygenTherapy::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','DESC')->first();
            if ($oxygenTherapy) {
                $oxygenTherapy->history = 1;
                $oxygenTherapy->save();
            }
            $doubleVerification = DoubleVerification::where(['patient_id' => $id, 'history' =>  0])->orderBy('id','ASC')->first();
            if ($doubleVerification) {
                $doubleVerification->history = 1;
                $doubleVerification->save();
            }
            $nursePatients->finalized_by = $request->user()->id;
            $nursePatients->finalized_at = now();
            $nursePatients->exceptional_start_date = $exceptionalStartDate;
            $nursePatients->history = 1;
            $nursePatients->save();

            \DB::commit();

            return redirect()->route('treatment.index')->with('success', 'Tratamiento finalizado correctamente.');
        } catch (ValidationException $e) {
            \DB::rollBack();
            $message = $e->errors()['Error'][0] ?? 'No fue posible finalizar el tratamiento.';

            return redirect()->route('treatment.index')->with('Error', $message);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            \DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            \DB::rollBack();
            \Log::error('Error inesperado al finalizar tratamiento.', [
                'patient_id' => $id,
                'finalized_by' => $request->user()->id,
            ]);

            return redirect()->route('treatment.index')->with('Error', 'No fue posible finalizar el tratamiento.');
        }
    }

}
