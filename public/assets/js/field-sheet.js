// Field service sheet: a picture whose Print box is unticked stays on screen, dimmed, and is left
// off the printout. A note shows when what would print is taller than one letter page.
(() => {
	const sheet = document.querySelector('[data-fs-sheet]');
	const warn = document.querySelector('[data-fs-too-long]');
	// Letter paper less the browser's usual margins: 10 in tall, 7.7 in wide; the screen sheet is 7.5 in wide
	const fits = () => {
		// Only at desktop width, where the sheet is laid out like the paper
		if (!sheet || !warn || sheet.getBoundingClientRect().width < 7 * 96) return;
		const off = [...sheet.querySelectorAll('.fs-pic.is-off')];
		const pics = sheet.querySelector('.fs-pics');
		off.forEach((f) => { f.hidden = true; });
		const allOff = pics && !pics.querySelector('.fs-pic:not(.is-off)');
		if (allOff) pics.hidden = true;
		const tall = sheet.getBoundingClientRect().height / 96;
		off.forEach((f) => { f.hidden = false; });
		if (pics) pics.hidden = false;
		warn.hidden = tall <= 10.6;
	};
	document.querySelectorAll('[data-fs-pick]').forEach((box) => {
		box.addEventListener('change', () => {
			box.closest('.fs-pic')?.classList.toggle('is-off', !box.checked);
			fits();
		});
	});
	window.addEventListener('load', fits);
})();
