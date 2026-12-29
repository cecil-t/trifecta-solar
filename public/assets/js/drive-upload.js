// Uploads to Google Drive: Add photos or PDFs on a service ticket, Upload file on a project. Each
// file is sent on its own, one after another, so a slow phone connection or a big batch doesn't
// hit the server's size limit, and each gets its own line. A project reloads afterwards to show
// its review cards. No framework, no inline script, no innerHTML.
(function () {
	const box = document.querySelector('[data-files-upload]');
	if (!box) return;
	const input = box.querySelector('[data-files-input]');
	const list = box.querySelector('[data-files-list]');
	const pick = box.querySelector('.files-pick');
	const noteInput = box.querySelector('[data-files-note]');
	const url = box.dataset.url;
	const doneUrl = box.dataset.doneUrl || '';
	const reload = box.dataset.reload || '';
	const csrf = box.dataset.csrf;
	const MAX = 20 * 1024 * 1024;
	let busy = false;

	const line = (name) => {
		const li = document.createElement('li');
		const n = document.createElement('span');
		n.className = 'files-name';
		n.textContent = name;
		const s = document.createElement('span');
		s.className = 'files-status muted';
		s.textContent = 'Waiting';
		li.append(n, ' ', s);
		list.append(li);
		return (text, kind) => {
			s.textContent = text;
			s.className = 'files-status' + (kind === 'ok' ? ' text-green' : kind === 'error' ? ' text-red' : ' muted');
		};
	};

	// The ticket's folder was just made (or found): its links show at once, Make the Drive folder goes
	const showFolder = (href) => {
		if (!/^https:\/\/drive\.google\.com\//.test(href)) return;
		document.querySelectorAll('[data-drive-link]').forEach((a) => {
			a.href = href;
			a.hidden = false;
		});
		document.querySelectorAll('[data-drive-make], [data-drive-made-note]').forEach((el) => el.remove());
	};

	const send = (file, note, batch, set) => new Promise((resolve) => {
		const fd = new FormData();
		fd.append('_csrf', csrf);
		fd.append('file', file, file.name);
		if (note) fd.append('note', note);
		if (batch) fd.append('batch', batch);
		const xhr = new XMLHttpRequest();
		xhr.open('POST', url);
		xhr.upload.addEventListener('progress', (e) => {
			if (e.lengthComputable) {
				const pct = Math.round((e.loaded / e.total) * 100);
				set(pct < 100 ? 'Uploading ' + pct + '%' : 'Saving to Drive...');
			}
		});
		xhr.addEventListener('load', () => {
			let r = null;
			try { r = JSON.parse(xhr.responseText); } catch (err) { r = null; }
			if (r && r.ok) {
				set(reload ? 'Saved' : 'Added', 'ok');
				resolve(r);
			} else {
				set(r && r.error ? r.error : 'Not added: the server did not answer as expected. Reload the page and try again.', 'error');
				resolve(null);
			}
		});
		xhr.addEventListener('error', () => { set('Not added: the connection dropped. Try this one again.', 'error'); resolve(null); });
		xhr.addEventListener('timeout', () => { set('Not added: it took too long. Try this one again.', 'error'); resolve(null); });
		xhr.timeout = 300000;
		xhr.send(fd);
	});

	const finish = (photos, files, folderUrl) => {
		if (doneUrl) {
			const fd = new FormData();
			fd.append('_csrf', csrf);
			fd.append('photos', String(photos));
			fd.append('files', String(files));
			fetch(doneUrl, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(() => {});
		}
		const li = document.createElement('li');
		li.className = 'files-summary';
		const parts = [];
		if (photos) parts.push(photos + (photos === 1 ? ' photo' : ' photos'));
		if (files) parts.push(files + (files === 1 ? ' PDF' : ' PDFs'));
		li.append('Added ' + parts.join(' and ') + ' to Google Drive. ');
		if (folderUrl) {
			const a = document.createElement('a');
			a.href = folderUrl;
			a.target = '_blank';
			a.rel = 'noopener';
			a.textContent = 'Open the folder';
			li.append(a);
		}
		list.append(li);
	};

	// Projects stage the chosen files first, so a note can be typed before anything is sent
	const stagedList = box.querySelector('[data-files-staged]');
	const stageRow = box.querySelector('[data-files-stage-row]');
	const sendBtn = box.querySelector('[data-files-send]');
	let staged = [];
	const renderStaged = () => {
		stagedList.replaceChildren();
		staged.forEach((f, i) => {
			const li = document.createElement('li');
			const n = document.createElement('span');
			n.className = 'files-name';
			n.textContent = f.name;
			const size = document.createElement('span');
			size.className = 'muted';
			size.textContent = ' ' + (f.size >= 1048576 ? (f.size / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(f.size / 1024)) + ' KB') + ' ';
			const rm = document.createElement('button');
			rm.type = 'button';
			rm.className = 'btn btn-ghost btn-small';
			rm.textContent = 'Remove';
			rm.setAttribute('aria-label', 'Remove ' + f.name);
			rm.addEventListener('click', () => { staged.splice(i, 1); renderStaged(); });
			li.append(n, size, rm);
			stagedList.append(li);
		});
		stagedList.hidden = stageRow.hidden = staged.length === 0;
		sendBtn.textContent = staged.length > 1 ? 'Upload and read ' + staged.length + ' files' : 'Upload and read';
	};

	const run = async (files) => {
		if (busy || !files.length) return;
		busy = true;
		pick.classList.add('is-busy');
		const note = noteInput ? noteInput.value.trim() : '';
		// A project's files uploaded together are one batch, read together once all are in
		let batch = '';
		let batchId = 0;
		if (reload && window.crypto && window.crypto.getRandomValues) {
			batch = Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
		}
		const jobs = files.map((f) => ({ file: f, set: line(f.name) }));
		let photos = 0;
		let others = 0;
		let folderUrl = '';
		let failed = 0;
		for (const job of jobs) {
			if (job.file.size > MAX) {
				job.set('Too big: the most the server takes is 20 MB a file.', 'error');
				failed++;
				continue;
			}
			job.set('Uploading');
			const r = await send(job.file, note, batch, job.set);
			if (r) {
				batchId = r.batch_id || batchId;
				if (r.photo) { photos++; } else { others++; }
				folderUrl = r.folder_url || folderUrl;
				if (r.ticket_folder_url) showFolder(r.ticket_folder_url);
			} else {
				failed++;
			}
		}
		busy = false;
		pick.classList.remove('is-busy');
		if (sendBtn) sendBtn.disabled = false;
		if (photos + others === 0) return;
		if (reload && batchId) {
			const li = document.createElement('li');
			li.className = 'files-summary';
			li.textContent = 'Claude is reading ' + (photos + others === 1 ? 'it' : 'them together') + '...';
			list.append(li);
			const fd = new FormData();
			fd.append('_csrf', csrf);
			fd.append('json', '1');
			try {
				const res = await fetch(url.replace(/\/uploads$/, '/upload-batches/' + batchId + '/read'), { method: 'POST', body: fd, credentials: 'same-origin' });
				const r = await res.json().catch(() => null);
				li.textContent = r && r.ok ? 'Read.' : 'Saved, but not read: ' + (r && r.error ? r.error : 'try Read now below.');
			} catch (err) {
				li.textContent = 'Saved, but not read. Use Read now below.';
			}
		}
		if (reload) {
			if (noteInput) noteInput.value = '';
			if (!failed) {
				window.location.hash = reload;
				window.location.reload();
				return;
			}
			// Keep the lines that failed on screen; the review cards are a reload away
			const li = document.createElement('li');
			li.className = 'files-summary';
			const a = document.createElement('a');
			a.href = window.location.pathname + reload;
			a.textContent = 'Show the review cards';
			a.addEventListener('click', (e) => { e.preventDefault(); window.location.hash = reload; window.location.reload(); });
			li.append((photos + others) + ' read. ', a);
			list.append(li);
			return;
		}
		finish(photos, others, folderUrl);
	};

	input.addEventListener('change', () => {
		if (!input.files || !input.files.length) return;
		const files = Array.from(input.files);
		input.value = '';
		if (stagedList) {
			staged = staged.concat(files);
			renderStaged();
			if (noteInput) noteInput.focus();
			return;
		}
		run(files);
	});
	if (sendBtn) {
		sendBtn.addEventListener('click', () => {
			if (busy || !staged.length) return;
			const files = staged;
			staged = [];
			renderStaged();
			sendBtn.disabled = true;
			run(files);
		});
	}
})();
