@extends('layouts.app')

@section('content')

<h1>Imprimir Hoja de Enfermería</h1>
<h3>Se muestran por defecto los pacientes atendidos el día de hoy</h3>
<div class="container">
        @if ($errors->any())
                <div class="alert2 alert2-danger">
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ __($error) }}<br></li>
                        @endforeach
                        </ul>
                    </div>
            @endif
    @if(session('success'))
    <div class="alert alert-success">
        {{ session('success') }}
    </div>
@endif
        <div class="row">
            <div class="col-md-6">
                <form action="{{ route('print.search') }}" method="GET" class="mb-3">
                    <div class="input-group mb-6">
                        <input type="text" name="search" class="form-control" placeholder="Buscar por nombre o número de expediente" value="{{ old('search', request('search')) }}">
                        <input type="date" name="date" class="form-control" aria-label="Fecha de sesión" value="{{ old('date', request('date')) }}">
                        <select name="shift" class="form-select" aria-label="Turno">
                            <option value="">Todos los turnos</option>
                            @foreach ($shifts->where('schedule_type', '!=', 'emergency')->values() as $shift)
                                <option value="{{ $shift->id }}" @selected(old('shift', request('shift')) == $shift->id)>
                                    Turno {{ $loop->iteration }} — {{ substr($shift->schedule, 0, 5) }}
                                </option>
                            @endforeach
                            @foreach ($shifts->where('schedule_type', 'emergency') as $shift)
                                <option value="{{ $shift->id }}" @selected(old('shift', request('shift')) == $shift->id)>Emergencias</option>
                            @endforeach
                        </select>
                            <button type="submit" class="btn btn-primary">Buscar</button>
                    </div>
                </form>
            </div>
        </div>
        <div class="table-responsive">
        <table class="table mt-4">
         <thead class="table-dark">
                <tr>
                    <th scope="col">Número de expediente</th>
                    <th scope="col">Foto</th>
                    <th scope="col">Nombre</th>
                    <th scope="col">Género</th>
                    <th scope="col">Fecha de nacimiento</th>
                    <th scope="col">Fecha de ultima sesión</th>
                    <th scope="col">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse($activePatients as $activePatient)
                    <tr>
                        <td>{{ $activePatient->patient->expedient_number}}</td>
                        <td>
                            <div style="width: 200px; height: 200px; overflow: hidden;">
                                <img src="{{$activePatient->patient->photo ? asset($activePatient->patient->photo) : asset('default/no-photo-m.png')}}" alt="Foto Paciente" style="width: auto; height: auto; object-fit: contain;">
                            </div>
                        </td>
                        <td>{{ $activePatient->patient->name . ' ' . $activePatient->patient->last_name . ' ' . $activePatient->patient->last_name_two }}</td>
                        <td>{{ $activePatient->patient->gender}}</td>
                        <td>{{ $activePatient->patient->birth_date ? $activePatient->patient->birth_date->format('d-m-Y') : 'Sin fecha de nacimiento' }}</td>
                        <td>{{ \Carbon\Carbon::parse($activePatient->date)->format('d-m-Y')}}</td>
                        <td>
                        <div >
                            <a href="{{ route('print.printNurseExpedientDate', ['id' => $activePatient->patient->id, 'date' => $activePatient->date]) }}" class="btn btn-info" target="_blank">Imprimir Hoja</a>
                        </div>
                        </td>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7">No se encontraron sesiones con los filtros seleccionados.</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="d-flex justify-content-end">
        </div>

@endsection
