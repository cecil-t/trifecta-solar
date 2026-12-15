// Tilt fields in degrees (site layout, build sheet arrays, project arrays).
// Markup: <span class="deg-step" [data-deg-ratio] [data-deg-max="75"]><input> + two buttons with
// data-deg-step="1" / "-1"</span>, then an optional <span class="deg-ratio"> in the same parent.
// - The buttons and the Up and Down keys step to the next whole degree (26.6 goes to 27 or 26).
// - A roof pitch typed as 6/12 (or 6:12, 6 in 12) turns into degrees when the field changes.
// - data-deg-size="5" steps by 5 (heights in feet); data-deg-plain takes plain numbers only (no
//   pitch conversion), for fields that are not angles or not tilts (azimuth).
// - data-deg-wrap="360" goes round instead of stopping at the ends (azimuth: 359.5 up is 0).
// - With data-deg-ratio, the line under the field names the whole roof pitch within a degree of
//   the angle, on roofs only: a row marked data-deg-row whose data-deg-mount select is not "roof"
//   shows none.
// Loaded before the page's own script, which can use window.Deg.
(function () {
	const RAD = Math.PI / 180;
	// Degrees from "27", "26.6°", "6/12", "6:12" or "6 in 12"; null when blank or unreadable
	const parse = (raw) => {
		const t = String(raw || '').trim().toLowerCase().replace(/°|deg(rees)?/g, '').trim();
		if (t === '') return null;
		if (t === 'flat') return 0;
		const m = t.match(/^(\d+(?:\.\d+)?)\s*(?:\/|:|in)\s*12$/);
		if (m) return Math.atan(parseFloat(m[1]) / 12) / RAD;
		return /^\d+(\.\d+)?$/.test(t) ? parseFloat(t) : null;
	};
	// As the fields show it: one decimal at most, no degree sign
	const fmt = (deg) => String(Math.round(deg * 10) / 10);
	// The whole roof pitch (1/12 to 24/12) within a degree of an angle: "6/12", "about 7/12",
	// "flat", or '' when none is that close
	const near = (deg) => {
		if (deg === null || !isFinite(deg)) return '';
		if (deg < 0.05) return 'flat';
		const x = Math.round(12 * Math.tan(Math.min(deg, 89) * RAD));
		let best = null;
		let off = Infinity;
		for (let n = Math.max(1, x - 1); n <= Math.min(24, x + 1); n++) {
			const d = Math.abs(Math.atan(n / 12) / RAD - deg);
			if (d < off) {
				best = n;
				off = d;
			}
		}
		if (best === null || off > 1 + 1e-9) return '';
		return (off < 0.05 ? '' : 'about ') + best + '/12';
	};
	// The line under a field: "6/12 pitch", "About 7/12 pitch", "Flat"
	const ratioLine = (deg) => {
		const n = near(deg);
		if (n === 'flat') return 'Flat';
		return n === '' ? '' : n.charAt(0).toUpperCase() + n.slice(1) + ' pitch';
	};
	window.Deg = { parse, fmt, near, ratioLine };

	const isRoof = (wrap) => {
		const row = wrap.closest('[data-deg-row]');
		const mount = row && row.querySelector('[data-deg-mount]');
		return !mount || mount.value === 'roof' || mount.value === '';
	};
	const showRatio = (wrap) => {
		if (!wrap.hasAttribute('data-deg-ratio')) return;
		const line = wrap.parentNode.querySelector('.deg-ratio');
		if (line) line.textContent = isRoof(wrap) ? ratioLine(parse(wrap.querySelector('input').value)) : '';
	};
	const fire = (input) => {
		input.dispatchEvent(new Event('input', { bubbles: true }));
		input.dispatchEvent(new Event('change', { bubbles: true }));
	};
	const step = (input, dir) => {
		if (input.disabled || input.readOnly) return;
		const wrap = input.closest('.deg-step');
		const max = parseFloat(wrap.dataset.degMax || '90');
		const min = parseFloat(wrap.dataset.degMin || '0');
		const size = parseFloat(wrap.dataset.degSize || '1');
		const raw = String(input.value).trim();
		const cur = wrap.hasAttribute('data-deg-plain') ? (raw !== '' && isFinite(Number(raw)) ? Number(raw) : null) : parse(raw);
		const base = cur === null ? (dir > 0 ? min - size : min + size) : cur;
		const next = dir > 0 ? (Math.floor(base / size + 1e-6) + 1) * size : (Math.ceil(base / size - 1e-6) - 1) * size;
		const w = parseFloat(wrap.dataset.degWrap || '0');
		input.value = String(w > 0 ? Math.round((((next % w) + w) % w) * 100) / 100 : Math.max(min, Math.min(max, Math.round(next * 100) / 100)));
		fire(input);
	};

	// Keep the focus where it was, so the arrow keys keep working after a click
	document.addEventListener('mousedown', (e) => {
		if (e.target.closest('[data-deg-step]')) e.preventDefault();
	});
	document.addEventListener('click', (e) => {
		const b = e.target.closest('[data-deg-step]');
		const wrap = b && b.closest('.deg-step');
		if (wrap) step(wrap.querySelector('input'), parseInt(b.dataset.degStep, 10));
	});
	document.addEventListener('keydown', (e) => {
		if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') && e.target.matches('.deg-step input')) {
			e.preventDefault();
			step(e.target, e.key === 'ArrowUp' ? 1 : -1);
		}
	});
	// Capture phase: a typed 6/12 is already degrees when the page's own change handlers read it
	document.addEventListener('change', (e) => {
		const t = e.target;
		if (t.matches('.deg-step input') && !t.closest('[data-deg-plain]')) {
			const deg = parse(t.value);
			if (deg !== null && t.value.trim() !== fmt(deg)) t.value = fmt(deg);
			showRatio(t.closest('.deg-step'));
		} else if (t.matches('[data-deg-mount]')) {
			const row = t.closest('[data-deg-row]');
			if (row) row.querySelectorAll('.deg-step').forEach(showRatio);
		}
	}, true);
	document.addEventListener('input', (e) => {
		if (e.target.matches('.deg-step input')) showRatio(e.target.closest('.deg-step'));
	});
	document.querySelectorAll('.deg-step').forEach(showRatio);
})();
