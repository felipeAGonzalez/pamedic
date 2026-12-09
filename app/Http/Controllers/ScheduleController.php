<?php

namespace App\Http\Controllers;

use App\Models\Schedule;
use App\Models\Patient;
use App\Models\SchedulePatients;
use App\Models\PatientScheduleSlot;
use App\Models\ScheduleCloneBatch;
use App\Models\ActivePatient;
use App\Models\NursePatient;
use App\Models\DialysisPrescription;
use App\Models\DialysisMonitoring;
use App\Models\Machine;
use App\Models\Supply;
use App\Models\SupplyOrder;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Barryvdh\DomPDF\Facade\Pdf;


class ScheduleController extends Controller
{
    private function emptyWeek()
    {
        return [
            'Monday'    => collect(),
            'Tuesday'   => collect(),
            'Wednesday' => collect(),
            'Thursday'  => collect(),
            'Friday'    => collect(),
            'Saturday'  => collect(),
        ];
    }

    public function index($year = null, $week = null)
    {
        $week = $week ?? now()->weekOfYear;
        $year = $year ?? now()->year;

        $inicioSemana = Carbon::now()
            ->setISODate($year, $week)
            ->startOfWeek(Carbon::MONDAY);

        $finSemana = Carbon::now()
            ->setISODate($year, $week)
            ->endOfWeek(Carbon::SATURDAY);

        $range = $inicioSemana->format('d M') . ' - ' . $finSemana->format('d M');
        $dates = [];
        foreach (array_keys($this->emptyWeek()) as $offset => $day) {
            $dates[$day] = $inicioSemana->copy()->addDays($offset)->toDateString();
        }

        $machines = Machine::orderBy('id')->get();

        $registros = SchedulePatients::with(['patient','machine', 'habitualSchedule'])
            ->whereBetween('date', [$inicioSemana, $finSemana])
            ->get();
        $vascularAccessCounts = $this->attachVascularAccess($registros);
        $vascularAccessCountsByDate = $this->vascularAccessCountsByDate($registros, $dates);
        $this->attachNiproIndicator($registros);

        $agenda = [
            1 => $this->emptyWeek(),
            2 => $this->emptyWeek(),
            3 => $this->emptyWeek(),
            4 => $this->emptyWeek(),
        ];

        foreach ($registros as $registro) {
            $dia = Carbon::parse($registro->date)->format('l');
            $agenda[$registro->schedules_id][$dia][] = $registro;
        }
        $prevWeek = Carbon::now()->setISODate($year,$week)->subWeek();
        $nextWeek = Carbon::now()->setISODate($year,$week)->addWeek();
        $cloneBatch = ScheduleCloneBatch::where('source_year', $year)
            ->where('source_week', $week)
            ->where('status', 'active')
            ->latest('id')
            ->first();
        $cloneUndo = $cloneBatch ? $this->cloneUndoState($cloneBatch) : null;
        $habitualScheduleEstablished = PatientScheduleSlot::exists();
        $canSealHabitualSchedule = in_array(auth()->user()->position, ['RECEPCIONIST', 'ROOT'], true);


        return view('schedule.index', [
            'agenda' => $agenda,
            'machines' => $machines,
            'week' => $week,
            'year' => $year,
            'range' => $range,
            'dates' => $dates,
            'prevWeek' => $prevWeek,
            'nextWeek' => $nextWeek,
            'cloneBatch' => $cloneBatch,
            'cloneUndo' => $cloneUndo,
            'vascularAccessCounts' => $vascularAccessCounts,
            'vascularAccessCountsByDate' => $vascularAccessCountsByDate,
            'habitualScheduleEstablished' => $habitualScheduleEstablished,
            'canSealHabitualSchedule' => $canSealHabitualSchedule,
        ]);
    }


