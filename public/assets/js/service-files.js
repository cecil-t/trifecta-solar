// Service ticket: Add photos or PDFs. Each file is sent on its own, one after another, so a slow
// phone connection or a big batch doesn't hit the server's size limit, and each gets its own line.
// No framework, no inline script, no innerHTML.
(function () {
	const box = document.querySelector('[data-files-upload]');
	if (!box) return;
	const input = box.querySelector('[data-files-input]');
	const list = box.querySelector('[data-files-list]');
	const pick = box.querySelector('.files-pick');
	const url = box.dataset.url;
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

	const send = (file, set) => new Promise((resolve) => {
		const fd = new FormData();
		fd.append('_csrf', csrf);
		fd.append('file', file, file.name);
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
				set('Added', 'ok');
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
		const fd = new FormData();
		fd.append('_csrf', csrf);
		fd.append('photos', String(photos));
		fd.append('files', String(files));
		fetch(url + '/done', { method: 'POST', body: fd, credentials: 'same-origin' }).catch(() => {});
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

	input.addEventListener('change', async () => {
		if (busy || !input.files || !input.files.length) return;
		busy = true;
		pick.classList.add('is-busy');
		const files = Array.from(input.files);
		input.value = '';
		const jobs = files.map((f) => ({ file: f, set: line(f.name) }));
		let photos = 0;
		let pdfs = 0;
		let folderUrl = '';
		for (const job of jobs) {
			if (job.file.size > MAX) {
				job.set('Too big: the most the server takes is 20 MB a file.', 'error');
				continue;
			}
			job.set('Uploading');
			const r = await send(job.file, job.set);
			if (r) {
				if (r.photo) { photos++; } else { pdfs++; }
				folderUrl = r.folder_url || folderUrl;
			}
		}
		if (photos + pdfs > 0) {
			finish(photos, pdfs, folderUrl);
		}
		busy = false;
		pick.classList.remove('is-busy');
	});
})();
