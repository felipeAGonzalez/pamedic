@extends('layouts.app')

@section('content')
    <div class="container">
        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @foreach($errors->all() as $error)
            <div class="alert alert-danger" role="alert">{{ $error }}</div>
        @endforeach
        <div class="card">
            <div class="card-header">
                <h2>información del Paciente</h2>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-4">
                            @php
                                $photo = $patient->gender == 'M' ? 'no-photo-m.png' : 'no-photo-f.png';
                            @endphp
                        <td><img src="{{$patient->photo ? asset($patient->photo) : asset('default/' . $photo)}}" alt="Imagen de Ejemplo" class="img-fluid"></td>
                    </div>
                    <div class="col-md-8">
                        <h4><strong>{{ $patient->name }} {{ $patient->last_name }} {{ $patient->last_name_two }}</strong></h4>
                        <p><strong>Expediente:</strong> {{ $patient->expedient_number ?? 'Sin expediente' }}</p>
                        @if($patient->linked_patient_id)
                            <p>Registro provisional <a href="{{ route('patients.show', $patient->linked_patient_id) }}">vinculado a un expediente existente</a>.</p>
                        @endif
                        <p><strong>Fecha de Nacimiento:</strong> {{ $patient->birth_date ? $patient->birth_date->format('d/m/Y') : 'Sin fecha de nacimiento' }}</p>
                        <p><strong>Edad:</strong> {{ $patient->birth_date ? $patient->birth_date->age : 'Sin fecha de nacimiento' }}</p>
                        <p><strong>Fecha de Ingreso:</strong> {{ $patient->date_entry ? $patient->date_entry->format('d/m/Y') : 'Sin Fecha de entrada' }}</p>
                        <p><strong>Fecha de Antigüedad:</strong> {{ $patient->date_entry ? $patient->date_entry->age : 'Sin Fecha de entrada' }}</p>
                        <p><strong>Teléfono de contacto:</strong> {{ $patient->contact_phone_number }}</p>
                        <p><strong>Talla:</strong> {{ $patient->height ? $patient->height . ' Mt' : 'Sin talla' }}</p>
                    </div>
                </div>
            </div>
        </div>
        @if($suggestedExpedient)
            <section class="mt-3">
                <h5>Regularizar expediente</h5>
                <form method="POST" action="{{ route('patients.assignExpedient', $patient->id) }}" class="mb-3">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="suggestion" value="{{ $suggestedExpedient }}">
                    <button class="btn btn-primary">Asignar expediente {{ $suggestedExpedient }}</button>
                </form>
                <form method="GET" action="{{ route('patients.show', $patient->id) }}" class="mb-2">
                    <label for="expedient-lookup">O vincular a un expediente existente</label>
                    <div class="input-group">
                        <input id="expedient-lookup" name="lookup" class="form-control" value="{{ request('lookup') }}" placeholder="Número completo de expediente" required>
                        <button class="btn btn-outline-primary">Buscar</button>
                    </div>
                </form>
                @forelse($matches as $match)
                    <form method="POST" action="{{ route('patients.linkExpedient', $patient->id) }}" class="mb-2"
                          onsubmit="return confirm('¿Confirmas que es el mismo paciente? Se vinculará su atención a este expediente.');">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="destination_id" value="{{ $match->id }}">
                        <span>{{ $match->expedient_number }} · {{ $match->name }} {{ $match->last_name }} {{ $match->last_name_two }}
                            · {{ $match->birth_date?->format('d/m/Y') ?? 'Sin fecha de nacimiento' }}</span>
                        <button class="btn btn-outline-primary btn-sm">Vincular atención</button>
                    </form>
                @empty
                    @if(request()->filled('lookup'))
                        <p>No se encontró ese expediente.</p>
                    @endif
                @endforelse
            </section>
        @endif
</div>
    <a href="{{ route('patients.index') }}" class="btn btn-secondary mt-3">Volver</a>
@endsection
