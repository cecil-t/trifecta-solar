// Service tickets. No framework, no inline script.
(function () {
	// Edit form: a project supplies the site address and "our install", so those fields hide while
	// a project is picked and a note says where the address comes from.
	const project = document.getElementById('service-project');
	const fields = document.getElementById('site-fields');
	const note = document.getElementById('site-from-project');
	if (project && fields && note) {
		const update = () => {
			fields.hidden = project.value !== '';
			note.hidden = project.value === '';
		};
		project.addEventListener('change', update);
		update();
	}

	// Add visit: a date after today schedules the visit, so man-hours, parts and "finished the job"
	// hide and the button says Schedule visit. The server decides the same way.
	const today = () => {
		const d = new Date();
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
	};
	document.querySelectorAll('form[data-visit-add]').forEach((form) => {
		const date = form.querySelector('input[name=visit_date]');
		const button = form.querySelector('button[data-label-future]');
		const noteLabel = form.querySelector('[data-note-label]');
		if (!date || !button) return;
		const nowLabel = button.textContent;
		const noteNow = noteLabel ? noteLabel.textContent : '';
		const noteInput = form.querySelector('input[data-future-placeholder]');
		const placeholderNow = noteInput ? noteInput.placeholder : '';
		const update = () => {
			const future = date.value !== '' && date.value > today();
			form.querySelectorAll('[data-done-only]').forEach((el) => {
				el.hidden = future;
				// Disabled fields aren't sent, so typed hours don't block scheduling
				el.querySelectorAll('input').forEach((i) => { i.disabled = future; });
			});
			button.textContent = future ? button.dataset.labelFuture : nowLabel;
			if (noteLabel) noteLabel.textContent = future ? noteLabel.dataset.noteLabel : noteNow;
			if (noteInput) noteInput.placeholder = future ? noteInput.dataset.futurePlaceholder : placeholderNow;
		};
		date.addEventListener('input', update);
		date.addEventListener('change', update);
		update();
	});
})();
