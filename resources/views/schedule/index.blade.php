@extends('layouts.app')

@section('content')

@php($canEdit = !in_array(Auth::user()->position, ['NURSE', 'MANAGER']))

@if(Session::has('success'))
    <div class="alert2 alert2-success">
        <ul>
            <li>{!! Session::get('success') !!}<br></li>
        </ul>
    </div>
@endif
@if(Session::has('error'))
    <div class="alert2 alert2-danger">
        <ul>
            <li>{!! Session::get('error') !!}<br></li>
        </ul>
    </div>
@endif
@if($canEdit)
    <div id="schedule-feedback" class="alert d-none mb-3" role="status" aria-live="polite"></div>
@endif


@if($canEdit)
    <form method="POST" action="{{ route('schedule.cloneWeek') }}" class="d-inline-block">
        @csrf
        <input type="hidden" name="week" value="{{ $week }}">
        <input type="hidden" name="year" value="{{ $year }}">
        <button class="btn btn-success">
            Preparar siguiente semana
        </button>
    </form>

    @if($canSealHabitualSchedule && ! $habitualScheduleEstablished)
        <form method="POST"
              action="{{ route('schedule.sealHabitual', [$year, $week]) }}"
              class="d-inline-block ml-2"
              onsubmit="return confirm('¿Establecer esta semana como horario habitual? Los movimientos posteriores serán temporales.');">
            @csrf
            <button class="btn btn-outline-primary">
                Establecer esta semana como horario habitual
            </button>
        </form>
    @elseif($habitualScheduleEstablished)
        <span class="badge bg-primary ml-2">Horario habitual establecido</span>
    @endif

    @if($cloneBatch)
        <form method="POST"
              action="{{ route('schedule.undoCloneWeek', $cloneBatch->id) }}"
              class="d-inline-block ml-2"
              onsubmit="return confirm('¿Desea deshacer la clonación de la siguiente semana?');">
            @csrf
            @method('DELETE')
            <button class="btn btn-outline-danger" @disabled(! $cloneUndo['can_undo'])>
                Deshacer clonación de la siguiente semana
            </button>
        </form>

        @if(! $cloneUndo['can_undo'])
            <div class="text-danger small mt-2">{{ $cloneUndo['reason'] }}</div>
        @endif
    @endif
    <br>
@endif
<div class="d-flex justify-content-between align-items-center mb-3">

    <a href="{{ route('schedule.index', [$prevWeek->year, $prevWeek->weekOfYear]) }}"
       class="btn btn-outline-primary">
        ← Semana {{ $prevWeek->weekOfYear }}
    </a>

    <a href="{{ route('schedule.pdf', [$year, $week]) }}"
       target="_blank"
       class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-printer"></i> Imprimir PDF
    </a>

    <a href="{{ route('schedule.index', [$nextWeek->year, $nextWeek->weekOfYear]) }}"
       class="btn btn-outline-primary">
        Semana {{ $nextWeek->weekOfYear }} →
    </a>

</div>

<div class="container-fluid">

    <h4 class="text-center bg-warning p-2">
        <span id="weekly-vascular-access"
              role="button"
              tabindex="0"
              data-bs-toggle="popover"
              data-bs-trigger="hover focus"
              data-bs-placement="bottom"
              title="Accesos vasculares por día">
            SEMANA {{ $week }} ({{ $range }})
            <i class="bi bi-info-circle" aria-hidden="true"></i>
            <span class="visually-hidden">Ver conteo de accesos vasculares por día</span>
        </span>
    </h4>

    <div class="d-flex justify-content-center gap-3 mb-3" id="vascular-access-legend">
        <span class="badge bg-light text-dark border px-3 py-2">
            <strong>F</strong> = Fístula (<span data-vascular-count="fistula">{{ $vascularAccessCounts['fistula'] }}</span>)
        </span>
        <span class="badge bg-light text-dark border px-3 py-2">
            <strong>C</strong> = Catéter (<span data-vascular-count="catheter">{{ $vascularAccessCounts['catheter'] }}</span>)
        </span>
    </div>

    <div class="d-flex flex-wrap justify-content-center gap-2 mb-3 small" aria-label="Claves de color del horario">
        <strong style="color: #0070C0;">■ ISAPEG</strong>
        <strong style="color: #FF0000;">■ IMSS</strong>
        <strong class="px-2" style="background-color: #FFC000;">NIPRO</strong>
        <strong class="px-2" style="background-color: #BDD7EE;">Máquina 5008</strong>
    </div>

    <x-table title="PRIMER TURNO 6:00 - 9:30" :shiftData="$agenda[1]" :machines="$machines" :dates="$dates" :scheduleId="1" :canEdit="$canEdit" />
    <x-table title="SEGUNDO TURNO 10:00 - 13:30" :shiftData="$agenda[2]" :machines="$machines" :dates="$dates" :scheduleId="2" :canEdit="$canEdit" />
    <x-table title="TERCER TURNO 14:00 - 17:30" :shiftData="$agenda[3]" :machines="$machines" :dates="$dates" :scheduleId="3" :canEdit="$canEdit" />
    <x-table title="CUARTO TURNO 17:30 - 21:00" :shiftData="$agenda[4]" :machines="$machines" :dates="$dates" :scheduleId="4" :canEdit="$canEdit" />

</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const trigger = document.getElementById('weekly-vascular-access');
        const dailyCounts = @json($vascularAccessCountsByDate);

        function popoverContent() {
            return Object.values(dailyCounts).map(function (day) {
                return '<div class="text-nowrap"><strong>' + day.label + ':</strong> '
                    + 'F ' + day.fistula + ' · C ' + day.catheter + '</div>';
            }).join('');
        }

        window.adjustScheduleVascularDayCount = function (date, vascularAccess, amount) {
            if (! dailyCounts[date] || ! Object.prototype.hasOwnProperty.call(dailyCounts[date], vascularAccess)) {
                return;
            }

            dailyCounts[date][vascularAccess] = Math.max(0, dailyCounts[date][vascularAccess] + amount);
        };

        if (trigger) {
            new bootstrap.Popover(trigger, {
                html: true,
                content: popoverContent,
            });
        }
    });
</script>

@include("schedule.partials.interactive")

@endsection
