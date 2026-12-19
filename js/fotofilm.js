/* SPDX-License-Identifier: AGPL-3.0-or-later */
(function () {
	'use strict';
	var root = document.getElementById('fotofilm-root');
	if (!root) { return; }
	var token = root.dataset.requesttoken || '';
	var base = location.pathname.replace(/\/?$/, '/'); // /apps/fotofilm/ or /index.php/apps/fotofilm/
	var $ = function (id) { return document.getElementById(id); };
	var DUR = 3600;
	var player = { slides: [], els: [], bars: [], cur: -1, timer: null, playing: true, open: false };

	function api(path, options) {
		options = options || {};
		options.headers = Object.assign({ 'requesttoken': token }, options.headers || {});
		return fetch(base + path, options).then(function (r) {
			return r.json().catch(function () { return { error: 'Risposta non valida dal server (' + r.status + ')' }; })
				.then(function (j) { if (!r.ok && j.error) { throw new Error(j.error); } return j; });
		});
	}

	function pill(text, cls) {
		var p = $('ff-status');
		p.textContent = text;
		p.className = 'ff-pill ' + cls;
	}
	function banner(text) {
		var b = $('ff-banner');
		if (!text) { b.hidden = true; b.textContent = ''; return; }
		b.hidden = false; b.textContent = text;
	}

	function fillYears() {
		var sel = $('ff-year'), now = new Date().getFullYear(), html = '<option value="0">Tutti gli anni</option>';
		for (var y = now; y >= now - 8; y--) { html += '<option value="' + y + '"' + (y === now ? ' selected' : '') + '>' + y + '</option>'; }
		sel.innerHTML = html;
	}

	function loadStatus() {
		return api('api/status').then(function (s) {
			if (s.mode === 'real') {
				pill('🟢 Synology Photos collegato · ' + s.host, 'ff-pill--ok');
			} else {
				pill('🟠 Demo — collega il tuo Synology', 'ff-pill--demo');
			}
			banner(s.message || '');
			$('ff-host').value = s.host || '';
			$('ff-port').value = s.port || 5000;
			$('ff-user').value = s.user || '';
			return s;
		}).catch(function (e) {
			pill('🔴 Errore di collegamento', 'ff-pill--demo');
			banner('Impossibile leggere lo stato: ' + e.message);
		});
	}

	function loadAlbums() {
		var sel = $('ff-album');
		return api('api/albums').then(function (r) {
			var albums = r.albums || [];
			sel.innerHTML = albums.map(function (a) {
				return '<option value="' + a.id + '">' + escapeHtml(a.name) + ' (' + a.item_count + ' foto)</option>';
			}).join('') || '<option value="0">Nessun album</option>';
			if (r.mode !== 'real' && r.message) { banner(r.message); }
		}).catch(function (e) {
			sel.innerHTML = '<option value="0">Album non caricati</option>';
			banner('Album non caricati: ' + e.message);
		});
	}

	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	/* ---------------- settings ---------------- */
	$('ff-settings-toggle').addEventListener('click', function () {
		var f = $('ff-settings');
		f.hidden = !f.hidden;
	});
	$('ff-settings').addEventListener('submit', function (ev) {
		ev.preventDefault();
		var msg = $('ff-settings-msg');
		msg.textContent = 'Collego…';
		var body = new URLSearchParams({
			host: $('ff-host').value.trim(),
			port: $('ff-port').value,
			user: $('ff-user').value.trim(),
			pass: $('ff-pass').value,
			requesttoken: token
		});
		api('api/settings', { method: 'POST', body: body }).then(function (s) {
			$('ff-pass').value = '';
			msg.textContent = '✅ Salvato.';
			if (s.mode === 'real') {
				pill('🟢 Synology Photos collegato · ' + s.host, 'ff-pill--ok');
			} else {
				pill('🟠 Salvato, ma NAS non raggiungibile', 'ff-pill--demo');
			}
			banner(s.message || '');
			return loadAlbums();
		}).catch(function (e) {
			msg.textContent = '❌ ' + e.message;
		});
	});

	/* ---------------- player ---------------- */
	function buildPlayer(slides, title) {
		var stage = $('ff-stage'), bar = $('ff-bar');
		stage.innerHTML = ''; bar.innerHTML = '';
		player.els = []; player.bars = [];
		slides.forEach(function (s, i) {
			var d = document.createElement('div');
			d.className = 'ff-slide';
			if (s.type === 'photo') {
				var im = document.createElement('img');
				im.className = 'photo ' + (i % 2 ? 'zoomout' : 'zoomin');
				im.src = s.img; im.alt = s.label || '';
				d.appendChild(im);
				var c = document.createElement('div');
				c.className = 'ff-caption';
				c.innerHTML = '<div class="d"></div><div class="l"></div>';
				c.children[0].textContent = s.caption || '';
				c.children[1].textContent = s.label || '';
				d.appendChild(c);
			} else if (s.type === 'chapter') {
				d.classList.add('ff-chapter');
				d.innerHTML = '<div class="y">Capitolo</div><div class="t"></div>';
				d.querySelector('.t').textContent = s.title;
			} else {
				var st = s.stats || {};
				d.classList.add('ff-stats');
				d.innerHTML = '<h2>Il film dell’anno</h2><div class="grid"></div><div class="src"></div>';
				var cells = [[st.total, 'foto in archivio'], [st.shown, 'nel film'], [st.months, 'mesi raccontati'],
					[st.top_month, 'mese più intenso'], [st.top_day, 'giorno top']];
				var g = d.querySelector('.grid');
				cells.forEach(function (cell) {
					var c2 = document.createElement('div');
					c2.className = 'cell';
					c2.innerHTML = '<b></b><span></span>';
					c2.querySelector('b').textContent = cell[0];
					c2.querySelector('span').textContent = cell[1];
					g.appendChild(c2);
				});
				d.querySelector('.src').textContent = st.span || '';
			}
			stage.appendChild(d);
			player.els.push(d);
			var b = document.createElement('i');
			bar.appendChild(b);
			player.bars.push(b);
		});
		player.slides = slides;
		$('ff-ptitle').textContent = title || '';
	}

	function show(n) {
		var els = player.els;
		if (!els.length) { return; }
		if (n < 0) { n = 0; }
		if (n >= els.length) { n = els.length - 1; }
		els.forEach(function (e, i) { e.classList.toggle('on', i === n); });
		player.bars.forEach(function (b, i) {
			b.className = i < n ? 'done' : (i === n ? 'now' : '');
			b.style.removeProperty('--d');
			void b.offsetWidth;
			if (i === n) {
				b.classList.add('now');
				b.style.setProperty('--d', (DUR / 1000) + 's');
				b.style.animationPlayState = player.playing ? 'running' : 'paused';
			}
		});
		player.cur = n;
		clearTimeout(player.timer);
		if (player.playing) {
			player.timer = setTimeout(function () { show(n + 1 >= els.length ? 0 : n + 1); }, DUR);
		}
	}

	function togglePause() {
		player.playing = !player.playing;
		$('ff-paused').style.display = player.playing ? 'none' : 'flex';
		if (player.bars[player.cur]) { player.bars[player.cur].style.animationPlayState = player.playing ? 'running' : 'paused'; }
		clearTimeout(player.timer);
		if (player.playing) {
			var s = player.slides, c = player.cur;
			player.timer = setTimeout(function () { show(c + 1 >= s.length ? 0 : c + 1); }, 1200);
		}
	}

	function closePlayer() {
		player.open = false;
		player.playing = true;
		clearTimeout(player.timer);
		$('ff-player').hidden = true;
		if (document.fullscreenElement) { document.exitFullscreen(); }
	}

	$('ff-exit').addEventListener('click', function (e) { e.stopPropagation(); closePlayer(); });
	$('ff-player').addEventListener('click', function (e) {
		if (e.target.id === 'ff-exit') { return; }
		show(e.clientX > window.innerWidth / 2 ? player.cur + 1 : player.cur - 1);
	});
	document.addEventListener('keydown', function (e) {
		if (!player.open) { return; }
		if (e.code === 'Space') { e.preventDefault(); togglePause(); }
		else if (e.key === 'ArrowRight') { show(player.cur + 1); }
		else if (e.key === 'ArrowLeft') { show(player.cur - 1); }
		else if (e.key === 'Escape') { closePlayer(); }
	});
	document.addEventListener('fullscreenchange', function () {
		if (player.open && !document.fullscreenElement) { closePlayer(); }
	});

	/* ---------------- grid + lightbox ---------------- */
	function renderGrid(photos, title) {
		var grid = $('ff-grid');
		$('ff-gridtitle').textContent = title ? ('📸 ' + title) : 'Le foto del film';
		if (!photos || !photos.length) {
			grid.innerHTML = '<p class="ff-hint">Nessuna foto in questo album/anno.</p>';
			return;
		}
		grid.innerHTML = '';
		photos.forEach(function (p) {
			var fig = document.createElement('figure');
			var im = document.createElement('img');
			im.loading = 'lazy'; im.src = p.thumb; im.alt = p.label || '';
			var cap = document.createElement('figcaption');
			cap.textContent = (p.date || '') + ' · ' + (p.label || '');
			fig.appendChild(im); fig.appendChild(cap);
			fig.addEventListener('click', function () {
				$('ff-lightimg').src = p.full || p.thumb;
				$('ff-lightcap').textContent = (p.date || '') + ' · ' + (p.label || '');
				$('ff-lightbox').hidden = false;
			});
			grid.appendChild(fig);
		});
	}
	$('ff-lightbox').addEventListener('click', function () { $('ff-lightbox').hidden = true; });

	/* ---------------- play ---------------- */
	$('ff-play').addEventListener('click', function () {
		var btn = this;
		btn.disabled = true;
		var q = 'api/film?album=' + encodeURIComponent($('ff-album').value)
			+ '&year=' + encodeURIComponent($('ff-year').value) + '&limit=48';
		api(q).then(function (r) {
			renderGrid(r.photos, r.title);
			buildPlayer(r.slides || [], r.title || 'FotoFilm');
			if (r.message) { banner(r.message); }
			player.open = true;
			player.playing = true;
			$('ff-paused').style.display = 'none';
			$('ff-player').hidden = false;
			var el = $('ff-player');
			if (el.requestFullscreen) { el.requestFullscreen().catch(function () {}); }
			show(0);
		}).catch(function (e) {
			banner('Film non creato: ' + e.message);
		}).then(function () { btn.disabled = false; });
	});

	fillYears();
	loadStatus().then(loadAlbums);
})();
