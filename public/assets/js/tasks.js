// Inline editing for project tasks: each field saves on change and updates status badges.
(function () {
	const head = document.querySelector('[data-project]');
	if (!head) return;
	const projectId = head.dataset.project;
	const csrf = head.dataset.csrf;
	const phaseClasses = ['pre_install', 'installation', 'closeout', 'complete', 'cancelled'];

	async function save(row, field, value) {
		const body = new URLSearchParams({ _csrf: csrf, field, value });
		row.classList.add('is-saving');
		try {
			const res = await fetch('/projects/' + projectId + '/tasks/' + row.dataset.id, {
				method: 'POST', body, headers: { 'Accept': 'application/json' }, credentials: 'same-origin',
			});
			const data = await res.json().catch(() => ({ ok: false, error: 'Server error' }));
			if (!data.ok) throw new Error(data.error || 'Save failed');
			applyStatus(data);
			flashRow(row, 'saved');
			return data;
		} catch (err) {
			flashRow(row, 'error');
			alert('Not saved: ' + err.message);
			throw err;
		} finally {
			row.classList.remove('is-saving');
		}
	}

	function flashRow(row, cls) {
		row.classList.add('is-' + cls);
		setTimeout(() => row.classList.remove('is-' + cls), 1200);
	}

	function applyStatus(d) {
		Object.entries(d.resolved || {}).forEach(([id, ok]) => {
			const r = document.querySelector('.trow[data-id="' + id + '"]');
			if (r) r.classList.toggle('is-resolved', !!ok);
		});
		// Phase headers: resolved count, and the checkmark once every step is resolved.
		document.querySelectorAll('.phase-block').forEach((block) => {
			const steps = block.querySelectorAll('.trow-task');
			const done = block.querySelectorAll('.trow-task.is-resolved').length;
			const count = block.querySelector('.phase-done');
			if (count) count.textContent = done;
			block.querySelectorAll('.phase-check, .thead-check').forEach((c) => { c.hidden = !(steps.length && done === steps.length); });
		});
		const badge = document.getElementById('phase-badge');
		if (badge && d.phase) {
			phaseClasses.forEach((c) => badge.classList.remove('phase-' + c));
			badge.classList.add('phase-' + d.phase);
			badge.textContent = d.phase_label;
		}
		const clear = document.getElementById('clear-badge');
		if (clear) clear.hidden = !(d.phase === 'pre_install' && d.clear_to_install);
		if (Array.isArray(d.notices)) renderNotices(d.notices);
		if (d.overdue) renderOverdue(d.overdue);
		const days = document.getElementById('days-badge');
		if (days && d.days !== null && d.days !== undefined) {
			days.hidden = false;
			document.getElementById('days-num').textContent = d.days;
		}
	}

	// Customer updates: the card, its hidden ids (what Customer notified clears) and the header chip.
	function renderNotices(list) {
		const card = document.getElementById('customer-updates');
		const ul = card && card.querySelector('[data-notify-list]');
		if (!ul) return;
		ul.replaceChildren(...list.map((n) => {
			const li = document.createElement('li');
			if (n.mine) li.className = 'is-mine';
			const id = document.createElement('input');
			id.type = 'hidden';
			id.name = 'ids[]';
			id.value = n.id;
			const text = document.createElement('span');
			text.className = 'notify-text';
			text.textContent = n.text;
			li.append(id, text);
			if (n.owner) {
				const who = document.createElement('span');
				who.className = 'notify-owner';
				who.title = 'Assigned to';
				who.textContent = n.owner;
				li.append(who);
			}
			return li;
		}));
		card.hidden = list.length === 0;
		const badge = document.getElementById('notify-badge');
		if (badge) {
			badge.hidden = list.length === 0;
			document.getElementById('notify-count').textContent = list.length;
		}
	}

	// Overdue card (overdue tasks, missed targets) and its two header chips.
	function renderOverdue(o) {
		const card = document.getElementById('overdue');
		if (!card) return;
		['todos', 'missed'].forEach((kind) => {
			const list = Array.isArray(o[kind]) ? o[kind] : [];
			const ul = card.querySelector('[data-overdue-list="' + kind + '"]');
			ul.replaceChildren(...list.map((n) => {
				const li = document.createElement('li');
				if (n.mine) li.className = 'is-mine';
				const item = document.createElement('span');
				item.className = 'overdue-item';
				const a = document.createElement('a');
				a.className = 'notify-text';
				a.href = n.href;
				a.textContent = n.text;
				const when = document.createElement('span');
				when.className = 'overdue-when' + (n.late ? ' is-late' : '');
				when.textContent = n.when;
				item.append(a, when);
				li.append(item);
				if (n.owner) {
					const who = document.createElement('span');
					who.className = 'notify-owner';
					who.title = 'Assigned to ' + n.owner_name;
					who.textContent = n.owner;
					li.append(who);
				}
				return li;
			}));
			card.querySelector('[data-overdue-group="' + kind + '"]').hidden = list.length === 0;
			document.querySelectorAll('[data-overdue-count="' + kind + '"]').forEach((c) => { c.textContent = list.length; });
		});
		const todos = (o.todos || []).length;
		const missed = (o.missed || []).length;
		card.hidden = todos + missed === 0;
		card.classList.toggle('is-late', !!o.late || todos > 0);
		const todoBadge = document.getElementById('overdue-todo-badge');
		if (todoBadge) todoBadge.hidden = todos === 0;
		const missedBadge = document.getElementById('missed-badge');
		if (missedBadge) {
			missedBadge.hidden = missed === 0;
			missedBadge.classList.toggle('chip-red', !!o.late);
			missedBadge.classList.toggle('chip-orange', !o.late);
		}
	}

	// Target date highlight: past due with no done date (cream), 30+ days past due (red).
	function localToday() {
		const d = new Date();
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
	}
	function markOverdue(row) {
		const target = row.querySelector('[data-field="target_date"]');
		if (!target) return;
		const done = row.querySelector('[data-field="done_date"]');
		const needed = row.querySelector('[data-field="needed"]') || { value: (row.querySelector('.needed-cell') || {}).dataset?.needed ?? '' };
		let cls = '';
		const today = localToday();
		if (target.value && target.value < today && !(done && done.value)
			&& !(needed && needed.value === '0') && !row.classList.contains('parent-na')) {
			const days = Math.round((Date.parse(today) - Date.parse(target.value)) / 86400000);
			cls = days >= 30 ? 'is-overdue-30' : 'is-overdue';
		}
		if (!cls && target.value) cls = 'has-target';
		target.classList.remove('is-overdue', 'is-overdue-30', 'has-target');
		if (cls) target.classList.add(cls);
		target.title = cls && cls !== 'has-target' ? 'Past target date' + (cls === 'is-overdue-30' ? ' by 30+ days' : '') : '';
	}

	// Typing a year into a date field fires change at every digit (0002, 0020, 0202, 2026), so a
	// year before 1900 means the person is still typing: wait, and put the saved date back if they
	// leave the field like that.
	const partialYear = (el) => el.type === 'date' && el.value !== '' && Number(el.value.slice(0, 4)) < 1900;

	document.querySelectorAll('.trow[data-id]').forEach((row) => {
		row.querySelectorAll('[data-field]').forEach((el) => {
			el.dataset.saved = el.value;
			if (el.type === 'date') {
				el.addEventListener('blur', () => {
					if (!partialYear(el)) return;
					el.value = el.dataset.saved;
					el.closest('.date-wrap')?.classList.toggle('has-date', !!el.value);
					flashRow(row, 'error');
					alert('Not saved: the year needs four digits, like 2026.');
				});
			}
			el.addEventListener('change', async () => {
				const field = el.dataset.field;
				if (partialYear(el) || (el.type === 'date' && el.value === el.dataset.saved)) return;
				try {
					await save(row, field, el.value);
					el.dataset.saved = el.value;
					if (field === 'needed') {
						row.classList.toggle('is-na', el.value === '0');
						if (row.classList.contains('trow-task')) {
							row.closest('.task').querySelectorAll('.trow-sub').forEach((s) => { s.classList.toggle('parent-na', el.value === '0'); markOverdue(s); });
						}
					}
					if (['needed', 'target_date', 'done_date'].includes(field)) markOverdue(row);
				} catch (e) { /* alert already shown */ }
			});
		});
	});

	// Menu actions
	document.addEventListener('click', async (e) => {
		const btn = e.target.closest('[data-action]');
		if (!btn) return;
		const row = btn.closest('.trow');
		btn.closest('details')?.removeAttribute('open');
		if (btn.dataset.action === 'rename') {
			const name = prompt('Rename to:', btn.dataset.name);
			if (name && name.trim() && name !== btn.dataset.name) {
				await save(row, 'name', name.trim());
				location.reload();
			}
		}
		if (btn.dataset.action === 'set-needed') {
			await save(row, 'needed', btn.dataset.value);
			location.reload();
		}
		if (btn.dataset.action === 'add-sub') {
			const name = prompt('New sub-task name:');
			if (name && name.trim()) {
				const f = document.getElementById('add-sub-form');
				f.elements['parent_id'].value = btn.dataset.parent;
				f.elements['name'].value = name.trim();
				f.submit();
			}
		}
	});


	// Sub-tasks under a "No" task look disabled
	document.querySelectorAll('.task').forEach((t) => {
		const sel = t.querySelector('.trow-task [data-field="needed"]') || { value: (t.querySelector('.trow-task .needed-cell') || {}).dataset?.needed ?? '' };
		if (sel && sel.value === '0') t.querySelectorAll('.trow-sub').forEach((s) => s.classList.add('parent-na'));
	});

	document.querySelectorAll('.trow[data-id]').forEach(markOverdue);

	// Collapsible phases. Until someone opens or closes a phase on this project, phones start with
	// only the current phase open and desktop with every phase open; either way a phase whose
	// steps were all resolved when the page loaded starts closed. Once they click a phase bar (or
	// Expand all / Collapse all) the open phases are saved to their account for this project and
	// win over the defaults on every browser and device they sign in on. A #task-123 link always
	// opens its phase without changing what is saved.
	const tasksWrap = document.getElementById('tasks');
	const phone = window.matchMedia('(max-width: 760px)');
	const blocks = [...document.querySelectorAll('.phase-block')];
	const current = 'phase-' + (tasksWrap?.dataset.currentPhase || '');
	const complete = blocks
		.filter((b) => { const c = b.querySelector('.phase-check'); return c && !c.hidden; })
		.map((b) => b.id);
	const desktopOpen = blocks.map((b) => b.id).filter((id) => !complete.includes(id));
	// On phones, the current phase, or the next unfinished one when it is already complete
	// (e.g. Pre-Install fully resolved while waiting for the install to start).
	const order = blocks.map((b) => b.id);
	const phoneFirst = order.slice(Math.max(0, order.indexOf(current))).find((id) => !complete.includes(id)) || current;
	// The saved choice from the server: phase keys, possibly none; absent when nothing is saved yet.
	let saved = tasksWrap && tasksWrap.dataset.openPhases !== undefined
		? tasksWrap.dataset.openPhases.split(',').filter(Boolean).map((k) => 'phase-' + k)
		: null;
	const readOpen = () => saved || (phone.matches ? [phoneFirst] : desktopOpen);
	let pending = null;
	function writeOpen() {
		saved = blocks.filter((b) => !b.classList.contains('is-collapsed')).map((b) => b.id);
		// Quick clicks in a row send one save with the final state.
		clearTimeout(pending);
		pending = setTimeout(() => {
			const body = new URLSearchParams({ _csrf: csrf, open: saved.map((id) => id.replace(/^phase-/, '')).join(',') });
			fetch('/projects/' + projectId + '/phases', {
				method: 'POST', body, headers: { 'Accept': 'application/json' }, credentials: 'same-origin', keepalive: true,
			}).catch(() => { /* a missed save only means the old choice comes back next visit */ });
		}, 400);
	}
	function applyPhases() {
		const open = readOpen();
		const target = location.hash ? document.querySelector(location.hash) : null;
		blocks.forEach((block) => {
			const keepOpen = open.includes(block.id) || (target && block.contains(target));
			block.classList.toggle('is-collapsed', !keepOpen);
		});
	}
	document.querySelectorAll('[data-phase-toggle]').forEach((title) => {
		title.addEventListener('click', () => {
			title.closest('.phase-block').classList.toggle('is-collapsed');
			writeOpen();
		});
	});
	document.querySelectorAll('[data-phases-all]').forEach((btn) => {
		btn.addEventListener('click', () => {
			const open = btn.dataset.phasesAll === 'open';
			blocks.forEach((block) => block.classList.toggle('is-collapsed', !open));
			writeOpen();
		});
	});
	applyPhases();
	phone.addEventListener('change', applyPhases);
	// Arriving on a #task-123 link (dashboard, Overdue card): the browser jumps to the row while the
	// page is still loading, then phases above it fold and cards fill in, so the row ends up above
	// the screen. Bring it to the middle once the page has loaded, and again while the page keeps
	// changing size for a moment after, until the person scrolls or taps themselves.
	// A task with sub-tasks is a block; aim at its own row, not the middle of the block
	const hashRow = () => {
		const t = /^#task-\d+$/.test(location.hash) ? document.querySelector(location.hash) : null;
		return t && t.classList.contains('task') ? (t.querySelector(':scope > .trow') || t) : t;
	};
	const flash = (row) => { row.classList.remove('row-flash'); void row.offsetWidth; row.classList.add('row-flash'); };
	const hashTask = hashRow();
	if (hashTask) {
		flash(hashTask);
		let follow = true;
		const stop = () => { follow = false; };
		['wheel', 'touchstart', 'keydown', 'mousedown'].forEach((t) => window.addEventListener(t, stop, { once: true, passive: true }));
		const show = () => { if (follow) requestAnimationFrame(() => hashTask.scrollIntoView({ block: 'center' })); };
		const start = () => {
			show();
			const ro = new ResizeObserver(show);
			ro.observe(document.body);
			setTimeout(() => { ro.disconnect(); follow = false; }, 2500);
		};
		if (document.readyState === 'complete') start(); else window.addEventListener('load', start);
	}
	// Following a #task link on this page (the Overdue card): middle of the screen too, not
	// tucked under the floating headers at the top
	window.addEventListener('hashchange', () => {
		const row = hashRow();
		if (!row) return;
		row.closest('.phase-block')?.classList.remove('is-collapsed');
		requestAnimationFrame(() => row.scrollIntoView({ block: 'center' }));
		flash(row);
	});
	// A link to a task (the Overdue card) opens its phase first, so the jump lands on the row.
	document.addEventListener('click', (ev) => {
		const a = ev.target.closest('a[href^="#task-"]');
		const row = a && /^#task-\d+$/.test(a.getAttribute('href')) ? document.querySelector(a.getAttribute('href')) : null;
		if (row) row.closest('.phase-block')?.classList.remove('is-collapsed');
	});

	// Beside Completed: a green check fills in today while empty; an x clears a set date.
	function syncToday(input) {
		input.closest('.date-wrap')?.classList.toggle('has-date', !!input.value);
	}
	document.querySelectorAll('.date-wrap input').forEach((input) => {
		syncToday(input);
		input.addEventListener('change', () => syncToday(input));
		input.addEventListener('input', () => syncToday(input));
	});
	document.addEventListener('click', (e) => {
		const c = e.target.closest('[data-clear-date]');
		if (c) {
			e.preventDefault();
			const input = c.closest('.date-wrap').querySelector('input');
			if (input.value && confirm('Clear the completed date?')) {
				input.value = '';
				input.dispatchEvent(new Event('change'));
			}
			return;
		}
		const b = e.target.closest('[data-set-today]');
		if (!b) return;
		e.preventDefault();
		const input = b.closest('.date-wrap').querySelector('input');
		input.value = localToday();
		input.dispatchEvent(new Event('change'));
	});
})();
