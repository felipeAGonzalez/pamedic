<?php

namespace Tests\Feature;

use App\Models\ActivePatient;
use App\Models\DialysisMonitoring;
use App\Models\DialysisPrescription;
use App\Models\Machine;
use App\Models\Patient;
use App\Models\PatientScheduleSlot;
use App\Models\Schedule;
use App\Models\ScheduleCloneBatch;
use App\Models\SchedulePatients;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ScheduleInteractiveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
        Carbon::setTestNow('2026-08-20 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_patient_search_requires_two_characters_and_finds_name_or_expedient(): void
    {
        $user = $this->user('QUALITY');
        $this->patient('EXP-100', 'MARIA');

        $this->actingAs($user)
            ->getJson(route('schedule.patientSearch', ['search' => 'M']))
            ->assertUnprocessable();

        $this->actingAs($user)
            ->getJson(route('schedule.patientSearch', ['search' => 'MA']))
            ->assertOk()
            ->assertJsonPath('patients.0.expedient_number', 'EXP-100');

        $this->actingAs($user)
            ->getJson(route('schedule.patientSearch', ['search' => '100']))
            ->assertOk()
            ->assertJsonPath('patients.0.name', 'MARIA');
    }

    public function test_assignment_opens_fifteen_minutes_before_the_shift(): void
    {
        Carbon::setTestNow('2026-08-20 09:44:59');
        $patient = $this->patient();
        $schedule = Schedule::create(['schedule' => '10:00:00', 'schedule_type' => 'morning']);
        $this->scheduled($patient, $schedule, $this->machine('1'), '2026-08-20');
        $active = ActivePatient::where('patient_id', $patient->id)->firstOrFail();
        $url = route('attendance.asigne', $patient->id);
        $data = ['active_patient_id' => $active->id];

        $this->actingAs($this->user('NURSE'))->postJson($url, $data)
            ->assertConflict()
            ->assertJsonPath('message', 'Podrá iniciar este tratamiento a partir de las 09:45.');
        $this->assertDatabaseCount('nurse_patient', 0);
        $this->assertDatabaseHas('active_patient', ['id' => $active->id, 'active' => 1]);

        Carbon::setTestNow('2026-08-20 09:45:00');
        $this->postJson($url, $data)->assertCreated();
    }

    public function test_authorized_user_can_assign_patient_to_empty_cell(): void
    {
        $user = $this->user('QUALITY');
        $patient = $this->patient();
        $schedule = $this->schedule();
        $machine = $this->machine('1');
        DialysisMonitoring::create([
            'patient_id' => $patient->id,
            'vascular_access' => 'fistula',
            'history' => 1,
        ]);

        $response = $this->actingAs($user)->postJson(route('schedule.assign'), [
            'patient_id' => $patient->id,
            'schedules_id' => $schedule->id,
            'date' => '2026-08-20',
            'machine_id' => $machine->id,
            'attendance_mode' => 'private',
            'dialyzer_use' => 'disposable',
        ]);

        $response->assertCreated()
            ->assertJsonPath('message', 'Paciente agregado al horario correctamente.')
            ->assertJsonPath('vascular_access', 'fistula')
            ->assertJsonStructure(['html']);
        $this->assertStringContainsString('(F)', $response->json('html'));

        $created = SchedulePatients::where('patient_id', $patient->id)
            ->where('schedules_id', $schedule->id)
            ->whereDate('date', '2026-08-20')
            ->where('machine_id', $machine->id)
            ->where('continue_schedule', true)
            ->first();

        $this->assertNotNull($created);
        $this->assertSame('private', $created->attendance_mode);
        $this->assertSame('disposable', $created->dialyzer_use);
        $this->assertDatabaseHas('active_patient', [
            'patient_id' => $patient->id,
            'date' => '2026-08-20',
            'active' => 1,
        ]);
    }

    public function test_weekly_schedule_shows_vascular_marks_and_session_counts(): void
    {
        $user = $this->user('QUALITY');
        $schedule = $this->schedule();
        $machine = $this->machine('1');
        $fistulaPatient = $this->patient('EXP-F', 'FISTULA');
        $catheterPatient = $this->patient('EXP-C', 'CATETER');

        DialysisMonitoring::create([
            'patient_id' => $fistulaPatient->id,
            'vascular_access' => 'catheter',
            'history' => 1,
        ]);
        DialysisMonitoring::create([
            'patient_id' => $fistulaPatient->id,
            'vascular_access' => 'fistula',
            'history' => 1,
        ]);
        DialysisMonitoring::create([
            'patient_id' => $catheterPatient->id,
            'vascular_access' => 'catheter',
            'history' => 1,
        ]);

        $this->scheduled($fistulaPatient, $schedule, $machine, '2026-08-17');
        $this->scheduled($catheterPatient, $schedule, $machine, '2026-08-18');
        $this->scheduled($fistulaPatient, $schedule, $machine, '2026-08-19');

        $this->actingAs($user)
            ->get(route('schedule.index', [2026, 34]))
            ->assertOk()
            ->assertSee('FISTULA PRUEBA QA')
            ->assertSee('CATETER PRUEBA QA')
            ->assertSee('(F)')
            ->assertSee('(C)')
            ->assertSee('data-vascular-count="fistula">2</span>', false)
            ->assertSee('data-vascular-count="catheter">1</span>', false)
            ->assertSee('Accesos vasculares por día')
            ->assertSee('"2026-08-17":{"label":"Lunes","fistula":1,"catheter":0}', false)
            ->assertSee('"2026-08-18":{"label":"Martes","fistula":0,"catheter":1}', false)
            ->assertSee('"2026-08-19":{"label":"Mi\u00e9rcoles","fistula":1,"catheter":0}', false);

        $pdfResponse = $this->actingAs($user)->get(route('schedule.pdf', [2026, 34]));
        $pdfResponse->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdfResponse->getContent());
    }

    public function test_occupied_cell_and_duplicate_patient_are_rejected(): void
    {
        $user = $this->user('QUALITY');
        $schedule = $this->schedule();
        $machineOne = $this->machine('1');
        $machineTwo = $this->machine('2');
        $first = $this->patient('EXP-001');
        $second = $this->patient('EXP-002');
        $this->scheduled($first, $schedule, $machineOne, '2026-08-20');

        $this->actingAs($user)->postJson(route('schedule.assign'), [
            'patient_id' => $second->id,
            'schedules_id' => $schedule->id,
            'date' => '2026-08-20',
            'machine_id' => $machineOne->id,
        ])->assertConflict();

        $this->actingAs($user)->postJson(route('schedule.assign'), [
            'patient_id' => $first->id,
            'schedules_id' => $schedule->id,
            'date' => '2026-08-20',
            'machine_id' => $machineTwo->id,
        ])->assertConflict();

        $this->assertSame(1, SchedulePatients::count());
    }

    public function test_drag_endpoint_swaps_two_occupied_machines_atomically(): void
    {
        $user = $this->user('QUALITY');
        $schedule = $this->schedule();
        $machineOne = $this->machine('1');
        $machineTwo = $this->machine('2');
        $first = $this->scheduled($this->patient('EXP-001'), $schedule, $machineOne, '2026-08-20');
        $second = $this->scheduled($this->patient('EXP-002'), $schedule, $machineTwo, '2026-08-20');

        $this->actingAs($user)
            ->patchJson(route('schedule.move', $first->id), ['machine_id' => $machineTwo->id])
            ->assertOk()
            ->assertJsonPath('swapped_record_id', $second->id);

        $this->assertSame((string) $machineTwo->id, $first->fresh()->machine_id);
        $this->assertSame((string) $machineOne->id, $second->fresh()->machine_id);
    }

    public function test_daily_absence_keeps_supply_calculation_and_is_cloned_next_week(): void
    {
        $user = $this->user('QUALITY');
        $schedule = $this->schedule();
        $machine = $this->machine('1');
        $patient = $this->patient();
        $record = $this->scheduled($patient, $schedule, $machine, '2026-08-17');

        DB::table('supply_orders')->insert([
            'period_start' => '2026-08-17',
            'period_end' => '2026-08-17',
            'generated_at' => now()->toDateTimeString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DialysisMonitoring::create([
            'patient_id' => $patient->id,
            'vascular_access' => 'fistula',
            'history' => 1,
        ]);
        DialysisPrescription::create([
            'patient_id' => $patient->id,
            'type_dialyzer' => 'F6ELISIO21H',
            'history' => 1,
        ]);
        $filter = Supply::create([
            'material' => 'Filtro',
            'type' => 'filter',
            'for_vascular_access' => 'no_apply',
            'units_per_patient' => 2.5,
            'existencias' => 0,
        ]);
        $fistulaSupply = Supply::create([
            'material' => 'Fístula',
            'type' => 'supply',
            'for_vascular_access' => 'fistula',
            'units_per_patient' => 1.5,
            'existencias' => 0,
        ]);

        $this->actingAs($user)
            ->deleteJson(route('schedule.destroy', $record->id))
            ->assertOk()
            ->assertJsonPath('record_id', $record->id)
            ->assertJsonPath('message', 'Ausencia registrada correctamente. El paciente continuará la siguiente semana.');

        $trashed = SchedulePatients::withTrashed()->findOrFail($record->id);
        $this->assertNotNull($trashed->deleted_at);
        $this->assertTrue($trashed->continue_schedule);
        $this->assertDatabaseMissing('active_patient', [
            'patient_id' => $patient->id,
            'date' => '2026-08-17',
        ]);
        $this->assertSame(2.5, $filter->fresh()->existencias);
        $this->assertSame(1.5, $fistulaSupply->fresh()->existencias);
        $this->assertStringContainsString('Cancelación posterior a requisición #', $filter->fresh()->reserve_origin);
        $this->assertStringContainsString('Cancelación posterior a requisición #', $fistulaSupply->fresh()->reserve_origin);

        $this->actingAs($user)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ])->assertRedirect();

        $cloned = SchedulePatients::where('patient_id', $patient->id)
            ->whereDate('date', '2026-08-24')
            ->where('continue_schedule', true)
            ->first();

        $this->assertNotNull($cloned);
        $batch = ScheduleCloneBatch::where('source_year', 2026)
            ->where('source_week', 34)
            ->where('status', 'active')
            ->firstOrFail();
        $this->assertSame($batch->id, $cloned->clone_batch_id);
        $clonedCount = SchedulePatients::whereBetween('date', ['2026-08-24', '2026-08-30'])->count();

        $this->actingAs($user)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ])->assertRedirect()
            ->assertSessionHas('error', 'Esta semana ya fue clonada');

        $this->assertSame($clonedCount, SchedulePatients::whereBetween('date', ['2026-08-24', '2026-08-30'])->count());
    }

    public function test_attended_patient_cannot_be_removed_from_calendar(): void
    {
        $user = $this->user('QUALITY');
        $patient = $this->patient();
        $record = $this->scheduled($patient, $this->schedule(), $this->machine('1'), '2026-08-20');
        $activePatient = ActivePatient::where('patient_id', $patient->id)
            ->whereDate('date', '2026-08-20')
            ->firstOrFail();

        DB::table('nurse_patient')->insert([
            'active_patient_id' => $activePatient->id,
            'date' => '2026-08-20',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->deleteJson(route('schedule.destroy', $record->id))
            ->assertConflict()
            ->assertJsonPath(
                'message',
                'No se puede eliminar del calendario porque el paciente ya fue asignado a enfermería o atendido.'
            );

        $this->assertNotNull($record->fresh());
        $this->assertNotNull($activePatient->fresh());
    }

    public function test_clone_keeps_absent_original_patient_instead_of_temporary_replacement(): void
    {
        $user = $this->user('QUALITY');
        $schedule = $this->schedule();
        $machine = $this->machine('1');
        $original = $this->patient('EXP-ORIGINAL');
        $replacement = $this->patient('EXP-REPLACEMENT');

        $originalRecord = $this->scheduled($original, $schedule, $machine, '2026-08-17');
        $originalRecord->delete();
        $this->scheduled($replacement, $schedule, $machine, '2026-08-17');

        $this->actingAs($user)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ])->assertRedirect()
            ->assertSessionHas('success', 'Semana clonada correctamente');

        $this->assertTrue(SchedulePatients::where('patient_id', $original->id)
            ->where('schedules_id', $schedule->id)
            ->whereDate('date', '2026-08-24')
            ->where('machine_id', $machine->id)
            ->exists());
        $this->assertFalse(SchedulePatients::where('patient_id', $replacement->id)
            ->whereDate('date', '2026-08-24')
            ->exists());
        $this->assertSame(1, SchedulePatients::whereDate('date', '2026-08-24')->count());
    }

    public function test_untouched_cloned_week_can_be_undone_without_counting_as_cancellation(): void
    {
        $user = $this->user('QUALITY');
        $patient = $this->patient();
        $this->scheduled($patient, $this->schedule(), $this->machine('1'), '2026-08-17');

        $this->actingAs($user)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ])->assertSessionHas('success', 'Semana clonada correctamente');

        $batch = ScheduleCloneBatch::where('status', 'active')->firstOrFail();

        $this->actingAs($user)
            ->delete(route('schedule.undoCloneWeek', $batch->id))
            ->assertRedirect()
            ->assertSessionHas('success', 'Clonación deshecha correctamente.');

        $this->assertSame('undone', $batch->fresh()->status);
        $this->assertNotNull($batch->fresh()->undone_at);
        $this->assertSame($user->id, $batch->fresh()->undone_by);
        $this->assertSame(0, SchedulePatients::withTrashed()->where('clone_batch_id', $batch->id)->count());
        $this->assertDatabaseMissing('active_patient', [
            'patient_id' => $patient->id,
            'date' => '2026-08-24',
        ]);
        $this->assertTrue(SchedulePatients::where('patient_id', $patient->id)
            ->whereDate('date', '2026-08-17')
            ->exists());
    }

    public function test_cloned_week_cannot_be_undone_after_a_schedule_change(): void
    {
        $user = $this->user('QUALITY');
        $patient = $this->patient();
        $this->scheduled($patient, $this->schedule(), $this->machine('1'), '2026-08-17');

        $this->actingAs($user)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ]);

        $batch = ScheduleCloneBatch::where('status', 'active')->firstOrFail();
        SchedulePatients::where('clone_batch_id', $batch->id)->firstOrFail()->update([
            'machine_id' => $this->machine('2')->id,
        ]);

        $this->actingAs($user)
            ->delete(route('schedule.undoCloneWeek', $batch->id))
            ->assertSessionHas('error', 'No se puede deshacer porque la semana clonada ya tiene cambios.');

        $this->assertSame('active', $batch->fresh()->status);
        $this->assertSame(1, SchedulePatients::where('clone_batch_id', $batch->id)->count());
    }

    public function test_cloned_week_cannot_be_undone_when_it_has_a_supply_order(): void
    {
        $user = $this->user('QUALITY');
        $patient = $this->patient();
        $this->scheduled($patient, $this->schedule(), $this->machine('1'), '2026-08-17');

        $this->actingAs($user)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ]);

        $batch = ScheduleCloneBatch::where('status', 'active')->firstOrFail();
        DB::table('supply_orders')->insert([
            'period_start' => '2026-08-24',
            'period_end' => '2026-08-30',
            'generated_at' => now()->toDateTimeString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->delete(route('schedule.undoCloneWeek', $batch->id))
            ->assertSessionHas('error', 'No se puede deshacer porque ya existe un pedido de insumos para esa semana.');

        $this->assertSame('active', $batch->fresh()->status);
        $this->assertSame(1, SchedulePatients::where('clone_batch_id', $batch->id)->count());
    }

    public function test_habitual_schedule_restores_daily_machine_after_move_and_cancellation(): void
    {
        $receptionist = $this->user('RECEPCIONIST');
        $schedule = $this->schedule();
        $machineOne = $this->machine('1');
        $machineTwo = $this->machine('2');
        $patient = $this->patient('EXP-HAB');
        $monday = $this->scheduled($patient, $schedule, $machineOne, '2026-08-17');
        $wednesday = $this->scheduled($patient, $schedule, $machineOne, '2026-08-19');

        $this->actingAs($receptionist)
            ->post(route('schedule.sealHabitual', [2026, 34]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Horario habitual establecido con 2 lugares.');

        $this->assertDatabaseCount('patient_schedule_slots', 2);

        $this->actingAs($receptionist)
            ->patchJson(route('schedule.move', $wednesday->id), ['machine_id' => $machineTwo->id])
            ->assertOk()
            ->assertJsonPath('message', 'Paciente cambiado de máquina solo para este día.');

        $this->actingAs($receptionist)
            ->deleteJson(route('schedule.destroy', $monday->id))
            ->assertOk();

        $this->actingAs($receptionist)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ])->assertRedirect()->assertSessionHas('success');

        foreach (['2026-08-24', '2026-08-26'] as $date) {
            $this->assertTrue(SchedulePatients::where('patient_id', $patient->id)
                ->whereDate('date', $date)
                ->where('machine_id', $machineOne->id)
                ->where('is_temporary', false)
                ->exists());
        }
    }

    public function test_receptionist_can_make_a_machine_swap_habitual(): void
    {
        $receptionist = $this->user('RECEPCIONIST');
        $schedule = $this->schedule();
        $machineOne = $this->machine('1');
        $machineTwo = $this->machine('2');
        $firstPatient = $this->patient('EXP-SWAP-1');
        $secondPatient = $this->patient('EXP-SWAP-2');
        $first = $this->scheduled($firstPatient, $schedule, $machineOne, '2026-08-17');
        $this->scheduled($secondPatient, $schedule, $machineTwo, '2026-08-17');

        $this->actingAs($receptionist)->post(route('schedule.sealHabitual', [2026, 34]));
        $this->actingAs($receptionist)
            ->patchJson(route('schedule.move', $first->id), ['machine_id' => $machineTwo->id])
            ->assertOk();
        $this->actingAs($receptionist)
            ->patchJson(route('schedule.makeHabitual', $first->id))
            ->assertOk()
            ->assertJsonCount(2, 'records');

        $this->actingAs($receptionist)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ])->assertSessionHas('success');

        $this->assertTrue(SchedulePatients::where('patient_id', $firstPatient->id)
            ->whereDate('date', '2026-08-24')
            ->where('machine_id', $machineTwo->id)
            ->exists());
        $this->assertTrue(SchedulePatients::where('patient_id', $secondPatient->id)
            ->whereDate('date', '2026-08-24')
            ->where('machine_id', $machineOne->id)
            ->exists());
    }

    public function test_only_receptionist_or_root_can_seal_the_habitual_schedule(): void
    {
        $this->actingAs($this->user('QUALITY'))
            ->post(route('schedule.sealHabitual', [2026, 34]))
            ->assertForbidden();

        $this->actingAs($this->user('ROOT'))
            ->post(route('schedule.sealHabitual', [2026, 34]))
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_sealing_prefers_the_active_position_when_the_same_patient_was_moved(): void
    {
        $receptionist = $this->user('RECEPCIONIST');
        $patient = $this->patient('EXP-MOVED');
        $originalSchedule = $this->schedule();
        $newSchedule = Schedule::create(['schedule' => '10:00:00', 'schedule_type' => 'morning']);
        $machine = $this->machine('13');
        $original = $this->scheduled($patient, $originalSchedule, $machine, '2026-08-19');
        $original->delete();
        $current = $this->scheduled($patient, $newSchedule, $machine, '2026-08-19');

        $this->actingAs($receptionist)
            ->post(route('schedule.sealHabitual', [2026, 34]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $slot = PatientScheduleSlot::where('patient_id', $patient->id)->firstOrFail();
        $this->assertSame((string) $newSchedule->id, (string) $slot->schedules_id);
        $this->assertSame((string) $machine->id, (string) $slot->machine_id);
        $this->assertTrue((bool) $original->fresh()->is_temporary);
        $this->assertSame($slot->id, $current->fresh()->patient_schedule_slot_id);
    }

    public function test_receptionist_can_edit_appointment_preferences_and_keep_habitual_defaults(): void
    {
        $patient = $this->patient();
        $record = $this->scheduled($patient, $this->schedule(), $this->machine('1'), '2026-08-17');
        $url = route('schedule.updateAppointmentPreferences', $record->id);
        $habitual = ['attendance_mode' => 'insured', 'dialyzer_use' => 'reusable'];
        $exception = ['attendance_mode' => 'private', 'dialyzer_use' => 'disposable'];

        $this->actingAs($this->user('NURSE'))->patchJson($url, $habitual)->assertForbidden();
        $this->actingAs($this->user('RECEPCIONIST'))
            ->post(route('schedule.sealHabitual', [2026, 34]))->assertSessionHas('success');
        $this->patchJson($url, $habitual + ['save_as_habitual' => true])->assertOk()
            ->assertJsonPath('message', 'Preferencias guardadas en esta cita y en el horario habitual.');
        $response = $this->patchJson($url, $exception)->assertOk()
            ->assertJsonPath('message', 'Preferencias de la cita guardadas correctamente.');
        $this->assertStringContainsString('data-record-id="'.$record->id.'"', $response->json('html'));
        $this->assertStringContainsString('background-color: #FFC000;', $response->json('html'));
        $this->assertStringContainsString('schedule-habitual-badge "', $response->json('html'));
        $this->assertStringContainsString('Lugar habitual: Con derechohabiencia · Reutilizable', $response->json('html'));

        $this->assertDatabaseHas('schedules_patient', ['id' => $record->id] + $exception);
        $this->assertDatabaseHas('patient_schedule_slots', ['patient_id' => $patient->id] + $habitual);

        $this->post(route('schedule.cloneWeek'), ['year' => 2026, 'week' => 34])
            ->assertSessionHas('success');
        $cloned = SchedulePatients::where('patient_id', $patient->id)->whereDate('date', '2026-08-24')->firstOrFail();
        $this->assertSame($habitual, $cloned->only(array_keys($habitual)));
    }

    public function test_temporary_patient_is_not_carried_to_next_week(): void
    {
        $receptionist = $this->user('RECEPCIONIST');
        $schedule = $this->schedule();
        $machineOne = $this->machine('1');
        $machineTwo = $this->machine('2');
        $habitualPatient = $this->patient('EXP-HAB');
        $temporaryPatient = $this->patient('EXP-TEMP');
        $this->scheduled($habitualPatient, $schedule, $machineOne, '2026-08-17');

        $this->actingAs($receptionist)->post(route('schedule.sealHabitual', [2026, 34]));
        $this->actingAs($receptionist)->postJson(route('schedule.assign'), [
            'patient_id' => $temporaryPatient->id,
            'schedules_id' => $schedule->id,
            'date' => '2026-08-18',
            'machine_id' => $machineTwo->id,
            'assignment_type' => 'temporary',
        ])->assertCreated()->assertJsonPath('is_temporary', true);

        $this->actingAs($receptionist)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ])->assertSessionHas('success');

        $this->assertTrue(SchedulePatients::where('patient_id', $habitualPatient->id)
            ->whereDate('date', '2026-08-24')
            ->exists());
        $this->assertFalse(SchedulePatients::where('patient_id', $temporaryPatient->id)
            ->whereDate('date', '2026-08-25')
            ->exists());
    }

    public function test_readding_a_removed_patient_reactivates_their_habitual_day(): void
    {
        $receptionist = $this->user('RECEPCIONIST');
        $schedule = $this->schedule();
        $machineOne = $this->machine('1');
        $machineTwo = $this->machine('2');
        $patient = $this->patient('EXP-RETURN');
        $record = $this->scheduled($patient, $schedule, $machineOne, '2026-08-17');

        $this->actingAs($receptionist)->post(route('schedule.sealHabitual', [2026, 34]));
        $slot = PatientScheduleSlot::firstOrFail();

        $this->actingAs($receptionist)
            ->deleteJson(route('schedule.permanentDestroy', $record->id))
            ->assertOk();
        $this->assertFalse($slot->fresh()->active);

        $this->actingAs($receptionist)->postJson(route('schedule.assign'), [
            'patient_id' => $patient->id,
            'schedules_id' => $schedule->id,
            'date' => '2026-08-24',
            'machine_id' => $machineTwo->id,
            'assignment_type' => 'habitual',
        ])->assertCreated();

        $this->assertDatabaseCount('patient_schedule_slots', 1);
        $this->assertTrue($slot->fresh()->active);
        $this->assertSame((string) $machineTwo->id, (string) $slot->fresh()->machine_id);
    }

    public function test_permanent_removal_cancels_every_current_and_future_date_but_preserves_history(): void
    {
        $user = $this->user('QUALITY');
        $schedule = $this->schedule();
        $machine = $this->machine('1');
        $patient = $this->patient();
        $past = $this->scheduled($patient, $schedule, $machine, '2026-08-19');
        $today = $this->scheduled($patient, $schedule, $machine, '2026-08-20');
        $future = $this->scheduled($patient, $schedule, $machine, '2026-08-21');

        $this->actingAs($user)
            ->deleteJson(route('schedule.permanentDestroy', $today->id))
            ->assertOk()
            ->assertJsonPath('patient_id', $patient->id)
            ->assertJsonPath('message', 'Paciente dado de baja definitivamente del horario.');

        $this->assertNull($past->fresh()->deleted_at);
        $this->assertFalse($past->fresh()->continue_schedule);

        foreach ([$today, $future] as $record) {
            $record = SchedulePatients::withTrashed()->findOrFail($record->id);
            $this->assertNotNull($record->deleted_at);
            $this->assertFalse($record->continue_schedule);
        }

        $this->assertDatabaseHas('active_patient', [
            'patient_id' => $patient->id,
            'date' => '2026-08-19',
        ]);
        $this->assertDatabaseMissing('active_patient', [
            'patient_id' => $patient->id,
            'date' => '2026-08-20',
        ]);
        $this->assertDatabaseMissing('active_patient', [
            'patient_id' => $patient->id,
            'date' => '2026-08-21',
        ]);
        $this->actingAs($user)->post(route('schedule.cloneWeek'), [
            'week' => 34,
            'year' => 2026,
        ])->assertRedirect();

        $this->assertSame(0, SchedulePatients::whereBetween('date', ['2026-08-24', '2026-08-30'])->count());
    }

    public function test_permanent_removal_from_next_week_does_not_conflict_with_current_treatment(): void
    {
        $user = $this->user('RECEPCIONIST');
        $schedule = $this->schedule();
        $machine = $this->machine('1');
        $patient = $this->patient();
        $current = $this->scheduled($patient, $schedule, $machine, '2026-08-20');
        $nextMonday = $this->scheduled($patient, $schedule, $machine, '2026-08-24');
        $nextWednesday = $this->scheduled($patient, $schedule, $machine, '2026-08-26');
        $activePatient = ActivePatient::where('patient_id', $patient->id)
            ->whereDate('date', '2026-08-20')
            ->firstOrFail();

        DB::table('nurse_patient')->insert([
            'active_patient_id' => $activePatient->id,
            'date' => '2026-08-20',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->deleteJson(route('schedule.permanentDestroy', $nextWednesday->id))
            ->assertOk();

        $this->assertNull($current->fresh()->deleted_at);
        $this->assertNotNull(SchedulePatients::withTrashed()->findOrFail($nextMonday->id)->deleted_at);
        $this->assertNotNull(SchedulePatients::withTrashed()->findOrFail($nextWednesday->id)->deleted_at);
        $this->assertNotNull($activePatient->fresh());
    }

    public function test_nurse_and_manager_remain_read_only(): void
    {
        $schedule = $this->schedule();
        $machine = $this->machine('1');
        $patient = $this->patient();
        $record = $this->scheduled($patient, $schedule, $machine, '2026-08-20');

        foreach (['NURSE', 'MANAGER'] as $position) {
            $user = $this->user($position);

            $this->actingAs($user)
                ->postJson(route('schedule.assign'), [
                    'patient_id' => $patient->id,
                    'schedules_id' => $schedule->id,
                    'date' => '2026-08-21',
                    'machine_id' => $machine->id,
                ])
                ->assertForbidden();

            $this->actingAs($user)
                ->patchJson(route('schedule.move', $record->id), ['machine_id' => $machine->id])
                ->assertForbidden();

            $this->actingAs($user)
                ->get(route('schedule.index', [2026, 34]))
                ->assertOk()
                ->assertDontSee('schedule-patient-modal')
                ->assertDontSee('Baja definitiva');
        }
    }

    public function test_receptionist_can_register_and_manage_patients_from_the_list(): void
    {
        $this->actingAs($this->user('RECEPCIONIST'));
        $this->get(route('patients.create'))->assertOk();
        $this->post(route('patients.store'), [
            'name' => 'Paciente',
            'last_name' => 'Prueba',
            'date_entry' => '2026-08-20',
        ])->assertRedirect(route('patients.index'))->assertSessionHas('success');
        $this->assertDatabaseHas('patient', ['name' => 'Paciente', 'last_name' => 'Prueba']);
        $patient = Patient::where('name', 'Paciente')->firstOrFail();
        $this->get(route('patients.index'))->assertOk()
            ->assertSee(route('patients.edit', $patient->id))
            ->assertSee(route('patients.destroy', $patient->id));
        $this->get(route('patients.edit', $patient->id))->assertOk();
        $this->get(route('users.index'))->assertForbidden();
    }

    public function test_provisional_emergency_does_not_consume_an_expedient_and_reception_can_assign_it(): void
    {
        (new Schedule)->forceFill(['id' => 5, 'schedule' => '00:00:00', 'schedule_type' => 'emergency'])->save();
        $machine = $this->machine('1');
        $data = ['name' => 'Provisional', 'last_name' => 'Prueba', 'birth_date' => '1980-01-01',
            'gender' => 'F', 'machine_id' => $machine->id];
        $this->actingAs($this->user('NURSE'))->get(route('attendance.attendanceSchedule'))
            ->assertOk()->assertSee('Registrar sin expediente');
        $this->post(route('attendance.emergency.provisional'), $data)
            ->assertRedirect(route('attendance.attendanceSchedule'))->assertSessionHasNoErrors();
        $patient = Patient::where('name', 'Provisional')->firstOrFail();
        $this->assertNull($patient->expedient_number);
        $this->assertDatabaseHas('active_patient', ['patient_id' => $patient->id, 'active' => 1]);
        $this->assertDatabaseHas('patient_expedient_sequences', ['id' => 1, 'last_number' => 737]);

        $this->post(route('attendance.emergency.provisional'), array_replace($data, ['name' => 'No persistir']))
            ->assertSessionHasErrors('machine_id');
        $this->assertDatabaseMissing('patient', ['name' => 'No persistir']);
        $url = route('patients.assignExpedient', $patient->id);
        $this->patchJson($url, ['suggestion' => 'PM-UH/EC738'])->assertForbidden();
        $this->actingAs($this->user('RECEPCIONIST'))->get(route('patients.show', $patient->id))
            ->assertOk()->assertSee('Asignar expediente PM-UH/EC738');
        $this->patch($url, ['suggestion' => 'PM-UH/EC737'])->assertSessionHasErrors('expedient');
        $this->patch($url, ['suggestion' => 'PM-UH/EC738'])->assertRedirect(route('patients.show', $patient->id));
        $this->assertDatabaseHas('patient', ['id' => $patient->id, 'expedient_number' => 'PM-UH/EC738']);
        $this->assertDatabaseHas('active_patient', ['patient_id' => $patient->id, 'active' => 1]);
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('position');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('enabled')->default(true);
            $table->boolean('need_change')->default(false);
            $table->timestamps();
        });

        Schema::create('patient', function (Blueprint $table) {
            $table->id();
            $table->string('expedient_number')->nullable()->unique();
            $table->unsignedBigInteger('linked_patient_id')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('gender')->nullable();
            $table->string('name');
            $table->string('last_name')->nullable();
            $table->string('last_name_two')->nullable();
            $table->date('date_entry')->nullable();
            $table->string('photo')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_expedient_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('last_number');
        });
        DB::table('patient_expedient_sequences')->insert(['id' => 1, 'last_number' => 737]);

        Schema::create('machines', function (Blueprint $table) {
            $table->id();
            $table->string('serial_number')->nullable();
            $table->string('machine_number');
            $table->timestamps();
        });

        Schema::create('schedules', function (Blueprint $table) {
            $table->id();
            $table->string('schedule');
            $table->string('schedule_type');
            $table->timestamps();
        });

        Schema::create('schedule_clone_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('source_year');
            $table->unsignedTinyInteger('source_week');
            $table->unsignedSmallInteger('target_year');
            $table->unsignedTinyInteger('target_week');
            $table->char('snapshot_hash', 64)->nullable();
            $table->unsignedInteger('records_count')->default(0);
            $table->string('status', 20)->default('active');
            $table->unsignedBigInteger('cloned_by')->nullable();
            $table->unsignedBigInteger('undone_by')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
        });

        Schema::create('schedules_patient', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedBigInteger('schedules_id');
            $table->date('date');
            $table->string('machine_id');
            $table->boolean('continue_schedule')->default(true);
            $table->unsignedBigInteger('clone_batch_id')->nullable();
            $table->unsignedBigInteger('patient_schedule_slot_id')->nullable();
            $table->boolean('is_temporary')->default(false);
            $table->string('attendance_mode')->nullable();
            $table->string('dialyzer_use')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('patient_schedule_slots', function (Blueprint $table) {
            $table->id();
            $table->string('attendance_mode')->nullable();
            $table->string('dialyzer_use')->nullable();
            $table->unsignedBigInteger('patient_id');
            $table->unsignedTinyInteger('weekday');
            $table->unsignedBigInteger('schedules_id');
            $table->unsignedBigInteger('machine_id');
            $table->boolean('active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['patient_id', 'weekday']);
            $table->unique(['weekday', 'schedules_id', 'machine_id']);
        });

        Schema::create('active_patient', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->date('date');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('nurse_patient', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('active_patient_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->date('date')->nullable();
            $table->timestamps();
        });

        Schema::create('supply_orders', function (Blueprint $table) {
            $table->id();
            $table->date('period_start');
            $table->date('period_end');
            $table->timestamp('generated_at');
            $table->timestamps();
        });

        Schema::create('dialysis_monitoring', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->string('vascular_access')->nullable();
            $table->boolean('history')->default(false);
            $table->timestamps();
        });

        Schema::create('dialysis_prescription', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('patient_id');
            $table->string('type_dialyzer')->nullable();
            $table->boolean('history')->default(false);
            $table->timestamps();
        });

        Schema::create('supplies', function (Blueprint $table) {
            $table->id();
            $table->string('material');
            $table->string('type');
            $table->string('for_vascular_access');
            $table->unsignedDecimal('units_per_patient', 10, 2)->default(1);
            $table->unsignedDecimal('existencias', 10, 2)->default(0);
            $table->text('reserve_origin')->nullable();
            $table->timestamps();
        });
    }

    private function user(string $position): User
    {
        return User::forceCreate([
            'name' => $position,
            'position' => $position,
            'email' => strtolower($position).uniqid().'@example.test',
            'password' => 'password',
            'enabled' => true,
            'need_change' => false,
        ]);
    }

    private function patient(?string $expedient = null, string $name = 'PACIENTE'): Patient
    {
        $expedient ??= 'EXP-'.uniqid();

        return Patient::create([
            'expedient_number' => $expedient,
            'name' => $name,
            'last_name' => 'PRUEBA',
            'last_name_two' => 'QA',
        ]);
    }

    private function schedule(): Schedule
    {
        return Schedule::create([
            'schedule' => '06:00:00',
            'schedule_type' => 'morning',
        ]);
    }

    private function machine(string $number): Machine
    {
        return Machine::create([
            'machine_number' => $number,
            'serial_number' => 'SERIAL-'.$number,
        ]);
    }

    private function scheduled(Patient $patient, Schedule $schedule, Machine $machine, string $date): SchedulePatients
    {
        $record = SchedulePatients::create([
            'patient_id' => $patient->id,
            'schedules_id' => $schedule->id,
            'date' => $date,
            'machine_id' => $machine->id,
            'continue_schedule' => true,
        ]);

        ActivePatient::create([
            'patient_id' => $patient->id,
            'date' => $date,
            'active' => true,
        ]);

        return $record;
    }
}
