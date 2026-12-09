<?php
namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use App\Models\Patient;
use App\Utils;
use App\Models\NursePatient;
use App\Models\DialysisMonitoring;
use App\Models\DialysisPrescription;
use App\Models\TransHemodialysis;
use App\Models\PreHemodialysis;
use App\Models\PostHemoDialysis;
use App\Models\EvaluationRisk;
use App\Services\PatientExpedientService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class PatientController extends Controller
{
    public function index(Request $request)
    {
        return $this->search($request);
    }

    public function create()
    {
        return view('patients.form');
    }

    public function store(Request $request)
    {
        try {
            $request->validate([
                'name' => 'required|string|max:255',
                'last_name' => 'required|string|max:255',
                'last_name_two' => 'nullable|string|max:255',
                'gender' => 'nullable|string|in:M,F|max:255',
                'height' => 'nullable|numeric',
                'contact_phone_number' => 'nullable|numeric|digits:10',
                'birth_date' => 'nullable|date',
                'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:15360',
                'date_entry' => 'required|date',
            ]);
            $patient=$request->all();
            $patient['photo'] = Utils::saveImage($request->file('photo'));
            DB::transaction(function () use ($patient) {
                $patient['expedient_number'] = app(PatientExpedientService::class)->reserve();
                Patient::create($patient);
            }, 3);
            return redirect()->route('patients.index')->with('success', 'Paciente dado de alta exitosamente');
        } catch (Throwable $th) {
            switch ($th->getCode()) {
                case 23000:
                        return redirect()->back()->withInput()->withErrors(['message' => 'Usuario Duplicado']);
                    break;
                default:
                        return redirect()->back()->withInput()->withErrors(__($th->getMessage()));
                    break;
            }
        }
    }
    public function search(Request $request){
        $search = $request->validate(['search' => 'nullable|string|max:255'])['search'] ?? null;
        $patients = Patient::whereNull('linked_patient_id');

        if ($search ?? false) {
            $patients->where(fn ($query) => $query->where('expedient_number', 'like', '%'.$search.'%')
                ->orWhere('name', 'like', '%'.$search.'%')->orWhere('last_name', 'like', '%'.$search.'%')
                ->orWhere('last_name_two', 'like', '%'.$search.'%'));
        }
        if ($request->boolean('without_expedient')) {
            $patients->whereNull('expedient_number');
        }
        $patients = $patients->paginate(10)->withQueryString();
        if (! $patients) {
            $error = ValidationException::withMessages(['Error' => 'Paciente no encontrado']);
            throw $error;
        }
        return view('patients.index', compact('patients'));
    }

    public function show(Request $request, $id)
    {
        $patient = Patient::findOrFail($id);
        $suggestedExpedient = null;
        $matches = collect();
        if ($patient->expedient_number === null && $patient->linked_patient_id === null
            && in_array(auth()->user()->position, ['RECEPCIONIST', 'ROOT'], true)) {
            $suggestedExpedient = app(PatientExpedientService::class)->suggest();
            $lookup = $request->validate(['lookup' => 'nullable|string|max:255'])['lookup'] ?? null;
            if ($lookup) {
                $matches = Patient::whereNull('linked_patient_id')->where('expedient_number', $lookup)->limit(10)->get();
            }
        }

        return view('patients.show', compact('patient', 'suggestedExpedient', 'matches'));
    }

    public function assignExpedient(Request $request, $id, PatientExpedientService $expedients)
    {
        $data = $request->validate(['suggestion' => ['required', 'string', 'max:255']]);
        DB::transaction(function () use ($id, $expedients, $data) {
            $number = $expedients->reserve($data['suggestion']);
            if ($number === null) {
                throw ValidationException::withMessages(['expedient' => 'La sugerencia cambió. Confirma el nuevo número.']);
            }
            $patient = Patient::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($patient->expedient_number !== null || $patient->linked_patient_id !== null) {
                throw ValidationException::withMessages(['expedient' => 'El paciente ya fue regularizado.']);
            }
            $patient->update(['expedient_number' => $number]);
        }, 3);

        return redirect()->route('patients.show', $id)->with('success', 'Número de expediente asignado.');
    }

    public function linkExpedient(Request $request, $id)
    {
        $data = $request->validate(['destination_id' => ['required', 'integer', 'exists:patient,id']]);
        $targetId = (int) $data['destination_id'];
        DB::transaction(function () use ($id, $targetId, $request) {
            $patients = Patient::whereIn('id', [$id, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $patients->get($id);
            $target = $patients->get($targetId);
            if (! $source || ! $target || $source->expedient_number !== null || $source->linked_patient_id !== null
                || ! $target->expedient_number || $target->linked_patient_id !== null) {
                throw ValidationException::withMessages(['expedient' => 'Selecciona un expediente existente y un paciente sin expediente.']);
            }
            if (! $source->birth_date || ! $target->birth_date || ! $source->birth_date->isSameDay($target->birth_date)) {
                throw ValidationException::withMessages(['expedient' => 'Las fechas de nacimiento deben coincidir antes de vincular los registros.']);
            }

            $ids = [$source->id, $target->id];
            $sessions = DB::table('active_patient')->whereIn('patient_id', $ids)->orderBy('id')->lockForUpdate()->get();
            $assignments = DB::table('nurse_patient')->whereIn('active_patient_id', $sessions->pluck('id'))
                ->orderBy('id')->lockForUpdate()->get()->groupBy('active_patient_id');
            if ($sessions->contains(fn ($session) => ($session->patient_id == $source->id
                    && ! $assignments->has($session->id)) || $assignments->get($session->id, collect())->contains(fn ($row) => ! $row->history))) {
                throw ValidationException::withMessages(['expedient' => 'Finaliza las atenciones pendientes antes de vincular el expediente.']);
            }

            foreach (['active_patient', 'schedules_patient'] as $table) {
                $dates = DB::table($table)->where('patient_id', $source->id)->pluck('date');
                if (DB::table($table)->where('patient_id', $target->id)->whereIn('date', $dates)->exists()) {
                    throw ValidationException::withMessages(['expedient' => 'Ambos pacientes tienen registros en la misma fecha. No se realizó la vinculación.']);
                }
            }
            if (DB::table('patient_schedule_slots')->where('patient_id', $source->id)->exists()) {
                throw ValidationException::withMessages(['expedient' => 'El registro provisional tiene un horario habitual. No se realizó la vinculación.']);
            }

            $clinicalTables = ['dialysis_monitoring', 'dialysis_prescription', 'pre_hemodialysis',
                'trans_hemodialysis', 'post_hemodialysis', 'evaluation_risk', 'nurse_valuation',
                'oxygen_therapy', 'medication_administration', 'medic_note', 'time_out',
                'verification', 'double_verifications'];
            foreach ($clinicalTables as $table) {
                if (DB::table($table)->whereIn('patient_id', $ids)->where('history', 0)->exists()) {
                    throw ValidationException::withMessages(['expedient' => 'Hay registros clínicos sin cerrar. No se realizó la vinculación.']);
                }
            }
            foreach (array_merge($clinicalTables, ['active_patient', 'schedules_patient']) as $table) {
                DB::table($table)->where('patient_id', $source->id)->update(['patient_id' => $target->id]);
            }
            $source->forceFill(['linked_patient_id' => $target->id, 'linked_at' => now(), 'linked_by' => $request->user()->id])->save();
        }, 3);

        return redirect()->route('patients.show', $targetId)->with('success', 'Atención vinculada al expediente existente.');
    }

    public function edit($id)
    {
        $patient = Patient::findOrFail($id);
        return view('patients.form', compact('patient'));
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'expedient_number' => 'nullable|string|max:255',
            'name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'last_name_two' => 'nullable|string|max:255',
            'gender' => 'nullable|string|in:M,F|max:255',
            'birth_date' => 'nullable|date',
            'height' => 'nullable|numeric',
            'contact_phone_number' => 'nullable|numeric|digits:10',
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:15360',
            'date_entry' => 'nullable|date',
        ]);
        $query=$request->all();
        $patient = Patient::findOrFail($id);
        if ($patient->expedient_number === null) {
            unset($query['expedient_number']);
        }

        if ($request->hasFile('photo')) {
            Utils::deleteImage($patient->photo);
            $query['photo'] = Utils::saveImage($request->file('photo'));
        }
        $patient->update($query);
        return redirect()->route('patients.show', $patient->id)->with('success', 'Paciente actualizado exitosamente');
    }

    public function destroy($id)
    {
        $patient = Patient::findOrFail($id);
        if ($patient->linked_patient_id || Patient::where('linked_patient_id', $id)->exists()) {
            return back()->withErrors(['expedient' => 'No se puede eliminar un registro con una vinculación de expediente.']);
        }
        $patient->delete();
        Utils::deleteImage($patient->photo);
        return redirect()->route('patients.index')->with('success', 'Paciente eliminado exitosamente');
    }
    public function showPhoto($id)
    {
        $patient = Patient::findOrFail($id);

        return view('patients.photo', compact('patient'));
    }
    public function photo(Request $request,$id)
    {
        $request->validate([
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:15360',
        ]);
        $query=$request->all();
        $patient = Patient::findOrFail($id);
        if ($request->hasFile('photo')) {
            Utils::deleteImage($patient->photo);
            $query['photo'] = Utils::saveImage($request->file('photo'));
        }
        $patient->update($query);

        return redirect()->route('patients.show',$patient->id)->with('success', 'Paciente actualizado exitosamente');
    }
}
