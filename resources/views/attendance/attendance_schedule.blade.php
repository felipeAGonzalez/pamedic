@extends('layouts.app')

@section('content')

@if(Session::has('success'))
    <div class="alert2 alert2-success">
        <ul>
            <li>{!! Session::get('success') !!}<br></li>
        </ul>
    </div>
    @endif
    @if(Session::has('message'))
    <div class="alert2 alert-success">
        <ul>
            <li style="color: green;">{!! Session::get('message') !!}<br></li>
        </ul>
    </div>
    @endif
    @if ($errors->any())
        <div class="alert2 alert2-danger">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ __($error) }}<br></li>
                @endforeach
            </ul>
        </div>
    @endif
    <div class="container">
        <h1>Emergencia</h1>
        @if(auth()->user()->position === 'NURSE')
            <details class="mb-3" @if(old('_provisional')) open @endif>
                <summary class="btn btn-outline-primary">Registrar sin expediente</summary>
                <form action="{{ route('attendance.emergency.provisional') }}" method="POST" class="row g-2 mt-2">
                    @csrf
                    <input type="hidden" name="_provisional" value="1">
                    <label class="col-md-4">Nombre(s)
                        <input name="name" class="form-control" value="{{ old('name') }}" maxlength="255" required>
                    </label>
                    <label class="col-md-4">Primer apellido
                        <input name="last_name" class="form-control" value="{{ old('last_name') }}" maxlength="255" required>
                    </label>
                    <label class="col-md-4">Segundo apellido (opcional)
                        <input name="last_name_two" class="form-control" value="{{ old('last_name_two') }}" maxlength="255">
                    </label>
                    <label class="col-md-4">Fecha de nacimiento
                        <input type="date" name="birth_date" class="form-control" value="{{ old('birth_date') }}" max="{{ today()->toDateString() }}" required>
                    </label>
                    <label class="col-md-4">Sexo
                        <select name="gender" class="form-select" required>
                            <option value="">Seleccionar</option>
                            <option value="F" @selected(old('gender') === 'F')>Femenino</option>
                            <option value="M" @selected(old('gender') === 'M')>Masculino</option>
                        </select>
                    </label>
                    <label class="col-md-4">Máquina
                        <select name="machine_id" class="form-select" required>
                            <option value="">Seleccionar</option>
                            @foreach($machines as $machine)
                                <option value="{{ $machine->id }}" @selected(old('machine_id') == $machine->id)>Máquina {{ $machine->machine_number }}</option>
                            @endforeach
                        </select>
                    </label>
                    <div><button class="btn btn-primary" type="submit">Registrar urgencia de hoy</button></div>
                </form>
            </details>
        @endif

        <div class="row">
            <div class="col-md-6">
                <form action="{{ route('attendance.searchSchedule') }}" method="GET" class="mb-3">
                    <div class="input-group mb-6">
                        <input type="text" name="search" class="form-control" value="{{ request('search') }}" placeholder="Buscar por nombre o número de expediente">
                            <button type="submit" class="btn btn-primary">Buscar</button>
                    </div>
                </form>
            </div>
        </div>
        <table class="table">
             <thead class="table-dark">
                <tr>
                    <th>Foto</th>
                    <th>Numero de expediente</th>
                    <th>Nombre</th>
                    <th>Fecha de nacimiento</th>
                    <th>Genero</th>
                    @if($patients)
                        <th>Acción</th>
                    @endif

                </tr>
            </thead>
            <tbody>
                @if(! $patients)
                <tr>
                    <td>
                        <img src="{{ asset('default/no-photo-m.png') }}" alt="Foto" class="figure-img img-fluid rounded" style="max-width: 100px;">
                    </td>
                    <td>{{ '' }}</td>
                    <td>{{ '' }}</td>
                    <td>{{ '' }}</td>
                    <td>{{ '' }}</td>
                </tr>
                @else

                @foreach($patients as $patient)
                    <tr>
                        <td>
                            <img src="{{ $patient ? ($patient->photo ? asset($patient->photo) : asset('default/no-photo-m.png')) : '' }}" alt="Foto" class="figure-img img-fluid rounded" style="max-width: 100px;">
                        </td>
                        <td>{{ $patient->expedient_number ?? 'Sin expediente' }}</td>
                        <td>{{ $patient->name . ' ' . $patient->last_name . ' ' . $patient->last_name_two}}</td>
                        <td>{{ date('d/m/Y', strtotime($patient->birth_date))}}</td>
                        <td>{{ $patient->gender}}</td>
                        <td>
                            <form action="{{ route('attendance.register', $patient->id) }}" method="POST">
                                @csrf
                                @method('PATCH')
                               <div class="mb-3">
                                    <label for="date_{{ $patient->id }}" class="form-label">Fecha de emergencia</label>
                                    <input type="date" name="date" id="date_{{ $patient->id }}" class="form-control"
                                        value="{{ old('date', today()->toDateString()) }}" required>
                                </div>
                                <div class="mb-3">
                                    <label for="machine_id_{{ $patient->id }}">Máquina</label>
                                    <select name="machine_id" id="machine_id_{{ $patient->id }}" class="form-select" required>
                                        <option value="">Seleccionar máquina</option>
                                        @foreach($machines as $machine)
                                            <option value="{{ $machine->id }}" {{ (string) old('machine_id') === (string) $machine->id ? 'selected' : '' }}>
                                                Máquina {{ $machine->machine_number }} — SN: {{ $machine->serial_number }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <br>
                                <button type="submit" class="btn btn-primary">Registrar Emergencia</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                @endif
            </tbody>
            </tbody>
        </table>
            <div class="input-group">
                <div class="input-group-append">
                    <a href="{{ route('attendance.attendanceSchedule') }}" class="btn btn-info">Limpiar</a>
                </div>
            </div>
    </div>


</div>
@endsection
