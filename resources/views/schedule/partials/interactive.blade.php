@if($canEdit)

    <div class="modal fade" id="schedule-patient-modal" tabindex="-1" aria-labelledby="schedule-patient-modal-title" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="schedule-patient-modal-title">Agregar paciente al horario</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
                </div>
                <div class="modal-body">
                    <p id="schedule-target-description" class="text-muted"></p>
                    <label for="schedule-attendance-mode" class="form-label">Modalidad de atención</label>
                    <select id="schedule-attendance-mode" class="form-select mb-2">
                        <option value="">Seleccionar modalidad</option>
                        <option value="insured">Con derechohabiencia</option>
                        <option value="private">Particular</option>
                    </select>
                    <label for="schedule-dialyzer-use" class="form-label">Dializador</label>
                    <select id="schedule-dialyzer-use" class="form-select mb-3">
                        <option value="">Seleccionar dializador</option>
                        <option value="reusable">Reutilizable</option>
                        <option value="disposable">Desechable</option>
                    </select>
                    <form id="schedule-patient-search-form">
                        <label for="schedule-patient-search" class="form-label">Nombre o número de expediente</label>
                        <div class="input-group">
                            <input id="schedule-patient-search" type="search" class="form-control"
                                   minlength="2" maxlength="100" required autocomplete="off">
                            <button type="submit" class="btn btn-primary">Buscar</button>
                        </div>
                        <div id="schedule-search-error" class="text-danger mt-2" role="alert"></div>
                    </form>
                    <div id="schedule-patient-results" class="list-group mt-3"></div>
                </div>
            </div>
        </div>
    </div>

    <style>
        .schedule-cell {
            vertical-align: top;
            transition: background-color .15s ease, outline-color .15s ease;
        }
        .schedule-cell[role="button"]:hover,
        .schedule-cell[role="button"]:focus {
            background-color: #f5f8ff;
            outline: 2px solid #8da8ff;
            outline-offset: -2px;
        }
        .schedule-cell.schedule-drop-target {
            background-color: #e8f4ff;
            outline: 2px dashed #0d6efd;
            outline-offset: -3px;
        }
        .schedule-patient-card[draggable="true"] {
            cursor: grab;
        }
        .schedule-patient-card.is-dragging {
            opacity: .55;
        }
        .schedule-card-actions form {
            margin: 0;
        }
        #schedule-feedback.schedule-feedback-floating {
            position: fixed;
            top: 1rem;
            right: 1rem;
            z-index: 1080;
            max-width: min(420px, calc(100vw - 2rem));
            box-shadow: 0 .25rem .75rem rgba(0, 0, 0, .15);
        }
    </style>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const csrfToken = @json(csrf_token());
            const patientSearchUrl = @json(route('schedule.patientSearch'));
            const assignUrl = @json(route('schedule.assign'));
            const scheduleBaseUrl = @json(url('/schedule'));
            const modalElement = document.getElementById('schedule-patient-modal');
            const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
            const searchForm = document.getElementById('schedule-patient-search-form');
            const searchInput = document.getElementById('schedule-patient-search');
            const results = document.getElementById('schedule-patient-results');
            const searchError = document.getElementById('schedule-search-error');
            const targetDescription = document.getElementById('schedule-target-description');
            const feedback = document.getElementById('schedule-feedback');
            let targetCell = null;
            let draggedCard = null;

            function showFeedback(message, type) {
                feedback.textContent = message;
                feedback.className = 'alert schedule-feedback-floating alert-' + (type || 'success');
            }

            async function responseData(response) {
                try {
                    return await response.json();
                } catch (error) {
                    return {};
                }
            }

            function refreshCell(cell) {
                const count = cell.querySelectorAll('.schedule-patient-card').length;
                cell.dataset.recordCount = String(count);
                const placeholder = cell.querySelector('.schedule-empty-placeholder');

                if (placeholder) {
                    placeholder.remove();
                }

                if (count === 0) {
                    const empty = document.createElement('div');
                    empty.className = 'schedule-empty-placeholder text-muted text-center py-2';
                    empty.innerHTML = '<i class="bi bi-person-plus"></i> Agregar';
                    cell.appendChild(empty);
                }
            }

            function adjustVascularCount(vascularAccess, amount) {
                if (! vascularAccess) {
                    return;
                }

                const count = document.querySelector('[data-vascular-count="' + vascularAccess + '"]');
                if (count) {
                    count.textContent = String(Math.max(0, Number(count.textContent) + amount));
                }
            }

            function updateCardScheduleState(card, machineId) {
                const habitualMachineId = card.dataset.habitualMachineId;
                const isTemporary = card.dataset.temporary === '1';
                const hasDailyChange = habitualMachineId !== '' && habitualMachineId !== String(machineId);
                const isHabitual = ! isTemporary && ! hasDailyChange && habitualMachineId !== ''
                    && card.dataset.habitualShiftId === card.closest('.schedule-cell')?.dataset.scheduleId;
                card.querySelector('.schedule-habitual-badge')?.classList.toggle('d-none', ! isHabitual);
                card.querySelector('.schedule-temporary-badge')?.classList.toggle('d-none', ! isTemporary);
                card.querySelector('.schedule-daily-change-badge')?.classList.toggle('d-none', ! hasDailyChange);
                card.querySelector('.schedule-habitual-form')?.classList.toggle('d-none', ! isTemporary && ! hasDailyChange);
            }

            function openPatientModal(cell) {
                if (cell.dataset.recordCount !== '0') {
                    return;
                }

                targetCell = cell;
                results.replaceChildren();
                searchError.textContent = '';
                searchInput.value = '';
                targetDescription.textContent = 'Fecha: ' + cell.dataset.date
                    + ' · Turno: ' + cell.dataset.scheduleId
                    + ' · Máquina: ' + cell.dataset.machineId;
                document.getElementById('schedule-attendance-mode').value = '';
                document.getElementById('schedule-dialyzer-use').value = '';
                modal.show();
                setTimeout(function () {
                    searchInput.focus();
                }, 200);
            }

            document.addEventListener('click', function (event) {
                const cell = event.target.closest('.schedule-cell');
                if (! cell || event.target.closest('.schedule-patient-card')) {
                    return;
                }

                openPatientModal(cell);
            });

            document.addEventListener('keydown', function (event) {
                const cell = event.target.closest('.schedule-cell');
                if (cell && (event.key === 'Enter' || event.key === ' ')) {
                    event.preventDefault();
                    openPatientModal(cell);
                }
            });

            searchForm.addEventListener('submit', async function (event) {
                event.preventDefault();
                const search = searchInput.value.trim();
                results.replaceChildren();
                searchError.textContent = '';

                if (search.length < 2) {
                    searchError.textContent = 'Ingrese al menos 2 caracteres.';
                    return;
                }

                const submitButton = searchForm.querySelector('button[type="submit"]');
                submitButton.disabled = true;

                try {
                    const response = await fetch(patientSearchUrl + '?search=' + encodeURIComponent(search), {
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin'
                    });
                    const data = await responseData(response);

                    if (! response.ok) {
                        throw new Error(data.message || 'No fue posible buscar pacientes.');
                    }

                    if (! data.patients.length) {
                        searchError.textContent = 'No se encontraron pacientes.';
                        return;
                    }

                    data.patients.forEach(function (patient) {
                        const row = document.createElement('div');
                        row.className = 'list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2';

                        const name = document.createElement('span');
                        name.textContent = patient.expedient_number + ' · '
                            + [patient.name, patient.last_name, patient.last_name_two].filter(Boolean).join(' ');

                        const actions = document.createElement('span');
                        actions.className = 'd-flex gap-2';
                        const habitualButton = document.createElement('button');
                        habitualButton.type = 'button';
                        habitualButton.className = 'btn btn-primary btn-sm';
                        habitualButton.textContent = 'Agregar habitual';
                        habitualButton.addEventListener('click', function () {
                            assignPatient(patient.id, habitualButton, 'habitual');
                        });
                        const temporaryButton = document.createElement('button');
                        temporaryButton.type = 'button';
                        temporaryButton.className = 'btn btn-outline-secondary btn-sm';
                        temporaryButton.textContent = 'Solo esta semana';
                        temporaryButton.addEventListener('click', function () {
                            assignPatient(patient.id, temporaryButton, 'temporary');
                        });

                        actions.append(habitualButton, temporaryButton);
                        row.append(name, actions);
                        results.appendChild(row);
                    });
                } catch (error) {
                    searchError.textContent = error.message;
                } finally {
                    submitButton.disabled = false;
                }
            });

            async function assignPatient(patientId, button, assignmentType) {
                if (! targetCell) {
                    return;
                }

                const attendanceMode = document.getElementById('schedule-attendance-mode').value;
                const dialyzerUse = document.getElementById('schedule-dialyzer-use').value;
                if (!attendanceMode || !dialyzerUse) {
                    searchError.textContent = 'Selecciona la modalidad de atención y el dializador.';
                    return;
                }

                button.disabled = true;
                searchError.textContent = '';

                try {
                    const response = await fetch(assignUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        },
                        body: JSON.stringify({
                            patient_id: patientId,
                            schedules_id: targetCell.dataset.scheduleId,
                            date: targetCell.dataset.date,
                            machine_id: targetCell.dataset.machineId,
                            assignment_type: assignmentType,
                            attendance_mode: attendanceMode,
                            dialyzer_use: dialyzerUse
                        })
                    });
                    const data = await responseData(response);

                    if (! response.ok) {
                        throw new Error(data.message || 'No fue posible agregar al paciente.');
                    }

                    targetCell.innerHTML = data.html;
                    refreshCell(targetCell);
                    adjustVascularCount(data.vascular_access, 1);
                    window.adjustScheduleVascularDayCount?.(targetCell.dataset.date, data.vascular_access, 1);
                    modal.hide();
                    showFeedback(data.message);
                } catch (error) {
                    searchError.textContent = error.message;
                    button.disabled = false;
                }
            }

            document.addEventListener('submit', async function (event) {
                const form = event.target.closest('.schedule-preferences-form');
                if (! form) return;

                event.preventDefault();
                const button = form.querySelector('button[type="submit"]');
                if (button.disabled) return;

                button.disabled = true;
                const card = form.closest('.schedule-patient-card');
                const errorMessage = form.querySelector('.schedule-preferences-error');
                errorMessage.textContent = '';
                try {
                    const response = await fetch(form.action, {
                        method: 'PATCH',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        },
                        body: JSON.stringify({
                            attendance_mode: form.elements.attendance_mode.value,
                            dialyzer_use: form.elements.dialyzer_use.value,
                            save_as_habitual: form.elements.save_as_habitual.checked
                        })
                    });
                    const data = await responseData(response);
                    if (! response.ok || ! data.html) {
                        throw new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'No fue posible guardar la cita.');
                    }

                    const template = document.createElement('template');
                    template.innerHTML = data.html.trim();
                    const updated = template.content.firstElementChild;
                    if (! updated?.matches('.schedule-patient-card') || updated.dataset.recordId !== card.dataset.recordId) {
                        throw new Error('No fue posible actualizar la tarjeta.');
                    }

                    updated.querySelector('details').open = true;
                    card.replaceWith(updated);
                    updated.querySelector('.schedule-preferences-form button[type="submit"]').focus({preventScroll: true});
                    showFeedback(data.message);
                } catch (error) {
                    errorMessage.textContent = error.message;
                } finally {
                    button.disabled = false;
                }
            });

            document.addEventListener('submit', async function (event) {
                const form = event.target.closest('.schedule-habitual-form');
                if (! form) {
                    return;
                }

                event.preventDefault();
                if (! confirm(form.dataset.confirm)) {
                    return;
                }

                const button = form.querySelector('button[type="submit"]');
                button.disabled = true;

                try {
                    const response = await fetch(form.action, {
                        method: 'PATCH',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        }
                    });
                    const data = await responseData(response);
                    if (! response.ok) {
                        throw new Error(data.message || 'No fue posible actualizar el horario habitual.');
                    }

                    data.records.forEach(function (record) {
                        const card = document.querySelector('[data-record-id="' + record.id + '"]');
                        if (! card) return;
                        card.dataset.habitualMachineId = String(record.habitual_machine_id);
                        card.dataset.habitualShiftId = card.closest('.schedule-cell').dataset.scheduleId;
                        card.dataset.temporary = '0';
                        updateCardScheduleState(card, card.closest('.schedule-cell').dataset.machineId);
                    });
                    showFeedback(data.message);
                } catch (error) {
                    button.disabled = false;
                    showFeedback(error.message, 'danger');
                }
            });

            document.addEventListener('submit', async function (event) {
                const form = event.target.closest('.schedule-delete-form');
                if (! form) {
                    return;
                }

                event.preventDefault();

                if (! confirm(form.dataset.confirm)) {
                    return;
                }

                const card = form.closest('.schedule-patient-card');
                const button = form.querySelector('button[type="submit"]');
                button.disabled = true;

                try {
                    const response = await fetch(form.action, {
                        method: 'DELETE',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        }
                    });
                    const data = await responseData(response);

                    if (! response.ok) {
                        throw new Error(data.message || 'No fue posible eliminar al paciente del horario.');
                    }

                    const cards = form.dataset.deleteType === 'permanent'
                        ? Array.from(document.querySelectorAll('.schedule-patient-card')).filter(function (item) {
                            return item.dataset.patientId === card.dataset.patientId;
                        })
                        : [card];
                    const affectedCells = new Set();

                    cards.forEach(function (item) {
                        const cell = item.closest('.schedule-cell');
                        if (cell) {
                            affectedCells.add(cell);
                            window.adjustScheduleVascularDayCount?.(
                                cell.dataset.date,
                                item.dataset.vascularAccess,
                                -1
                            );
                        }
                        adjustVascularCount(item.dataset.vascularAccess, -1);
                        item.remove();
                    });
                    affectedCells.forEach(refreshCell);
                    showFeedback(data.message);
                } catch (error) {
                    button.disabled = false;
                    showFeedback(error.message, 'danger');
                }
            });

            document.addEventListener('dragstart', function (event) {
                const card = event.target.closest('.schedule-patient-card');
                if (! card) {
                    return;
                }

                draggedCard = card;
                card.classList.add('is-dragging');
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', card.dataset.recordId);
            });

            document.addEventListener('dragend', function () {
                if (draggedCard) {
                    draggedCard.classList.remove('is-dragging');
                }
                draggedCard = null;
                document.querySelectorAll('.schedule-drop-target').forEach(function (cell) {
                    cell.classList.remove('schedule-drop-target');
                });
            });

            document.addEventListener('dragover', function (event) {
                const cell = event.target.closest('.schedule-cell');
                if (! cell || ! draggedCard) {
                    return;
                }

                const sourceCell = draggedCard.closest('.schedule-cell');
                if (sourceCell.dataset.date !== cell.dataset.date
                    || sourceCell.dataset.scheduleId !== cell.dataset.scheduleId) {
                    return;
                }

                event.preventDefault();
                event.dataTransfer.dropEffect = 'move';
                cell.classList.add('schedule-drop-target');
            });

            document.addEventListener('dragleave', function (event) {
                const cell = event.target.closest('.schedule-cell');
                if (cell && ! cell.contains(event.relatedTarget)) {
                    cell.classList.remove('schedule-drop-target');
                }
            });

            document.addEventListener('drop', async function (event) {
                const destinationCell = event.target.closest('.schedule-cell');
                const sourceCard = draggedCard;

                if (! destinationCell || ! sourceCard) {
                    return;
                }

                event.preventDefault();
                destinationCell.classList.remove('schedule-drop-target');
                const sourceCell = sourceCard.closest('.schedule-cell');

                if (sourceCell === destinationCell) {
                    return;
                }

                if (sourceCell.dataset.date !== destinationCell.dataset.date
                    || sourceCell.dataset.scheduleId !== destinationCell.dataset.scheduleId) {
                    showFeedback('Solo puede cambiar máquinas dentro del mismo día y turno.', 'danger');
                    return;
                }

                const destinationCards = Array.from(destinationCell.querySelectorAll('.schedule-patient-card'));
                if (destinationCards.length > 1) {
                    showFeedback('La máquina destino contiene registros duplicados y no puede intercambiarse automáticamente.', 'danger');
                    return;
                }

                const destinationCard = destinationCards[0] || null;
                if (destinationCard && ! confirm('La máquina está ocupada. ¿Desea intercambiar ambos pacientes?')) {
                    return;
                }

                try {
                    const response = await fetch(scheduleBaseUrl + '/' + sourceCard.dataset.recordId + '/move', {
                        method: 'PATCH',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        },
                        body: JSON.stringify({ machine_id: destinationCell.dataset.machineId })
                    });
                    const data = await responseData(response);

                    if (! response.ok) {
                        throw new Error(data.message || 'No fue posible cambiar la máquina.');
                    }

                    if (destinationCard) {
                        sourceCell.appendChild(destinationCard);
                        updateCardScheduleState(destinationCard, sourceCell.dataset.machineId);
                    }
                    destinationCell.appendChild(sourceCard);
                    updateCardScheduleState(sourceCard, destinationCell.dataset.machineId);
                    refreshCell(sourceCell);
                    refreshCell(destinationCell);
                    showFeedback(data.message);
                } catch (error) {
                    showFeedback(error.message, 'danger');
                }
            });
        });
    </script>
@endif
