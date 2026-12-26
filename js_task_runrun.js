/**
 * js_task_runrun.js — Controlador dos modais de Criação, Detalhes e Tempo de Tarefas
 */
(function () {
    'use strict';

    const rrState = {
        clients: [],
        projects: [],
        users: [],
        metaLoaded: false,
        createAssignees: new Set(),
        detailAssignees: new Set(),
        currentTaskId: null,
        currentTask: null,
        checklist: [],
        attachments: [],
        timerInterval: null,
        timerRunning: false,
        timerSeconds: 0,
        baseTrackedSeconds: 0,
        manualMode: 'add'
    };

    function esc(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function notifySuccess(msg) {
        if (window.Swal) {
            Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: msg, showConfirmButton: false, timer: 2500 });
        } else {
            alert(msg);
        }
    }

    function notifyError(msg) {
        if (window.Swal) {
            Swal.fire({ icon: 'error', title: 'Atenção', text: msg });
        } else {
            alert(msg);
        }
    }

    async function ensureMetaLoaded() {
        if (rrState.metaLoaded && rrState.projects.length) return;
        try {
            const res = await fetch('api_tasks.php?action=meta_clients_projects');
            const data = await res.json();
            if (data.success) {
                rrState.clients = data.clients || [];
                rrState.projects = data.projects || [];
            }
        } catch (e) {
            console.error('[js_task_runrun] Erro ao carregar clientes/projetos:', e);
        }

        // Aproveitar usuários do state global se disponível, ou buscar da API
        if (window.state && Array.isArray(window.state.users) && window.state.users.length) {
            rrState.users = window.state.users;
        } else {
            try {
                const resU = await fetch('api_users_clean.php');
                const dataU = await resU.json();
                if (Array.isArray(dataU)) rrState.users = dataU;
                else if (dataU && Array.isArray(dataU.users)) rrState.users = dataU.users;
                else if (dataU && Array.isArray(dataU.data)) rrState.users = dataU.data;
            } catch (e) {
                console.warn('[js_task_runrun] Falha ao carregar usuários:', e);
            }
        }

        rrState.metaLoaded = true;
    }

    function populateClientAndProjectSelects(mode, selectedClientId = '', selectedProjectId = '') {
        const clientSel = document.getElementById(mode === 'create' ? 'createTaskClient' : 'detailTaskClient');
        const projectSel = document.getElementById(mode === 'create' ? 'createTaskProject' : 'detailTaskProject');
        if (!projectSel) return;

        if (clientSel) {
            const curClient = selectedClientId || clientSel.value || '';
            clientSel.innerHTML = '<option value="">Sem cliente / Interno</option>' +
                rrState.clients.map(c => `<option value="${c.id}" ${String(c.id) === String(curClient) ? 'selected' : ''}>${esc(c.name)}</option>`).join('');
            if (selectedClientId) clientSel.value = String(selectedClientId);
        }

        const filterClientId = clientSel ? clientSel.value : '';
        const filteredProjects = filterClientId
            ? rrState.projects.filter(p => String(p.client_id) === String(filterClientId))
            : rrState.projects;

        projectSel.innerHTML = '<option value="">Selecione um projeto...</option>' +
            filteredProjects.map(p => `<option value="${p.id}" ${String(p.id) === String(selectedProjectId) ? 'selected' : ''}>${esc(p.name)}</option>`).join('');

        if (selectedProjectId) {
            projectSel.value = String(selectedProjectId);
        }
    }

    window.onRunrunClientChange = function (mode) {
        populateClientAndProjectSelects(mode);
        if (mode === 'detail') window.autoSaveRunrunTask();
    };

    function renderAssigneeList(mode, searchTerm = '') {
        const listEl = document.getElementById(mode === 'create' ? 'createAssigneesList' : 'detailAssigneesList');
        const badgesEl = document.getElementById(mode === 'create' ? 'createAssigneeBadges' : 'detailAssigneeBadges');
        const summaryEl = document.getElementById(mode === 'create' ? 'createAssigneesSummary' : 'detailAssigneesSummary');
        const countEl = document.getElementById(mode === 'create' ? 'createAssigneeCount' : 'detailAssigneeCount');
        const hiddenSel = document.getElementById(mode === 'create' ? 'createTaskAssignee' : 'detailTaskAssignee');
        const selectedSet = mode === 'create' ? rrState.createAssignees : rrState.detailAssignees;

        const term = (searchTerm || '').toLowerCase().trim();
        const filtered = rrState.users.filter(u => !term || (u.name || '').toLowerCase().includes(term) || (u.email || '').toLowerCase().includes(term));

        if (listEl) {
            if (!filtered.length) {
                listEl.innerHTML = '<div class="text-xs text-gray-400 text-center py-3">Nenhum colaborador encontrado</div>';
            } else {
                listEl.innerHTML = filtered.map(u => {
                    const checked = selectedSet.has(String(u.id));
                    return `
                        <label class="flex items-center gap-2.5 px-2.5 py-1.5 rounded-lg hover:bg-gray-50 cursor-pointer text-xs">
                            <input type="checkbox" value="${u.id}" ${checked ? 'checked' : ''}
                                onchange="window._toggleRunrunAssignee('${mode}', '${u.id}', this.checked)"
                                class="w-3.5 h-3.5 rounded text-blue-600 focus:ring-blue-500">
                            <span class="font-medium text-gray-800 truncate">${esc(u.name || u.email)}</span>
                        </label>
                    `;
                }).join('');
            }
        }

        const selectedUsers = rrState.users.filter(u => selectedSet.has(String(u.id)));
        if (countEl) countEl.textContent = selectedUsers.length ? `${selectedUsers.length} selecionado(s)` : '';
        if (summaryEl) {
            summaryEl.textContent = selectedUsers.length
                ? selectedUsers.map(u => (u.name || '').split(' ')[0]).join(', ')
                : 'Selecionar responsáveis...';
        }
        if (badgesEl) {
            badgesEl.innerHTML = selectedUsers.map(u => `
                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-medium bg-blue-50 text-blue-700 border border-blue-200">
                    ${esc((u.name || '').split(' ')[0])}
                    <button type="button" onclick="window._toggleRunrunAssignee('${mode}', '${u.id}', false)" class="hover:text-red-500">&times;</button>
                </span>
            `).join('');
        }
        if (hiddenSel) {
            hiddenSel.value = selectedUsers.length ? String(selectedUsers[0].id) : '';
        }
    }

    window._toggleRunrunAssignee = function (mode, userId, checked) {
        const set = mode === 'create' ? rrState.createAssignees : rrState.detailAssignees;
        if (checked) set.add(String(userId));
        else set.delete(String(userId));
        const searchEl = document.getElementById(mode === 'create' ? 'createAssigneeSearch' : 'detailAssigneeSearch');
        renderAssigneeList(mode, searchEl ? searchEl.value : '');
        if (mode === 'detail') window.autoSaveRunrunTask();
    };

    window.toggleAssigneeDropdown = function (mode, ev) {
        if (ev) ev.stopPropagation();
        const dd = document.getElementById(mode === 'create' ? 'createAssigneesDropdown' : 'detailAssigneesDropdown');
        if (!dd) return;
        dd.classList.toggle('hidden');
        const searchEl = document.getElementById(mode === 'create' ? 'createAssigneeSearch' : 'detailAssigneeSearch');
        if (searchEl && !searchEl.dataset.bound) {
            searchEl.dataset.bound = '1';
            searchEl.addEventListener('input', () => renderAssigneeList(mode, searchEl.value));
        }
        renderAssigneeList(mode, searchEl ? searchEl.value : '');
    };

    window.closeAssigneeDropdown = function (mode) {
        const dd = document.getElementById(mode === 'create' ? 'createAssigneesDropdown' : 'detailAssigneesDropdown');
        if (dd) dd.classList.add('hidden');
    };

    window.toggleSelectAllTeam = function (mode) {
        const set = mode === 'create' ? rrState.createAssignees : rrState.detailAssignees;
        if (set.size === rrState.users.length) {
            set.clear();
        } else {
            rrState.users.forEach(u => set.add(String(u.id)));
        }
        renderAssigneeList(mode);
        if (mode === 'detail') window.autoSaveRunrunTask();
    };

    window.clearAssignees = function (mode, ev) {
        if (ev) ev.stopPropagation();
        const set = mode === 'create' ? rrState.createAssignees : rrState.detailAssignees;
        set.clear();
        renderAssigneeList(mode);
        if (mode === 'detail') window.autoSaveRunrunTask();
    };

    window.setAllocMode = function (mode) {
        const btnUser = document.getElementById('btnAllocUser');
        const btnTeam = document.getElementById('btnAllocTeam');
        if (btnUser && btnTeam) {
            btnUser.classList.toggle('bg-blue-600', mode === 'user');
            btnUser.classList.toggle('text-white', mode === 'user');
        }
    };

    // =========================================================
    // 1. MODAL CRIAR NOVA TAREFA
    // =========================================================
    window.openRunrunCreateModal = async function (options = {}) {
        await ensureMetaLoaded();

        const modal = document.getElementById('runrunCreateModal');
        if (!modal) {
            notifyError('Modal de criação de tarefa não encontrado na página.');
            return;
        }

        const form = document.getElementById('runrunCreateForm');
        if (form) form.reset();

        const editor = document.getElementById('createTaskEditor');
        if (editor) editor.innerHTML = '';

        rrState.createAssignees.clear();
        window.setCreatePriority('medium', 'text-yellow-500', 'Média');

        let preClientId = options.client_id || '';
        const preProjectId = options.project_id || '';
        if (preProjectId && !preClientId) {
            const foundP = rrState.projects.find(p => String(p.id) === String(preProjectId));
            if (foundP && foundP.client_id) preClientId = foundP.client_id;
        }

        populateClientAndProjectSelects('create', preClientId, preProjectId);
        renderAssigneeList('create');

        const statusEl = document.getElementById('createTaskStatus');
        if (statusEl && options.status) statusEl.value = options.status;

        modal.classList.remove('hidden');
        modal.classList.add('flex');

        setTimeout(() => {
            const titleEl = document.getElementById('createTaskTitle');
            if (titleEl) titleEl.focus();
        }, 80);
    };

    window.closeRunrunCreateModal = function () {
        const modal = document.getElementById('runrunCreateModal');
        if (!modal) return;
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        window.closeAssigneeDropdown('create');
    };

    window.toggleCreatePriorityMenu = function () {
        const menu = document.getElementById('menuCreatePriority');
        if (menu) menu.classList.toggle('hidden');
    };

    window.setCreatePriority = function (val, colorClass, label) {
        const input = document.getElementById('createTaskPriority');
        const btn = document.getElementById('btnCreatePriorityFlag');
        const menu = document.getElementById('menuCreatePriority');
        if (input) input.value = val;
        if (btn) {
            btn.className = `p-2 rounded-lg hover:bg-gray-100 transition ${colorClass}`;
            btn.title = `Prioridade: ${label}`;
        }
        if (menu) menu.classList.add('hidden');
    };

    window.submitRunrunCreateTask = async function (e, createAnother = false) {
        if (e && e.preventDefault) e.preventDefault();

        const titleEl = document.getElementById('createTaskTitle');
        const title = titleEl ? titleEl.value.trim() : '';
        if (!title) {
            notifyError('Informe o título da tarefa.');
            if (titleEl) titleEl.focus();
            return;
        }

        const editor = document.getElementById('createTaskEditor');
        const payload = {
            title,
            project_id: document.getElementById('createTaskProject')?.value || null,
            status: document.getElementById('createTaskStatus')?.value || 'not_started',
            priority: document.getElementById('createTaskPriority')?.value || 'medium',
            task_type: document.getElementById('createTaskType')?.value || 'Ajustes no site',
            assigned_users: Array.from(rrState.createAssignees).map(Number),
            assigned_to: rrState.createAssignees.size ? Number(Array.from(rrState.createAssignees)[0]) : null,
            desired_start: document.getElementById('createTaskDesiredStart')?.value || null,
            desired_due: document.getElementById('createTaskDesiredDue')?.value || null,
            due_date: document.getElementById('createTaskDesiredDue')?.value || null,
            estimated_hours: parseFloat(document.getElementById('createTaskEstimatedHours')?.value || 0) || 0,
            tags: document.getElementById('createTaskTags')?.value || '',
            description: editor ? editor.innerHTML : ''
        };

        try {
            const res = await fetch('api_tasks.php?action=create', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();

            if (!data.success) {
                notifyError(data.message || 'Não foi possível criar a tarefa.');
                return;
            }

            notifySuccess('Tarefa criada com sucesso!');

            if (typeof window.loadTasks === 'function') {
                window.loadTasks();
            } else if (typeof window.fetchTasks === 'function') {
                window.fetchTasks();
            }

            if (createAnother) {
                if (titleEl) { titleEl.value = ''; titleEl.focus(); }
                if (editor) editor.innerHTML = '';
            } else {
                window.closeRunrunCreateModal();
            }
        } catch (err) {
            console.error('[js_task_runrun] Erro ao criar tarefa:', err);
            notifyError('Erro de conexão ao criar tarefa.');
        }
    };

    // =========================================================
    // 2. MODAL DETALHES / EDIÇÃO DA TAREFA
    // =========================================================
    window.openRunrunDetailModal = async function (taskId) {
        await ensureMetaLoaded();
        rrState.currentTaskId = taskId;

        const modal = document.getElementById('runrunDetailModal');
        if (!modal) return;

        try {
            const res = await fetch(`api_tasks.php?action=get&id=${encodeURIComponent(taskId)}`);
            const data = await res.json();
            if (!data.success || !data.task) {
                notifyError(data.message || 'Tarefa não encontrada.');
                return;
            }

            const t = data.task;
            rrState.currentTask = t;

            const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.value = v ?? ''; };
            const setText = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v ?? ''; };

            setVal('detailTaskId', t.id);
            setVal('detailTaskTitle', t.title);
            setVal('detailTaskStatus', t.status || 'not_started');
            setVal('detailTaskType', t.task_type || 'Ajustes no site');
            setVal('detailTaskDesiredStart', t.desired_start || t.start_date || '');
            setVal('detailTaskDesiredDue', t.desired_due || t.due_date || '');
            setVal('detailTaskEstimatedHours', t.estimated_hours || '');
            setVal('detailTaskHourlyRate', t.hourly_rate || '');
            setText('detailTaskCreatedAt', t.created_at || '-');
            setText('detailTaskUpdatedAt', t.updated_at || '-');
            setText('detailTaskCreatedBy', t.created_by_name || 'Sistema');

            const billableEl = document.getElementById('detailTaskBillable');
            if (billableEl) billableEl.checked = !!Number(t.is_billable);

            const editor = document.getElementById('detailTaskEditor');
            if (editor) editor.innerHTML = t.description || '';

            const prioColors = { low: 'text-green-500', medium: 'text-yellow-500', high: 'text-orange-500', urgent: 'text-red-500' };
            window.setDetailPriority(t.priority || 'medium', prioColors[t.priority || 'medium'] || 'text-yellow-500', true);

            let clientId = '';
            if (t.project_id) {
                const p = rrState.projects.find(pr => String(pr.id) === String(t.project_id));
                if (p) clientId = p.client_id || '';
            }
            populateClientAndProjectSelects('detail', clientId, t.project_id || '');

            rrState.detailAssignees.clear();
            if (Array.isArray(t.assigned_users_list)) {
                t.assigned_users_list.forEach(uid => rrState.detailAssignees.add(String(uid)));
            } else if (t.assigned_to) {
                rrState.detailAssignees.add(String(t.assigned_to));
            }
            renderAssigneeList('detail');

            rrState.baseTrackedSeconds = Number(t.time_tracked || 0);
            rrState.timerSeconds = rrState.baseTrackedSeconds;
            updateTimerDisplay();

            try {
                rrState.checklist = t.checklist ? (typeof t.checklist === 'string' ? JSON.parse(t.checklist) : t.checklist) : [];
            } catch { rrState.checklist = []; }
            renderChecklist();

            try {
                rrState.attachments = t.attachments ? (typeof t.attachments === 'string' ? JSON.parse(t.attachments) : t.attachments) : [];
            } catch { rrState.attachments = []; }
            renderAttachments();

            loadComments(taskId);
            loadSubtasks(taskId);
            window.switchRunrunTab('description');

            modal.classList.remove('hidden');
            modal.classList.add('flex');
        } catch (err) {
            console.error('[js_task_runrun] Erro ao abrir detalhes:', err);
            notifyError('Erro ao carregar detalhes da tarefa.');
        }
    };

    window.closeRunrunDetailModal = function () {
        const modal = document.getElementById('runrunDetailModal');
        if (modal) {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }
        if (rrState.timerRunning) window.toggleRunrunTimer();
        window.closeAssigneeDropdown('detail');
    };

    window.autoSaveRunrunTask = async function () {
        const id = document.getElementById('detailTaskId')?.value;
        if (!id) return;

        const indicator = document.getElementById('saveStatusIndicator');
        if (indicator) indicator.textContent = 'Salvando...';

        const editor = document.getElementById('detailTaskEditor');
        const payload = {
            id: Number(id),
            title: document.getElementById('detailTaskTitle')?.value || '',
            project_id: document.getElementById('detailTaskProject')?.value || null,
            status: document.getElementById('detailTaskStatus')?.value || 'not_started',
            priority: rrState.currentTask?.priority || 'medium',
            task_type: document.getElementById('detailTaskType')?.value || 'Ajustes no site',
            assigned_users: Array.from(rrState.detailAssignees).map(Number),
            assigned_to: rrState.detailAssignees.size ? Number(Array.from(rrState.detailAssignees)[0]) : null,
            desired_start: document.getElementById('detailTaskDesiredStart')?.value || null,
            desired_due: document.getElementById('detailTaskDesiredDue')?.value || null,
            due_date: document.getElementById('detailTaskDesiredDue')?.value || null,
            estimated_hours: parseFloat(document.getElementById('detailTaskEstimatedHours')?.value || 0) || 0,
            hourly_rate: parseFloat(document.getElementById('detailTaskHourlyRate')?.value || 0) || 0,
            is_billable: document.getElementById('detailTaskBillable')?.checked ? 1 : 0,
            description: editor ? editor.innerHTML : '',
            checklist: rrState.checklist,
            attachments: rrState.attachments
        };

        try {
            const res = await fetch('api_tasks.php?action=update', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (indicator) indicator.textContent = data.success ? 'Salvo' : 'Erro ao salvar';
            if (data.success && typeof window.loadTasks === 'function') window.loadTasks();
        } catch (e) {
            if (indicator) indicator.textContent = 'Erro de conexão';
        }
    };

    window.toggleDetailPriorityMenu = function () {
        const menu = document.getElementById('menuDetailPriority');
        if (menu) menu.classList.toggle('hidden');
    };

    window.setDetailPriority = function (val, colorClass, skipSave = false) {
        if (rrState.currentTask) rrState.currentTask.priority = val;
        const btn = document.getElementById('btnDetailPriorityFlag');
        const menu = document.getElementById('menuDetailPriority');
        if (btn) btn.className = `p-2 rounded-lg hover:bg-gray-100 transition ${colorClass}`;
        if (menu) menu.classList.add('hidden');
        if (!skipSave) window.autoSaveRunrunTask();
    };

    window.toggleRunrunCompleteTask = async function () {
        const statusEl = document.getElementById('detailTaskStatus');
        if (!statusEl) return;
        statusEl.value = statusEl.value === 'completed' ? 'not_started' : 'completed';
        await window.autoSaveRunrunTask();
        notifySuccess(statusEl.value === 'completed' ? 'Tarefa concluída!' : 'Tarefa reaberta.');
    };

    window.deleteRunrunTaskFromModal = async function () {
        const id = document.getElementById('detailTaskId')?.value;
        if (!id) return;
        if (window.Swal) {
            const r = await Swal.fire({
                title: 'Excluir tarefa?',
                text: 'Esta ação não pode ser desfeita.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sim, excluir',
                cancelButtonText: 'Cancelar'
            });
            if (!r.isConfirmed) return;
        } else if (!confirm('Excluir esta tarefa?')) return;

        const res = await fetch('api_tasks.php?action=delete', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: Number(id) })
        });
        const data = await res.json();
        if (data.success) {
            notifySuccess('Tarefa excluída.');
            window.closeRunrunDetailModal();
            if (typeof window.loadTasks === 'function') window.loadTasks();
        } else {
            notifyError(data.message || 'Erro ao excluir.');
        }
    };

    window.shareRunrunTask = function () {
        const url = `${location.origin}${location.pathname}?task=${rrState.currentTaskId}`;
        if (navigator.clipboard) navigator.clipboard.writeText(url);
        notifySuccess('Link da tarefa copiado!');
    };

    // =========================================================
    // 3. TABS, CHECKLIST, SUBTAREFAS, COMENTÁRIOS, ANEXOS, TEMPO
    // =========================================================
    window.switchRunrunTab = function (tabName) {
        ['description', 'requirements', 'subtasks', 'comments', 'attachments'].forEach(t => {
            const panel = document.getElementById(`runrunTab-${t}`);
            if (panel) panel.classList.toggle('hidden', t !== tabName);
        });
    };

    function renderChecklist() {
        const container = document.getElementById('runrunChecklistContainer');
        const badge = document.getElementById('badgeReqCount');
        const bar = document.getElementById('reqProgressBar');
        const pctEl = document.getElementById('reqProgressPercent');
        if (badge) badge.textContent = rrState.checklist.length;
        const done = rrState.checklist.filter(i => i.done).length;
        const pct = rrState.checklist.length ? Math.round((done / rrState.checklist.length) * 100) : 0;
        if (bar) bar.style.width = `${pct}%`;
        if (pctEl) pctEl.textContent = `${pct}%`;
        if (!container) return;
        container.innerHTML = rrState.checklist.map((item, idx) => `
            <div class="flex items-center justify-between gap-2 p-2 rounded-lg bg-gray-50 border border-gray-200">
                <label class="flex items-center gap-2 text-xs cursor-pointer flex-1">
                    <input type="checkbox" ${item.done ? 'checked' : ''} onchange="window._toggleChecklist(${idx}, this.checked)">
                    <span class="${item.done ? 'line-through opacity-60' : ''}">${esc(item.text)}</span>
                </label>
                <button type="button" onclick="window._removeChecklist(${idx})" class="text-red-400 hover:text-red-500 text-xs">&times;</button>
            </div>
        `).join('');
    }

    window.addRunrunChecklistItem = function () {
        const input = document.getElementById('newChecklistInput');
        const val = input ? input.value.trim() : '';
        if (!val) return;
        rrState.checklist.push({ text: val, done: false });
        input.value = '';
        renderChecklist();
        window.autoSaveRunrunTask();
    };
    window._toggleChecklist = function (idx, done) {
        if (rrState.checklist[idx]) rrState.checklist[idx].done = done;
        renderChecklist();
        window.autoSaveRunrunTask();
    };
    window._removeChecklist = function (idx) {
        rrState.checklist.splice(idx, 1);
        renderChecklist();
        window.autoSaveRunrunTask();
    };

    async function loadSubtasks(taskId) {
        const list = document.getElementById('runrunSubtasksList');
        const badge = document.getElementById('badgeSubtasksCount');
        if (!list) return;
        try {
            const res = await fetch(`api_tasks.php?action=get_subtasks&task_id=${taskId}`);
            const data = await res.json();
            const items = data.subtasks || [];
            if (badge) badge.textContent = items.length;
            list.innerHTML = items.map(s => `
                <div class="flex items-center justify-between p-2 rounded-lg bg-gray-50 border border-gray-200 text-xs">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" ${Number(s.is_completed) ? 'checked' : ''} onchange="window._toggleSubtask(${s.id})">
                        <span class="${Number(s.is_completed) ? 'line-through opacity-60' : ''}">${esc(s.title)}</span>
                    </label>
                </div>
            `).join('');
        } catch (e) {}
    }

    window.addRunrunSubtask = async function () {
        const input = document.getElementById('newSubtaskTitleInput');
        const title = input ? input.value.trim() : '';
        if (!title || !rrState.currentTaskId) return;
        await fetch('api_tasks.php?action=add_subtask', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ task_id: rrState.currentTaskId, title })
        });
        input.value = '';
        loadSubtasks(rrState.currentTaskId);
    };

    window._toggleSubtask = async function (subId) {
        await fetch('api_tasks.php?action=toggle_subtask', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id: subId })
        });
        loadSubtasks(rrState.currentTaskId);
    };

    async function loadComments(taskId) {
        const list = document.getElementById('runrunCommentsList');
        const badge = document.getElementById('badgeCommentsCount');
        if (!list) return;
        try {
            const res = await fetch(`api_tasks.php?action=get_comments&task_id=${taskId}`);
            const data = await res.json();
            const items = data.comments || [];
            if (badge) badge.textContent = items.length;
            list.innerHTML = items.map(c => `
                <div class="p-3 rounded-xl bg-gray-50 border border-gray-200 text-xs space-y-1">
                    <div class="flex justify-between items-center">
                        <strong class="text-gray-800">${esc(c.user_name || 'Usuário')}</strong>
                        <span class="text-gray-400 text-[10px]">${esc(c.created_at || '')}</span>
                    </div>
                    <div class="text-gray-700 whitespace-pre-wrap">${esc(c.comment || '')}</div>
                </div>
            `).join('');
        } catch (e) {}
    }

    window.sendRunrunComment = async function () {
        const input = document.getElementById('runrunNewCommentText');
        const comment = input ? input.value.trim() : '';
        if (!comment || !rrState.currentTaskId) return;
        await fetch('api_tasks.php?action=add_comment', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ task_id: rrState.currentTaskId, comment })
        });
        input.value = '';
        loadComments(rrState.currentTaskId);
    };

    window.insertEmojiToComment = function (emoji) {
        const input = document.getElementById('runrunNewCommentText');
        if (input) { input.value += emoji; input.focus(); }
    };

    window.triggerCommentAttachment = function () {
        const f = document.getElementById('runrunFileInput');
        if (f) f.click();
    };

    function renderAttachments() {
        const list = document.getElementById('runrunAttachmentsList');
        const badge = document.getElementById('badgeAttachmentsCount');
        if (badge) badge.textContent = rrState.attachments.length;
        if (!list) return;
        list.innerHTML = rrState.attachments.map((a, idx) => `
            <div class="flex items-center justify-between p-2 rounded-lg bg-gray-50 border border-gray-200 text-xs">
                <a href="${esc(a.url)}" target="_blank" class="text-blue-600 hover:underline truncate">${esc(a.name)}</a>
                <button type="button" onclick="window._removeRunrunAttachment(${idx})" class="text-red-400">&times;</button>
            </div>
        `).join('');
    }

    window.handleRunrunFileUpload = async function (files) {
        for (const file of files) {
            const fd = new FormData();
            fd.append('file', file);
            try {
                const res = await fetch('api_upload.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (data.success) {
                    rrState.attachments.push({ name: data.name, url: data.url });
                }
            } catch (e) {}
        }
        renderAttachments();
        window.autoSaveRunrunTask();
    };

    window._removeRunrunAttachment = function (idx) {
        rrState.attachments.splice(idx, 1);
        renderAttachments();
        window.autoSaveRunrunTask();
    };

    window.insertChecklistToEditor = function (editorId) {
        const el = document.getElementById(editorId);
        if (!el) return;
        el.focus();
        document.execCommand('insertHTML', false, '<ul><li>[ ] Item</li></ul>');
    };

    window.insertLinkToEditor = function () {
        const url = prompt('URL do link:');
        if (url) document.execCommand('createLink', false, url);
    };

    window.aiEnhanceTaskDescription = function () {
        notifyError('Melhore a descrição manualmente ou utilize o Copiloto SINTETICA.');
    };

    // Timer & Tempo Manual
    function updateTimerDisplay() {
        const el = document.getElementById('runrunTimerDisplay');
        if (!el) return;
        const s = rrState.timerSeconds;
        const h = String(Math.floor(s / 3600)).padStart(2, '0');
        const m = String(Math.floor((s % 3600) / 60)).padStart(2, '0');
        const sec = String(s % 60).padStart(2, '0');
        el.textContent = `${h}:${m}:${sec}`;
    }

    window.toggleRunrunTimer = async function () {
        const icon = document.getElementById('iconRunrunTimer');
        if (rrState.timerRunning) {
            clearInterval(rrState.timerInterval);
            rrState.timerRunning = false;
            if (icon) icon.className = 'fas fa-play';
            if (rrState.currentTaskId) {
                await fetch('api_tasks.php?action=update_time', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: rrState.currentTaskId, time_tracked: rrState.timerSeconds })
                });
            }
        } else {
            rrState.timerRunning = true;
            if (icon) icon.className = 'fas fa-pause';
            rrState.timerInterval = setInterval(() => {
                rrState.timerSeconds++;
                updateTimerDisplay();
            }, 1000);
        }
    };

    window.openRunrunManualTimeModal = function () {
        const modal = document.getElementById('runrunManualTimeModal');
        if (modal) { modal.classList.remove('hidden'); modal.classList.add('flex'); }
    };
    window.closeRunrunManualTimeModal = function () {
        const modal = document.getElementById('runrunManualTimeModal');
        if (modal) { modal.classList.add('hidden'); modal.classList.remove('flex'); }
    };
    window.setRunrunManualMode = function (mode) {
        rrState.manualMode = mode;
        const input = document.getElementById('manualTimeMode');
        if (input) input.value = mode;
    };
    window.quickAddManualTime = function (mins) {
        const hEl = document.getElementById('inputManualHours');
        const mEl = document.getElementById('inputManualMinutes');
        const total = (parseInt(hEl?.value || 0) * 60) + parseInt(mEl?.value || 0) + mins;
        if (hEl) hEl.value = Math.floor(total / 60);
        if (mEl) mEl.value = total % 60;
    };
    window.resetManualTimeInputs = function () {
        const hEl = document.getElementById('inputManualHours');
        const mEl = document.getElementById('inputManualMinutes');
        if (hEl) hEl.value = 0;
        if (mEl) mEl.value = 0;
    };
    window.submitRunrunManualTime = async function (e) {
        if (e && e.preventDefault) e.preventDefault();
        const hrs = parseInt(document.getElementById('inputManualHours')?.value || 0);
        const mins = parseInt(document.getElementById('inputManualMinutes')?.value || 0);
        const addSec = (hrs * 3600) + (mins * 60);
        rrState.timerSeconds = rrState.manualMode === 'set' ? addSec : rrState.timerSeconds + addSec;
        updateTimerDisplay();
        if (rrState.currentTaskId) {
            await fetch('api_tasks.php?action=update_time', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ id: rrState.currentTaskId, time_tracked: rrState.timerSeconds })
            });
        }
        window.closeRunrunManualTimeModal();
        notifySuccess('Tempo atualizado!');
    };
    window.onRunrunHourlyRateChange = function () {
        window.autoSaveRunrunTask();
    };
})();