    public function printPdf($year, $week)
    {
        $inicioSemana = Carbon::now()
            ->setISODate($year, $week)
            ->startOfWeek(Carbon::MONDAY);

        $finSemana = Carbon::now()
            ->setISODate($year, $week)
            ->endOfWeek(Carbon::SATURDAY);

        $machines = Machine::orderBy('id')->get();

        $registros = SchedulePatients::with(['patient', 'machine'])
            ->whereBetween('date', [$inicioSemana, $finSemana])
            ->get();
        $vascularAccessCounts = $this->attachVascularAccess($registros);

        $niproPatientIds = $this->niproPatientIds($registros);

        $agenda = [
            1 => $this->emptyWeek(),
            2 => $this->emptyWeek(),
            3 => $this->emptyWeek(),
            4 => $this->emptyWeek(),
        ];

        foreach ($registros as $registro) {
            $dia = Carbon::parse($registro->date)->format('l');
            if (isset($agenda[$registro->schedules_id])) {
                $agenda[$registro->schedules_id][$dia][] = $registro;
            }
        }

        $meses = [
            1 => 'ENERO', 2 => 'FEBRERO', 3 => 'MARZO', 4 => 'ABRIL',
            5 => 'MAYO', 6 => 'JUNIO', 7 => 'JULIO', 8 => 'AGOSTO',
            9 => 'SEPTIEMBRE', 10 => 'OCTUBRE', 11 => 'NOVIEMBRE', 12 => 'DICIEMBRE',
        ];

        $mesInicio = $meses[$inicioSemana->month];
        $mesFin    = $meses[$finSemana->month];
        $weekLabel = "SEMANA {$week} DEL {$inicioSemana->format('d')} DE {$mesInicio} AL {$finSemana->format('d')} DE {$mesFin} DEL {$year}";

        $diasNombres = [
            'Monday' => 'Lunes', 'Tuesday' => 'Martes', 'Wednesday' => 'Miércoles',
            'Thursday' => 'Jueves', 'Friday' => 'Viernes', 'Saturday' => 'Sábado',
        ];

        $days   = [];
        $cursor = $inicioSemana->copy();
        foreach ($diasNombres as $en => $es) {
            $days[] = ['key' => $en, 'name' => $es, 'date' => $cursor->format('d')];
            $cursor->addDay();
        }

        $turnLabels = [
            1 => 'PRIMER TURNO DE 6:00 A.M. A 9:30 A.M.',
            2 => 'SEGUNDO TURNO DE 10:00 A.M. A 13:30 P.M.',
            3 => 'TERCER TURNO DE 14:00 P.M. A 17:30 P.M.',
            4 => 'CUARTO TURNO DE 17:30 P.M. A 21:00 P.M.',
        ];

        $pdf = Pdf::loadView('schedule.pdf', compact(
            'agenda', 'machines', 'days', 'weekLabel', 'turnLabels', 'week', 'year', 'niproPatientIds',
            'vascularAccessCounts'
        ))->setPaper('legal', 'landscape');

        return $pdf->stream("Programacion-Semana-{$week}-{$year}.pdf");
    }

