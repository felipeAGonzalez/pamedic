<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\ResetOtherController as Reset;
use App\Http\Controllers\UserController;
use App\Http\Controllers\TreatmentController;
use App\Http\Controllers\PatientController;
use App\Http\Controllers\MedicineController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\PrintController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\EditController;
use App\Http\Controllers\MachineController;
use App\Http\Controllers\SupplyController;



/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', [LoginController::class, 'showLoginForm'])->name('showLoginForm');
Route::post('/login', [LoginController::class, 'login'])->name('login');
Route::get('/logout', [LogoutController::class, 'logout'])->name('logout');

Route::group(['middleware' => 'web', 'token.expired'], function () {
    Route::get('/', function () {
        if (Auth::check()) {
            return redirect()->route('welcome');
        } else {
            return view('auth.login');
        }
    });
});
Route::group(['middleware'=>['auth', 'receptionist.scope']],function () {

                Route::get('/welcome', function () {
                            return view('welcome');
                        })->name('welcome');


    Route::group(['middleware' => 'position:ROOT,DIRECTIVE,QUALITY,MANAGER,NEPHROLOGIST,RECEPCIONIST,WHAREHOUSE'], function () {

        Route::resource('machines', MachineController::class);

        Route::get('/machines', [MachineController::class, 'index'])->name('machines.index');
        Route::get('/machines/create', [MachineController::class, 'create'])->name('machines.create');
        Route::post('/machines', [MachineController::class, 'store'])->name('machines.store');
        Route::get('/machines/{id}', [MachineController::class, 'show'])->name('machines.show');
        Route::get('/machines/{id}/edit', [MachineController::class, 'edit'])->name('machines.edit');


        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{id}', [UserController::class, 'show'])->name('users.show');
        Route::get('/users/{id}/edit', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{id}', [UserController::class, 'update'])->name('users.update');
        Route::patch('/users/{id}/enabled', [UserController::class, 'updateEnabled'])->middleware('position:ROOT,QUALITY')->name('users.enabled');
        Route::delete('/users/{id}', [UserController::class, 'destroy'])->name('users.destroy');

        Route::group(['middleware' => 'position:ROOT,DIRECTIVE,QUALITY,NEPHROLOGIST,RECEPCIONIST,WHAREHOUSE'], function () {
            Route::get('/schedule/create', [ScheduleController::class, 'create'])->name('schedule.create');
            Route::get('/schedule/search', [AttendanceController::class, 'search'])->name('schedule.search');
            Route::get('/schedule/patient-search', [ScheduleController::class, 'searchPatients'])->name('schedule.patientSearch');
            Route::post('/schedule/assign', [ScheduleController::class, 'assignPatient'])->name('schedule.assign');
            Route::post('/schedule/{year}/{week}/seal', [ScheduleController::class, 'sealHabitualSchedule'])->name('schedule.sealHabitual');
            Route::patch('/schedule/{id}/move', [ScheduleController::class, 'movePatient'])->name('schedule.move');
            Route::patch('/schedule/{id}/habitual', [ScheduleController::class, 'makeHabitual'])->name('schedule.makeHabitual');
            Route::patch('/schedule/{id}/preferences', [ScheduleController::class, 'updateAppointmentPreferences'])
                ->middleware('position:RECEPCIONIST,ROOT')->name('schedule.updateAppointmentPreferences');
            Route::delete('/schedule/{id}/permanent', [ScheduleController::class, 'permanentDestroy'])->name('schedule.permanentDestroy');
            Route::delete('/schedule/clone-week/{batch}/undo', [ScheduleController::class, 'undoCloneWeek'])->name('schedule.undoCloneWeek');
            Route::post('/schedule', [ScheduleController::class, 'store'])->name('schedule.store');
            Route::get('/schedule/{id}', [ScheduleController::class, 'show'])->name('schedule.show');
            Route::get('/schedule/{id}/edit', [ScheduleController::class, 'edit'])->name('schedule.edit');
            Route::put('/schedule/{id}', [ScheduleController::class, 'update'])->name('schedule.update');
            Route::delete('/schedule/{id}', [ScheduleController::class, 'destroy'])->name('schedule.destroy');
            Route::post('/schedule/clone-week',[ScheduleController::class,'cloneWeek'])->name('schedule.cloneWeek');
        });

        Route::get('/patients/{id}/edit', [PatientController::class, 'edit'])->name('patients.edit');
        Route::put('/patients/{id}', [PatientController::class, 'update'])->name('patients.update');
        Route::delete('/patients/{id}', [PatientController::class, 'destroy'])->name('patients.destroy');

        Route::get('/medicines', [MedicineController::class, 'index'])->name('medicines.index');
        Route::get('/medicines/create', [MedicineController::class, 'create'])->name('medicines.create');
        Route::post('/medicines', [MedicineController::class, 'store'])->name('medicines.store');
        Route::get('/medicines/{id}/edit', [MedicineController::class, 'edit'])->name('medicines.edit');
        Route::put('/medicines/{id}', [MedicineController::class, 'update'])->name('medicines.update');
        Route::get('/medicines/{id}', [MedicineController::class, 'show'])->name('medicines.show');
        Route::delete('/medicines/{id}', [MedicineController::class, 'destroy'])->name('medicines.destroy');

        Route::get('/print', [PrintController::class, 'index'])->name('print.index');
        Route::get('/print/search', [PrintController::class,'search'])->name('print.search');
        Route::get('/print/expedient/{id}', [PrintController::class,'printNurseExpedient'])->name('print.printNurseExpedient');
        Route::get('/print/timeOut/{id}/date/{date}', [PrintController::class,'printTimeOut'])->name('print.printTimeOut');
        Route::get('/print/expedient/{id}/date/{date}', [PrintController::class,'printNurseExpedient'])->name('print.printNurseExpedientDate');

        Route::get('/print/medic/note', [PrintController::class, 'indexMedicNote'])->name('print.medicNote');
        Route::get('/print/timeOut/validation', [PrintController::class, 'indexTimeOut'])->name('print.timeOut');
        Route::get('/print/medic/form/{id}/{date}', [PrintController::class, 'createMedicNote'])->name('print.note');
        Route::get('/print/search/note', [PrintController::class,'searchMedicNote'])->name('noteMedic.search');
        Route::post('/print/medic/store', [PrintController::class, 'store'])->name('noteMedic.store');
        Route::get('/print/note/{id}', [PrintController::class,'printMedicNote'])->name('print.printMedicNote');
        Route::get('/print/note/{id}/date/{date}', [PrintController::class,'printMedicNote'])->name('print.noteMedicDate');


        Route::delete('/delete/treatment/{id}', [EditController::class, 'destroyTreatment'])->name('delete.treatment');
    });

    Route::group(['middleware' => 'position:ROOT,DIRECTIVE,QUALITY,MANAGER,NEPHROLOGIST,RECEPCIONIST,WHAREHOUSE,NURSE'], function () {
        Route::get('/schedule/{year}/{week}/pdf', [ScheduleController::class, 'printPdf'])->name('schedule.pdf');
        Route::get('/schedule/{year?}/{week?}', [ScheduleController::class,'index'])->name('schedule.index');
    });

    Route::get('/edit', [EditController::class, 'index'])->name('edit.index');
    Route::get('/edit/search', [EditController::class,'search'])->name('edit.search');
    Route::get('/edit/create/{id}/fecha/{date}', [EditController::class, 'create'])->name('edit.create');
    Route::get('/edit/createPres/{id}/fecha/{date}', [EditController::class, 'createPres'])->name('edit.createPres');
    Route::get('/edit/create/pre-hemo/{id}/fecha/{date}', [EditController::class, 'createPreHemo'])->name('edit.createPreHemo');
    Route::get('/edit/create/trans-hemo/{id}/fecha/{date}', [EditController::class, 'createTransHemo'])->name('edit.createTransHemo');
    Route::get('/edit/create/post-hemo/{id}/fecha/{date}', [EditController::class, 'createPostHemo'])->name('edit.createPostHemo');
    Route::get('/edit/create/evaluation/{id}/fecha/{date}', [EditController::class, 'createEvaluation'])->name('edit.createEvaluation');
    Route::get('/edit/create/evaluationN/{id}/fecha/{date}', [EditController::class, 'createEvaluationNurse'])->name('edit.createEvaluationNurse');
    Route::get('/edit/create/medicine/{id}/fecha/{date}', [EditController::class, 'createMedicineAdmin'])->name('edit.createMedicineAdmin');
    Route::get('/edit/finalice/{id}/fecha/{date}', [EditController::class, 'finaliceTreatment'])->name('edit.finaliceTreatment');
    Route::delete('/edit/fill/{id}', [EditController::class, 'destroy'])->name('edit.destroy');

    Route::post('/edit/fill', [EditController::class, 'fill'])->name('edit.fill');
    Route::post('/edit/fillPres', [EditController::class, 'fillPres'])->name('edit.fillPres');
    Route::post('/edit/fill/pre-hemo', [EditController::class, 'fillPreHemo'])->name('edit.fillPreHemo');
    Route::post('/edit/fill/trans-hemo', [EditController::class, 'fillTransHemo'])->name('edit.fillTransHemo');
    Route::post('/edit/fill/post-hemo', [EditController::class, 'fillPostHemo'])->name('edit.fillPostHemo');
    Route::post('/edit/fill/evaluation', [EditController::class, 'fillEvaluation'])->name('edit.fillEvaluation');
    Route::post('/edit/fill/evaluationN', [EditController::class, 'fillNurseEvaluation'])->name('edit.fillNurseEvaluation');
    Route::post('/edit/fill/medicine', [EditController::class, 'fillMedicineAdmin'])->name('edit.fillMedicineAdmin');
    Route::delete('/edit/fill/{id}/{date}', [EditController::class, 'destroyTreatmentPast'])->name('edit.destroyTreatmentPast');

    Route::get('/patients/search', [PatientController::class,'search'])->name('patients.search');
    Route::get('/patients/create', [PatientController::class, 'create'])->name('patients.create');
    Route::post('/patients', [PatientController::class, 'store'])->name('patients.store');
    Route::patch('/patients/{id}/expedient', [PatientController::class, 'assignExpedient'])
        ->middleware('position:RECEPCIONIST,ROOT')->name('patients.assignExpedient');
    Route::patch('/patients/{id}/link', [PatientController::class, 'linkExpedient'])
        ->middleware('position:RECEPCIONIST,ROOT')->name('patients.linkExpedient');
    Route::get('/patients', [PatientController::class, 'index'])->name('patients.index');
    Route::get('/patients/{id}', [PatientController::class, 'show'])->name('patients.show');
    Route::patch('/patients/{id}/photo', [PatientController::class, 'photo'])->name('patients.photo');
    Route::get('/patients/photo/{id}', [PatientController::class, 'showPhoto'])->name('patients.show.photo');

    Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance.index');
    Route::get('/attendance/search', [AttendanceController::class, 'search'])->name('attendance.search');
    Route::patch('/attendance/register/{id}', [AttendanceController::class, 'register'])->name('attendance.register');
    Route::get('/attendance/list', [AttendanceController::class, 'list'])->name('attendance.list');
    Route::get('/attendance/list/refresh', [AttendanceController::class, 'refresh'])->name('attendance.list.refresh');
    Route::post('/attendance/nurseAsigne/{id}', [AttendanceController::class, 'asigne'])->middleware('position:NURSE,MANAGER')->name('attendance.asigne');

    Route::get('/attendance/schedule', [AttendanceController::class, 'attendanceSchedule'])->name('attendance.attendanceSchedule');
    Route::get('/attendance/schedule/search', [AttendanceController::class, 'searchSchedule'])->name('attendance.searchSchedule');
    Route::post('/attendance/schedule/provisional', [AttendanceController::class, 'registerProvisionalEmergency'])
        ->middleware('position:NURSE')->name('attendance.emergency.provisional');
    Route::patch('/attendance/schedule/register/{id}', [AttendanceController::class, 'register'])->name('attendance.register');
    Route::get('/attendance/schedule/list', [AttendanceController::class, 'list'])->name('attendance.list');
    Route::post('/attendance/schedule/nurseAsigne/{id}', [AttendanceController::class, 'asigne'])->middleware('position:NURSE,MANAGER')->name('attendance.asigne');

    Route::get('/treatment', [TreatmentController::class, 'index'])->name('treatment.index');
    Route::get('/treatment/create/{id}', [TreatmentController::class, 'create'])->name('treatment.create');
    Route::get('/treatment/createPres/{id}', [TreatmentController::class, 'createPres'])->name('treatment.createPres');
    Route::get('/treatment/create/pre-hemo/{id}', [TreatmentController::class, 'createPreHemo'])->name('treatment.createPreHemo');
    Route::get('/treatment/create/trans-hemo/{id}', [TreatmentController::class, 'createTransHemo'])->name('treatment.createTransHemo');
    Route::get('/treatment/create/post-hemo/{id}', [TreatmentController::class, 'createPostHemo'])->name('treatment.createPostHemo');
    Route::get('/treatment/create/evaluation/{id}', [TreatmentController::class, 'createEvaluation'])->name('treatment.createEvaluation');
    Route::get('/treatment/create/evaluationN/{id}', [TreatmentController::class, 'createEvaluationNurse'])->name('treatment.createEvaluationNurse');
    Route::get('/treatment/create/medicine/{id}', [TreatmentController::class, 'createMedicineAdmin'])->name('treatment.createMedicineAdmin');
    Route::get('/treatment/create/oxygen/{id}', [TreatmentController::class, 'createOxygenTherapy'])->name('treatment.createOxygen');
    Route::get('/treatment/create/weight/{id}', [TreatmentController::class, 'createWeight'])->name('treatment.createWeight');
    Route::get('/treatment/create/timeout/{id}', [TreatmentController::class, 'createTimeOut'])->name('treatment.createTimeOut');
    Route::delete('/treatment/assignment/{id}', [TreatmentController::class, 'undoAssignment'])->middleware('position:NURSE,MANAGER')->name('treatment.assignment.undo');
    Route::post('/treatment/{activePatient}/copy-previous', [TreatmentController::class, 'copyPreviousTreatment'])->name('treatment.copyPrevious');
    Route::patch('/treatment/finalize/{id}', [TreatmentController::class, 'finaliceTreatment'])->middleware('position:NURSE,MANAGER,ROOT')->name('treatment.finalize');
    Route::delete('/treatment/fill/{id}', [TreatmentController::class, 'destroy'])->name('treatment.destroy');

    Route::post('/treatment/fill', [TreatmentController::class, 'fill'])->name('treatment.fill');
    Route::post('/treatment/fillPres', [TreatmentController::class, 'fillPres'])->name('treatment.fillPres');
    Route::post('/treatment/fill/pre-hemo', [TreatmentController::class, 'fillPreHemo'])->name('treatment.fillPreHemo');
    Route::post('/treatment/fill/trans-hemo', [TreatmentController::class, 'fillTransHemo'])->name('treatment.fillTransHemo');
    Route::post('/treatment/fill/post-hemo', [TreatmentController::class, 'fillPostHemo'])->name('treatment.fillPostHemo');
    Route::post('/treatment/fill/evaluation', [TreatmentController::class, 'fillEvaluation'])->name('treatment.fillEvaluation');
    Route::post('/treatment/fill/evaluationN', [TreatmentController::class, 'fillNurseEvaluation'])->name('treatment.fillNurseEvaluation');
    Route::post('/treatment/fill/medicine', [TreatmentController::class, 'fillMedicineAdmin'])->name('treatment.fillMedicineAdmin');
    Route::post('/treatment/fillWeight', [TreatmentController::class, 'fillWeight'])->name('treatment.fillWeight');
    Route::post('/treatment/fill/oxygen', [TreatmentController::class, 'fillOxygenTherapy'])->name('treatment.fillOxygen');
    Route::post('/treatment/fill/timeout', [TreatmentController::class, 'fillTimeOut'])->name('treatment.fillTimeOut');

    Route::get('/supplies/calculate', [SupplyController::class, 'suppliesCalculate'])->name('supplies.calculate');
    Route::post('/supplies/pdf', [SupplyController::class, 'printSupplies'])->name('supplies.pdf');
    Route::get('/supplies/orders/{order}/pdf', [SupplyController::class, 'reprintSupplies'])->name('supplies.reprint');
    Route::resource('supplies', SupplyController::class);

    Route::match(['get', 'post'],'password/view', [LoginController::class, 'password'])->name('password.view');
    Route::post('password/reset', [UserController::class, 'changePassword'])->name('password.update');
    Route::post('password/reset/{id}', [UserController::class, 'resetPassword'])->name('password.reset');
});