    public function searchPatients(Request $request)
    {
        $request->merge(['search' => trim((string) $request->query('search'))]);
        $data = $request->validate([
            'search' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $patients = Patient::query()
            ->whereNull('linked_patient_id')
            ->where(function ($query) use ($data) {
                $search = $data['search'];
                $query->where('expedient_number', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('last_name_two', 'like', "%{$search}%");
            })
            ->orderBy('name')
            ->orderBy('last_name')
            ->limit(15)
            ->get(['id', 'expedient_number', 'name', 'last_name', 'last_name_two']);

        return response()->json(['patients' => $patients]);
    }

    public function assignPatient(Request $request)
    {
        $data = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patient,id'],
            'schedules_id' => ['required', 'integer', 'exists:schedules,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
            'assignment_type' => ['nullable', 'in:habitual,temporary'],
            'attendance_mode' => ['required_with:dialyzer_use', 'nullable', 'in:insured,private'],
            'dialyzer_use' => ['required_with:attendance_mode', 'nullable', 'in:reusable,disposable'],
        ]);
        $data['assignment_type'] ??= 'habitual';

        $schedule = Schedule::findOrFail($data['schedules_id']);
        if ($schedule->schedule_type === 'emergency') {
            return response()->json(['message' => 'El horario especial no se administra desde esta cuadrícula.'], 422);
        }

        try {
            $record = DB::transaction(function () use ($data) {
                Machine::whereKey($data['machine_id'])->lockForUpdate()->firstOrFail();
                Patient::whereKey($data['patient_id'])->whereNull('linked_patient_id')->lockForUpdate()->firstOrFail();

                $occupied = SchedulePatients::where('schedules_id', $data['schedules_id'])
                    ->whereDate('date', $data['date'])
                    ->where('machine_id', $data['machine_id'])
                    ->lockForUpdate()
                    ->exists();

                if ($occupied) {
                    throw new ConflictHttpException('La máquina ya está ocupada en este día y turno.');
                }

                $alreadyScheduled = SchedulePatients::where('patient_id', $data['patient_id'])
                    ->whereDate('date', $data['date'])
                    ->lockForUpdate()
                    ->exists();

                if ($alreadyScheduled) {
                    throw new ConflictHttpException('El paciente ya está programado para este día.');
                }

                $activePatient = ActivePatient::where('patient_id', $data['patient_id'])
                    ->whereDate('date', $data['date'])
                    ->lockForUpdate()
                    ->first();

                if ($activePatient) {
                    throw new ConflictHttpException('El paciente ya tiene asistencia registrada para este día.');
                }

                $habitualSchedule = null;
                if ($data['assignment_type'] === 'habitual' && PatientScheduleSlot::exists()) {
                    $weekday = Carbon::parse($data['date'])->isoWeekday();
                    $patientSlot = PatientScheduleSlot::where('patient_id', $data['patient_id'])
                        ->where('weekday', $weekday)
                        ->lockForUpdate()
                        ->first();
                    if ($patientSlot?->active) {
                        throw new ConflictHttpException('El paciente ya tiene un horario habitual para este día.');
                    }

                    $occupiedHabitualSlot = PatientScheduleSlot::where([
                        'weekday' => $weekday,
                        'schedules_id' => $data['schedules_id'],
                        'machine_id' => $data['machine_id'],
                        'active' => true,
                    ])->lockForUpdate()->exists();
                    if ($occupiedHabitualSlot) {
                        throw new ConflictHttpException('Este lugar pertenece al horario habitual de otro paciente. Agréguelo solo para esta semana.');
                    }

                    if ($patientSlot) {
                        $patientSlot->update([
                            'schedules_id' => $data['schedules_id'],
                            'machine_id' => $data['machine_id'],
                            'active' => true,
                            'updated_by' => auth()->id(),
                        ]);
                        $habitualSchedule = $patientSlot;
                    } else {
                        $habitualSchedule = PatientScheduleSlot::create([
                            'patient_id' => $data['patient_id'],
                            'weekday' => $weekday,
                            'schedules_id' => $data['schedules_id'],
                            'machine_id' => $data['machine_id'],
                            'active' => true,
                            'created_by' => auth()->id(),
                            'updated_by' => auth()->id(),
                        ]);
                    }
                }

                $record = SchedulePatients::create([
                    'schedules_id' => $data['schedules_id'],
                    'patient_id' => $data['patient_id'],
                    'date' => $data['date'],
                    'machine_id' => $data['machine_id'],
                    'continue_schedule' => true,
                    'patient_schedule_slot_id' => $habitualSchedule?->id,
                    'is_temporary' => $data['assignment_type'] === 'temporary',
                ]);

                if (isset($data['attendance_mode'], $data['dialyzer_use'])) {
                    $preferences = array_intersect_key($data, array_flip(['attendance_mode', 'dialyzer_use']));
                    $record->update($preferences);
                    $habitualSchedule?->update($preferences);
                }

                ActivePatient::create([
                    'patient_id' => $data['patient_id'],
                    'date' => $data['date'],
                    'active' => 1,
                ]);

                return $record;
            });

            $record->load(['patient', 'habitualSchedule']);
            $this->attachVascularAccess(collect([$record]));
            $this->attachNiproIndicator(collect([$record]));

            return response()->json([
                'message' => 'Paciente agregado al horario correctamente.',
                'vascular_access' => $record->vascular_access,
                'is_temporary' => $record->is_temporary,
                'html' => view('schedule.partials.patient-card', [
                    'record' => $record,
                    'canEdit' => true,
                ])->render(),
            ], 201);
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                return response()->json(['message' => 'El paciente o la máquina acaban de ser ocupados por otro usuario.'], 409);
            }

            throw $exception;
        }
    }

    public function updateAppointmentPreferences(Request $request, $id)
    {
        $data = $request->validate([
            'attendance_mode' => ['required', 'in:insured,private'],
            'dialyzer_use' => ['required', 'in:reusable,disposable'],
            'save_as_habitual' => ['sometimes', 'boolean'],
        ]);

        $record = DB::transaction(function () use ($request, $id, $data) {
            $record = SchedulePatients::whereKey($id)->lockForUpdate()->firstOrFail();
            $preferences = [
                'attendance_mode' => $data['attendance_mode'],
                'dialyzer_use' => $data['dialyzer_use'],
            ];

            if ($request->boolean('save_as_habitual')) {
                $slot = PatientScheduleSlot::where('patient_id', $record->patient_id)
                    ->where('weekday', $record->date->isoWeekday())
                    ->where('active', true)->lockForUpdate()->first();

                if (! $slot) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'save_as_habitual' => 'Este paciente no tiene un lugar habitual para ese día. Guarda el cambio solo para esta cita o establece primero su lugar habitual.',
                    ]);
                }

                $slot->update($preferences + ['updated_by' => $request->user()->id]);
            }

            $record->update($preferences);

            return $record;
        }, 3);

        $message = $request->boolean('save_as_habitual')
            ? 'Preferencias guardadas en esta cita y en el horario habitual.'
            : 'Preferencias de la cita guardadas correctamente.';
        if ($request->expectsJson()) {
            $record->load(['patient', 'habitualSchedule']);
            $this->attachVascularAccess(collect([$record]));
            $this->attachNiproIndicator(collect([$record]));

            return response()->json([
                'message' => $message,
                'html' => view('schedule.partials.patient-card', ['record' => $record, 'canEdit' => true])->render(),
            ]);
        }

        return back()->with('success', $message);
    }

    public function sealHabitualSchedule(Request $request, int $year, int $week)
    {
        abort_unless(in_array($request->user()->position, ['RECEPCIONIST', 'ROOT'], true), 403);

        if (PatientScheduleSlot::exists()) {
            return back()->with('error', 'El horario habitual ya fue establecido.');
        }

        $start = Carbon::now()->setISODate($year, $week)->startOfWeek(Carbon::MONDAY);
        $end = $start->copy()->endOfWeek(Carbon::SATURDAY);

        try {
            $created = DB::transaction(function () use ($start, $end, $request) {
            $weekRecords = SchedulePatients::withTrashed()
                ->whereBetween('date', [$start, $end])
                ->where('schedules_id', '!=', 5)
                ->where('continue_schedule', true)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $selectedBySlot = $weekRecords
                ->groupBy(fn ($record) => $record->date->toDateString().'|'.$record->schedules_id.'|'.$record->machine_id)
                ->map(fn ($records) => $records->first(fn ($record) => $record->trashed()) ?? $records->first())
                ->values();

            $patientDays = $selectedBySlot
                ->groupBy(fn ($record) => $record->patient_id.'|'.$record->date->toDateString());
            $ambiguousPatientDay = $patientDays->first(function ($records) {
                $activeRecords = $records->filter(fn ($record) => ! $record->trashed());

                return $activeRecords->count() > 1
                    || ($activeRecords->isEmpty() && $records->count() > 1);
            });
            if ($ambiguousPatientDay) {
                throw new ConflictHttpException('No se puede establecer el horario habitual porque un paciente aparece más de una vez el mismo día.');
            }

            $selected = $patientDays
                ->map(fn ($records) => $records->first(fn ($record) => ! $record->trashed()) ?? $records->first())
                ->values();

            $selectedIds = $selected->pluck('id');
            SchedulePatients::withTrashed()
                ->whereBetween('date', [$start, $end])
                ->whereNotIn('id', $selectedIds)
                ->update(['is_temporary' => true]);

            foreach ($selected as $record) {
                $slot = PatientScheduleSlot::create([
                    'patient_id' => $record->patient_id,
                    'weekday' => $record->date->isoWeekday(),
                    'schedules_id' => $record->schedules_id,
                    'machine_id' => $record->machine_id,
                    'active' => true,
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                    'attendance_mode' => $record->attendance_mode,
                    'dialyzer_use' => $record->dialyzer_use,
                ]);
                $record->patient_schedule_slot_id = $slot->id;
                $record->is_temporary = false;
                $record->save();
            }

            return $selected->count();
            }, 3);
        } catch (ConflictHttpException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                return back()->with('error', 'No se puede establecer el horario habitual porque existen lugares repetidos.');
            }

            throw $exception;
        }

        return back()->with('success', "Horario habitual establecido con {$created} lugares.");
    }

    private function attachNiproIndicator($records): void
    {
        $niproPatientIds = $this->niproPatientIds($records);
        $records->each(fn ($record) => $record->setAttribute('uses_nipro', $niproPatientIds->has($record->patient_id)));
    }

    private function niproPatientIds($records)
    {
        $patientIds = $records->pluck('patient_id')->unique();

        return DialysisPrescription::whereIn('patient_id', $patientIds)
            ->where('history', 1)
            ->whereIn('id', function ($query) use ($patientIds) {
                $query->selectRaw('MAX(id)')
                    ->from('dialysis_prescription')
                    ->whereIn('patient_id', $patientIds)
                    ->where('history', 1)
                    ->groupBy('patient_id');
            })
            ->whereIn('type_dialyzer', ['F6ELISIO21H', 'F6ELISIO19H'])
            ->pluck('patient_id')->flip();
    }

    private function attachVascularAccess($records): array
    {
        $patientIds = $records->pluck('patient_id')->unique()->values();
        $vascularAccessByPatient = DialysisMonitoring::whereIn('patient_id', $patientIds)
            ->whereIn('id', function ($query) use ($patientIds) {
                $query->selectRaw('MAX(id)')
                    ->from('dialysis_monitoring')
                    ->whereIn('patient_id', $patientIds)
                    ->groupBy('patient_id');
            })
            ->pluck('vascular_access', 'patient_id');

        $counts = ['fistula' => 0, 'catheter' => 0];

        $records->each(function ($record) use ($vascularAccessByPatient, &$counts) {
            $vascularAccess = $vascularAccessByPatient->get($record->patient_id);
            $record->setAttribute('vascular_access', $vascularAccess);

            if (isset($counts[$vascularAccess])) {
                $counts[$vascularAccess]++;
            }
        });

        return $counts;
    }

    private function vascularAccessCountsByDate($records, array $dates): array
    {
        $dayNames = [
            'Monday' => 'Lunes',
            'Tuesday' => 'Martes',
            'Wednesday' => 'Miércoles',
            'Thursday' => 'Jueves',
            'Friday' => 'Viernes',
            'Saturday' => 'Sábado',
        ];
        $counts = [];

        foreach ($dates as $day => $date) {
            $counts[$date] = [
                'label' => $dayNames[$day],
                'fistula' => 0,
                'catheter' => 0,
            ];
        }

        $records->each(function ($record) use (&$counts) {
            $date = $record->date->toDateString();
            $vascularAccess = $record->vascular_access;

            if (isset($counts[$date][$vascularAccess])) {
                $counts[$date][$vascularAccess]++;
            }
        });

        return $counts;
    }

    public function movePatient(Request $request, $id)
    {
        $data = $request->validate([
            'machine_id' => ['required', 'integer', 'exists:machines,id'],
        ]);

        try {
            $result = DB::transaction(function () use ($id, $data) {
                $sourceSnapshot = SchedulePatients::findOrFail($id);
                $sourceMachineId = (int) $sourceSnapshot->machine_id;
                $targetMachineId = (int) $data['machine_id'];

                if ($sourceMachineId === $targetMachineId) {
                    return ['swapped_record_id' => null];
                }

                Machine::whereIn('id', collect([$sourceMachineId, $targetMachineId])->sort()->values())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $source = SchedulePatients::whereKey($id)->lockForUpdate()->firstOrFail();
                if ((int) $source->machine_id !== $sourceMachineId) {
                    throw new ConflictHttpException('El paciente fue movido por otro usuario. Actualice el esquema.');
                }

                $targetRecords = SchedulePatients::where('schedules_id', $source->schedules_id)
                    ->whereDate('date', $source->date)
                    ->where('machine_id', $targetMachineId)
                    ->whereKeyNot($source->id)
                    ->lockForUpdate()
                    ->get();

                if ($targetRecords->count() > 1) {
                    throw new ConflictHttpException('La máquina destino contiene registros duplicados y no puede intercambiarse automáticamente.');
                }

                $target = $targetRecords->first();

                if ($target) {
                    DB::statement(
                        'UPDATE schedules_patient SET machine_id = CASE id WHEN ? THEN ? WHEN ? THEN ? END, updated_at = ? WHERE id IN (?, ?)',
                        [$source->id, $targetMachineId, $target->id, $sourceMachineId, now(), $source->id, $target->id]
                    );
                } else {
                    $source->machine_id = $targetMachineId;
                    $source->save();
                }

                return ['swapped_record_id' => $target?->id];
            });

            return response()->json([
                'message' => $result['swapped_record_id']
                    ? 'Pacientes intercambiados solo para este día.'
                    : 'Paciente cambiado de máquina solo para este día.',
                'swapped_record_id' => $result['swapped_record_id'],
            ]);
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                return response()->json(['message' => 'La máquina fue ocupada por otro usuario.'], 409);
            }

            throw $exception;
        }
    }

    public function makeHabitual(Request $request, $id)
    {
        $result = DB::transaction(function () use ($request, $id) {
            $record = SchedulePatients::whereKey($id)->lockForUpdate()->firstOrFail();
            $weekday = $record->date->isoWeekday();
            $sourceSlot = PatientScheduleSlot::where('patient_id', $record->patient_id)
                ->where('weekday', $weekday)
                ->lockForUpdate()
                ->first();
            $targetSlot = PatientScheduleSlot::where([
                'weekday' => $weekday,
                'schedules_id' => $record->schedules_id,
                'machine_id' => $record->machine_id,
                'active' => true,
            ])->lockForUpdate()->first();

            if ($targetSlot && (int) $targetSlot->patient_id !== (int) $record->patient_id) {
                $otherRecord = SchedulePatients::where('patient_id', $targetSlot->patient_id)
                    ->whereDate('date', $record->date)
                    ->where('schedules_id', $record->schedules_id)
                    ->lockForUpdate()
                    ->first();

                if (! $sourceSlot || ! $otherRecord || (int) $otherRecord->machine_id !== (int) $sourceSlot->machine_id) {
                    throw new ConflictHttpException('Ese lugar habitual pertenece a otro paciente.');
                }

                $sourceSlot->update([
                    'weekday' => 0,
                    'updated_by' => $request->user()->id,
                ]);
                $targetSlot->update([
                    'machine_id' => $otherRecord->machine_id,
                    'updated_by' => $request->user()->id,
                ]);
                $sourceSlot->update([
                    'weekday' => $weekday,
                    'machine_id' => $record->machine_id,
                    'updated_by' => $request->user()->id,
                ]);
                $record->update(['patient_schedule_slot_id' => $sourceSlot->id, 'is_temporary' => false]);
                $otherRecord->update(['patient_schedule_slot_id' => $targetSlot->id, 'is_temporary' => false]);

                return [
                    ['id' => $record->id, 'habitual_machine_id' => (int) $record->machine_id],
                    ['id' => $otherRecord->id, 'habitual_machine_id' => (int) $otherRecord->machine_id],
                ];
            }

            if ($sourceSlot) {
                $sourceSlot->update([
                    'schedules_id' => $record->schedules_id,
                    'machine_id' => $record->machine_id,
                    'active' => true,
                    'updated_by' => $request->user()->id,
                ]);
            } else {
                $sourceSlot = PatientScheduleSlot::create([
                    'patient_id' => $record->patient_id,
                    'weekday' => $weekday,
                    'schedules_id' => $record->schedules_id,
                    'machine_id' => $record->machine_id,
                    'active' => true,
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                ]);
            }

            $record->update([
                'patient_schedule_slot_id' => $sourceSlot->id,
                'is_temporary' => false,
            ]);

            return [['id' => $record->id, 'habitual_machine_id' => (int) $record->machine_id]];
        }, 3);

        return response()->json([
            'message' => 'La ubicación quedó establecida como habitual para este día de la semana.',
            'records' => $result,
        ]);
    }

    public function permanentDestroy(Request $request, $id)
    {
        $schedulePatient = SchedulePatients::findOrFail($id);
        $patientId = $schedulePatient->patient_id;
        $removalFromDate = $schedulePatient->date->copy()
            ->startOfWeek(Carbon::MONDAY)
            ->max(today())
            ->toDateString();

        try {
            DB::transaction(function () use ($patientId, $removalFromDate) {
                PatientScheduleSlot::where('patient_id', $patientId)->update([
                    'active' => false,
                    'updated_by' => auth()->id(),
                ]);
                SchedulePatients::withTrashed()
                    ->where('patient_id', $patientId)
                    ->update(['continue_schedule' => false]);

                $futureRecords = SchedulePatients::where('patient_id', $patientId)
                    ->whereDate('date', '>=', $removalFromDate)
                    ->lockForUpdate()
                    ->get();

                foreach ($futureRecords as $record) {
                    $this->cancelScheduleRecord($record, false);
                }
            });
        } catch (ConflictHttpException $exception) {
            return $this->scheduleCancellationConflictResponse($request, $exception->getMessage());
        }

        $message = 'Paciente dado de baja definitivamente del horario.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'patient_id' => $patientId,
            ]);
        }

        return back()->with('success', $message);
    }

    public function destroy(Request $request, $id)
    {
        $schedulePatient = SchedulePatients::findOrFail($id);

        try {
            DB::transaction(function () use ($schedulePatient) {
                $this->cancelScheduleRecord($schedulePatient, true);
            });
        } catch (ConflictHttpException $exception) {
            return $this->scheduleCancellationConflictResponse($request, $exception->getMessage());
        }

        $message = 'Ausencia registrada correctamente. El paciente continuará la siguiente semana.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'record_id' => (int) $schedulePatient->id,
            ]);
        }

        return back()->with('success', $message);
    }

    private function cancelScheduleRecord(SchedulePatients $schedulePatient, bool $continueSchedule): void
    {
        $date = $schedulePatient->date->toDateString();
        $patientId = $schedulePatient->patient_id;

        $activePatient = ActivePatient::where('patient_id', $patientId)
            ->whereDate('date', $date)
            ->lockForUpdate()
            ->first();

        if ($activePatient && NursePatient::where('active_patient_id', $activePatient->id)->exists()) {
            throw new ConflictHttpException(
                'No se puede eliminar del calendario porque el paciente ya fue asignado a enfermería o atendido.'
            );
        }

        $activePatient?->delete();

        $schedulePatient->continue_schedule = $continueSchedule;
        $schedulePatient->save();
        $schedulePatient->delete();

        $this->restoreCancelledSupplies($patientId, $date);
    }

    private function scheduleCancellationConflictResponse(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 409);
        }

        return back()->with('error', $message);
    }

    private function restoreCancelledSupplies(int $patientId, string $date): void
    {
        $order = SupplyOrder::where('period_start', '<=', $date)
            ->where('period_end', '>=', $date)
            ->latest('generated_at')
            ->first();

        if (! $order) {
            return;
        }

        $vascularAccess = DialysisMonitoring::where('patient_id', $patientId)
            ->where('history', 1)
            ->latest('id')
            ->value('vascular_access');

        $typeDialyzer = DialysisPrescription::where('patient_id', $patientId)
            ->where('history', 1)
            ->latest('id')
            ->value('type_dialyzer');

        $isElisio = in_array($typeDialyzer, ['F6ELISIO21H', 'F6ELISIO19H']);

        Supply::all()->each(function ($supply) use ($vascularAccess, $isElisio, $order) {
            $applies = false;

            if ($supply->type === 'filter') {
                $applies = $isElisio;
            } else {
                $applies = match ($supply->for_vascular_access) {
                    'fistula' => $vascularAccess === 'fistula',
                    'catheter' => $vascularAccess === 'catheter',
                    'both' => in_array($vascularAccess, ['fistula', 'catheter']),
                    default => false,
                };
            }

            if ($applies) {
                $origin = 'Cancelación posterior a requisición #'.$order->id;
                $currentOrigin = trim((string) $supply->reserve_origin);

                if ($currentOrigin === '') {
                    $currentOrigin = $origin;
                } elseif (! str_contains($currentOrigin, $origin)) {
                    $currentOrigin .= '; '.$origin;
                }

                $supply->update([
                    'existencias' => (float) $supply->existencias
                        + max(0.01, (float) $supply->units_per_patient),
                    'reserve_origin' => $currentOrigin,
                ]);
            }
        });
    }

    public function undoCloneWeek($batchId)
    {
        $batch = ScheduleCloneBatch::findOrFail($batchId);

        if ($batch->status !== 'active') {
            return back()->with('error', 'Esta clonación ya fue deshecha.');
        }

        $blockReason = DB::transaction(function () use ($batchId) {
            $batch = ScheduleCloneBatch::whereKey($batchId)->lockForUpdate()->firstOrFail();

            if ($batch->status !== 'active') {
                return 'Esta clonación ya fue deshecha.';
            }

            [$targetStart, $targetEnd] = $this->cloneTargetBounds($batch);

            Machine::orderBy('id')->lockForUpdate()->get();
            SchedulePatients::withTrashed()
                ->whereBetween('date', [$targetStart, $targetEnd])
                ->lockForUpdate()
                ->get();
            SupplyOrder::where('period_start', '<=', $targetEnd->toDateString())
                ->where('period_end', '>=', $targetStart->toDateString())
                ->lockForUpdate()
                ->get();

            $reason = $this->cloneUndoBlockReason($batch);
            if ($reason) {
                return $reason;
            }

            $records = SchedulePatients::where('clone_batch_id', $batch->id)
                ->lockForUpdate()
                ->get();

            foreach ($records as $record) {
                ActivePatient::where('patient_id', $record->patient_id)
                    ->whereDate('date', $record->date)
                    ->delete();

                $record->forceDelete();
            }

            $batch->update([
                'status' => 'undone',
                'undone_by' => auth()->id(),
                'undone_at' => now(),
            ]);

            return null;
        });

        if ($blockReason) {
            return back()->with('error', $blockReason);
        }

        return back()->with('success', 'Clonación deshecha correctamente.');
    }

    private function cloneUndoState(ScheduleCloneBatch $batch): array
    {
        $reason = $this->cloneUndoBlockReason($batch);

        return [
            'can_undo' => $reason === null,
            'reason' => $reason,
        ];
    }

    private function cloneUndoBlockReason(ScheduleCloneBatch $batch): ?string
    {
        if ($batch->status !== 'active') {
            return 'Esta clonación ya fue deshecha.';
        }

        if (! $batch->snapshot_hash
            || ! hash_equals($batch->snapshot_hash, $this->cloneWeekSnapshotHash($batch))) {
            return 'No se puede deshacer porque la semana clonada ya tiene cambios.';
        }

        $records = SchedulePatients::where('clone_batch_id', $batch->id)->get();
        if ($records->count() !== (int) $batch->records_count) {
            return 'No se puede deshacer porque la semana clonada ya tiene cambios.';
        }

        [$targetStart, $targetEnd] = $this->cloneTargetBounds($batch);
        $activePatients = ActivePatient::whereIn('patient_id', $records->pluck('patient_id'))
            ->whereBetween('date', [$targetStart->toDateString(), $targetEnd->toDateString()])
            ->get();

        $activeByPatientAndDate = $activePatients->keyBy(function ($activePatient) {
            return $activePatient->patient_id.'|'.Carbon::parse($activePatient->date)->toDateString();
        });

        $batchActiveIds = [];
        foreach ($records as $record) {
            $key = $record->patient_id.'|'.$record->date->toDateString();
            $activePatient = $activeByPatientAndDate->get($key);

            if (! $activePatient || ! $activePatient->active) {
                return 'No se puede deshacer porque un paciente ya inició el flujo de atención.';
            }

            $batchActiveIds[] = $activePatient->id;
        }

        if (NursePatient::whereIn('active_patient_id', $batchActiveIds)->exists()) {
            return 'No se puede deshacer porque un paciente ya fue asignado o inició tratamiento.';
        }

        if (SupplyOrder::where('period_start', '<=', $targetEnd->toDateString())
            ->where('period_end', '>=', $targetStart->toDateString())
            ->exists()) {
            return 'No se puede deshacer porque ya existe un pedido de insumos para esa semana.';
        }

        return null;
    }

    private function cloneWeekSnapshotHash(ScheduleCloneBatch $batch): string
    {
        [$targetStart, $targetEnd] = $this->cloneTargetBounds($batch);

        $state = SchedulePatients::withTrashed()
            ->whereBetween('date', [$targetStart, $targetEnd])
            ->orderBy('id')
            ->get([
                'id',
                'patient_id',
                'schedules_id',
                'date',
                'machine_id',
                'deleted_at',
                'continue_schedule',
                'clone_batch_id',
                'patient_schedule_slot_id',
                'is_temporary',
                'attendance_mode',
                'dialyzer_use',
            ])
            ->map(function ($record) {
                return [
                    'id' => (int) $record->id,
                    'patient_id' => (int) $record->patient_id,
                    'schedules_id' => (int) $record->schedules_id,
                    'date' => $record->date->toDateString(),
                    'machine_id' => (string) $record->machine_id,
                    'deleted_at' => $record->deleted_at?->format('Y-m-d H:i:s'),
                    'continue_schedule' => (bool) $record->continue_schedule,
                    'clone_batch_id' => $record->clone_batch_id ? (int) $record->clone_batch_id : null,
                    'patient_schedule_slot_id' => $record->patient_schedule_slot_id ? (int) $record->patient_schedule_slot_id : null,
                    'is_temporary' => (bool) $record->is_temporary,
                ] + array_filter($record->only(['attendance_mode', 'dialyzer_use']), fn ($value) => $value !== null);
            })
            ->values()
            ->all();

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function cloneTargetBounds(ScheduleCloneBatch $batch): array
    {
        $start = Carbon::now()
            ->setISODate($batch->target_year, $batch->target_week)
            ->startOfWeek();

        return [$start, $start->copy()->endOfWeek()];
    }

    public function cloneWeek(Request $request)
    {
        $week = (int) $request->week;
        $year = (int) $request->year;

        $startWeek = Carbon::now()->setISODate($year, $week)->startOfWeek();
        $endWeek = Carbon::now()->setISODate($year, $week)->endOfWeek();
        $nextWeekStart = $startWeek->copy()->addWeek();
        $nextWeekEnd = $endWeek->copy()->addWeek();

        try {
            $cloned = DB::transaction(function () use ($year, $week, $startWeek, $endWeek, $nextWeekStart, $nextWeekEnd) {
                $alreadyCloned = SchedulePatients::whereBetween('date', [$nextWeekStart, $nextWeekEnd])
                    ->where('schedules_id', '!=', 5)
                    ->exists();

                $activeBatch = ScheduleCloneBatch::where('source_year', $year)
                    ->where('source_week', $week)
                    ->where('status', 'active')
                    ->exists();

                if ($alreadyCloned || $activeBatch) {
                    return false;
                }

                $batch = ScheduleCloneBatch::create([
                    'source_year' => $year,
                    'source_week' => $week,
                    'target_year' => (int) $nextWeekStart->isoWeekYear,
                    'target_week' => (int) $nextWeekStart->isoWeek,
                    'status' => 'active',
                    'cloned_by' => auth()->id(),
                ]);

                $habitualSlots = PatientScheduleSlot::where('active', true)->orderBy('weekday')->orderBy('machine_id')->get();
                $records = $habitualSlots->isNotEmpty()
                    ? $habitualSlots
                    : SchedulePatients::withTrashed()
                        ->whereBetween('date', [$startWeek, $endWeek])
                        ->where('schedules_id', '!=', 5)
                        ->where('continue_schedule', true)
                        ->orderBy('id')
                        ->get()
                        ->groupBy(function ($record) {
                            return Carbon::parse($record->date)->toDateString()
                                .'|'.$record->schedules_id
                                .'|'.$record->machine_id;
                        })
                        ->map(function ($slotRecords) {
                            return $slotRecords->first(function ($record) {
                                return $record->trashed();
                            }) ?? $slotRecords->first();
                        })
                        ->values();

                $createdCount = 0;

                foreach ($records as $record) {
                    $fromHabitualSchedule = $record instanceof PatientScheduleSlot;
                    $newDate = $fromHabitualSchedule
                        ? $nextWeekStart->copy()->addDays($record->weekday - 1)
                        : Carbon::parse($record->date)->addWeek();

                    $occupiedSlot = SchedulePatients::whereDate('date', $newDate)
                        ->where('schedules_id', $record->schedules_id)
                        ->where('machine_id', $record->machine_id)
                        ->exists();

                    if ($occupiedSlot) {
                        continue;
                    }

                    $clonedRecord = SchedulePatients::firstOrCreate([
                        'patient_id' => $record->patient_id,
                        'date' => $newDate,
                    ], [
                        'schedules_id' => $record->schedules_id,
                        'machine_id' => $record->machine_id,
                        'continue_schedule' => true,
                        'clone_batch_id' => $batch->id,
                        'patient_schedule_slot_id' => $fromHabitualSchedule ? $record->id : null,
                        'is_temporary' => false,
                        'attendance_mode' => $record->attendance_mode,
                        'dialyzer_use' => $record->dialyzer_use,
                    ]);

                    if ($clonedRecord->wasRecentlyCreated) {
                        $createdCount++;
                    }

                    ActivePatient::firstOrCreate([
                        'patient_id' => $record->patient_id,
                        'date' => $newDate,
                    ], [
                        'active' => 1,
                    ]);
                }

                $batch->update([
                    'records_count' => $createdCount,
                    'snapshot_hash' => $this->cloneWeekSnapshotHash($batch),
                ]);

                return true;
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                return back()->with('error', 'Esta semana ya fue clonada');
            }

            throw $exception;
        }

        if (! $cloned) {
            return back()->with('error', 'Esta semana ya fue clonada');
        }

        return back()->with('success', 'Semana clonada correctamente');
    }
}
