/* SPDX-License-Identifier: AGPL-3.0-or-later */
(function () {
	'use strict';
	var root = document.getElementById('fotofilm-root');
	if (!root) { return; }
	var token = root.dataset.requesttoken || '';
	var base = location.pathname.replace(/\/?$/, '/'); // /apps/fotofilm/ or /index.php/apps/fotofilm/
	var $ = function (id) { return document.getElementById(id); };
	var MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno',
		'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
	/* Defensive: make sure the app area scrolls even if a stale/other
	   stylesheet leaves Nextcloud's #content clipped. */
	function ensureScroll() {
		var c = document.getElementById('content') || document.getElementById('app-content');
		if (c) {
			c.style.setProperty('overflow-y', 'auto', 'important');
			c.style.setProperty('overflow-x', 'hidden', 'important');
			c.style.setProperty('-webkit-overflow-scrolling', 'touch');
		}
		return c;
	}
	var scroller = ensureScroll();
	var DUR = 3600;
	var PSET = { limit: 48, seconds: 3.5, zoom: false, fit: 'contain', shuffle: false, music: 'builtin', music_path: '', music_track: 'calm', music_url: '' };
	var player = { slides: [], els: [], bars: [], cur: -1, timer: null, playing: true, open: false };
	var lastGrid = { photos: [], title: '' };
	var lightIdx = 0;
	var favSet = {};
	var playlist = [], plIdx = 0;
	var gridTimer = null, idleTimer = null;

	function api(path, options) {
		options = options || {};
		options.headers = Object.assign({ 'requesttoken': token }, options.headers || {});
		if (options.timeoutMs) {
			var ctl = new AbortController();
			options.signal = ctl.signal;
			setTimeout(function () { ctl.abort(); }, options.timeoutMs);
			delete options.timeoutMs;
		}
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

	function fillMonths() {
		var sel = $('ff-month');
		if (!sel) { return; }
		var html = '<option value="0">Tutti i mesi</option>';
		MONTHS.forEach(function (m, i) { html += '<option value="' + (i + 1) + '">' + m + '</option>'; });
		sel.innerHTML = html;
	}

	function isFav(id) { return favSet[String(id)] === true; }
	function refreshFavMarks() {
		Array.prototype.forEach.call(document.querySelectorAll('#ff-grid .ff-star'), function (b) {
			var on = isFav(b.dataset.id);
			b.textContent = on ? '★' : '☆';
			b.classList.toggle('on', on);
			b.title = on ? 'Togli dai preferiti' : 'Aggiungi ai preferiti';
		});
		var lb = $('ff-lightfav'), cur = lastGrid.photos[lightIdx];
		if (lb && cur) {
			var onL = isFav(cur.id);
			lb.textContent = onL ? '★' : '☆';
			lb.classList.toggle('on', onL);
			lb.title = onL ? 'Togli dai preferiti' : 'Aggiungi ai preferiti';
		}
	}
	function loadFavorites() {
		return api('api/favorites', { timeoutMs: 8000 }).then(function (r) {
			favSet = {};
			(r.favorites || []).forEach(function (id) { favSet[String(id)] = true; });
			refreshFavMarks();
		}).catch(function () { /* favorites unavailable: keep stars empty */ });
	}
	function toggleFav(id) {
		var body = new URLSearchParams({ id: String(id), requesttoken: token });
		api('api/favorite', { method: 'POST', body: body }).then(function (r) {
			if (r.favorite) { favSet[String(id)] = true; } else { delete favSet[String(id)]; }
			refreshFavMarks();
			if ($('ff-favonly').checked) { loadGrid(true); }
		}).catch(function (e) { banner('Preferiti: ' + e.message); });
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
			return loadAlbums().then(function () { loadGrid(); });
		}).catch(function (e) {
			msg.textContent = '❌ ' + e.message;
		});
	});

	/* ---------------- player ---------------- */
	function imgFallback(im) {
		im.onerror = function () {
			if (im.dataset.fb) { return; }
			im.dataset.fb = '1';
			if (im.src.indexOf('size=xl') > -1) { im.src = im.src.replace('size=xl', 'size=m'); }
			else if (im.src.indexOf('size=m') > -1) { im.src = im.src.replace('size=m', 'size=sm'); }
		};
	}

	function buildPlayer(slides, title) {
		var stage = $('ff-stage'), bar = $('ff-bar');
		stage.innerHTML = ''; bar.innerHTML = '';
		player.els = []; player.bars = [];
		slides.forEach(function (s, i) {
			var d = document.createElement('div');
			d.className = 'ff-slide';
			if (s.type === 'photo') {
				var zoomCls = PSET.zoom ? (i % 2 ? ' zoomout' : ' zoomin') : '';
				if (PSET.fit === 'contain') {
					// whole photo, never cropped: blurred ambient backdrop + contain foreground
					var bg = document.createElement('img');
					bg.className = 'bg'; bg.src = s.img; bg.alt = '';
					imgFallback(bg);
					d.appendChild(bg);
					var fg = document.createElement('img');
					fg.className = 'fg' + zoomCls; fg.src = s.img; fg.alt = s.label || '';
					imgFallback(fg);
					d.appendChild(fg);
				} else {
					var im = document.createElement('img');
					im.className = 'photo' + zoomCls;
					im.src = s.img; im.alt = s.label || '';
					imgFallback(im);
					d.appendChild(im);
				}
				var c = document.createElement('div');
				c.className = 'ff-caption';
				c.innerHTML = '<div class="d"></div><div class="l"></div>';
				c.children[0].textContent = s.caption || '';
				var whyMap = { favorite: '★ preferita', event: '✦ giorno intenso', rare_day: 'unico scatto del giorno', detail: '✦ alta definizione' };
				var whyTxt = (s.why || []).map(function (w) { return whyMap[w] || w; }).join(' · ');
				c.children[1].textContent = (s.label || '') + (whyTxt ? '  ·  ' + whyTxt : '');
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
		var audio = $('ff-audio');
		if (audio) { audio.pause(); }
		$('ff-player').hidden = true;
		if (document.fullscreenElement) { document.exitFullscreen(); }
	}

	/* ---------------- player settings + music ---------------- */
	function applyPsetToControls() {
		function setSel(id, val) {
			var sel = $(id);
			if (sel.querySelector('option[value="' + val + '"]')) { sel.value = String(val); }
		}
		setSel('ff-limit', PSET.limit);
		setSel('ff-seconds', PSET.seconds);
		setSel('ff-fit', PSET.fit);
		setSel('ff-music', PSET.music);
		$('ff-zoom').checked = !!PSET.zoom;
		$('ff-shuffle').checked = !!PSET.shuffle;
		$('ff-music-path').value = PSET.music_path || '';
		$('ff-musicpath-wrap').hidden = !(PSET.music === 'custom' || PSET.music === 'folder');
		$('ff-musictrack-wrap').hidden = PSET.music !== 'builtin';
		setSel('ff-music-track', PSET.music_track || 'calm');
		$('ff-musicpath-label').textContent = PSET.music === 'folder' ? 'Cartella musica (playlist)' : 'File audio in Nextcloud';
		$('ff-music-path').placeholder = PSET.music === 'folder' ? 'Music' : 'Music/brano.mp3';
		if (PSET.music_files) {
			var dl = $('ff-music-files');
			dl.innerHTML = '';
			PSET.music_files.forEach(function (f) {
				var o = document.createElement('option');
				o.value = f;
				dl.appendChild(o);
			});
		}
		if (PSET.music_url) { root.dataset.musicurl = PSET.music_url; }
		DUR = Math.round((parseFloat(PSET.seconds) || 3.5) * 1000);
	}

	function readControls() {
		PSET.limit = parseInt($('ff-limit').value, 10) || 48;
		PSET.seconds = parseFloat($('ff-seconds').value) || 3.5;
		PSET.zoom = $('ff-zoom').checked;
		PSET.fit = $('ff-fit').value;
		PSET.shuffle = $('ff-shuffle').checked;
		PSET.music = $('ff-music').value;
		PSET.music_path = $('ff-music-path').value.trim();
		PSET.music_track = ($('ff-music-track') || {}).value || PSET.music_track || 'calm';
		DUR = Math.round(PSET.seconds * 1000);
	}

	function loadPlayerSettings() {
		return api('api/player-settings', { timeoutMs: 8000 }).then(function (s) {
			PSET = Object.assign(PSET, s);
			applyPsetToControls();
		}).catch(function () { /* defaults already in place */ });
	}

	function savePlayerSettings() {
		readControls();
		var msg = $('ff-psettings-msg');
		var body = new URLSearchParams({
			limit: PSET.limit, seconds: PSET.seconds, zoom: PSET.zoom ? 1 : 0,
			fit: PSET.fit, shuffle: PSET.shuffle ? 1 : 0, music: PSET.music,
			music_path: PSET.music_path, music_track: PSET.music_track, requesttoken: token
		});
		api('api/player-settings', { method: 'POST', body: body }).then(function (s) {
			PSET = Object.assign(PSET, s);
			applyPsetToControls();
			msg.textContent = 'Opzioni salvate ✓';
			if (player.open) { startMusic(); }
		}).catch(function (e) { msg.textContent = '❌ ' + e.message; });
	}

	function playAudioSrc(src, loop) {
		var audio = $('ff-audio');
		audio.loop = !!loop;
		audio.src = src;
		audio.volume = 0.55;
		var p = audio.play();
		if (p) { p.catch(function () {}); }
	}

	function playPlItem() {
		if (!playlist.length) { return; }
		if (plIdx >= playlist.length) { plIdx = 0; }
		playAudioSrc(base + 'api/music?path=' + encodeURIComponent(playlist[plIdx]), false);
	}

	function builtinSrc() {
		var u = PSET.music_url || root.dataset.musicurl || (base + 'music');
		var track = PSET.music_track || 'calm';
		return u + (u.indexOf('?') > -1 ? '&' : '?') + 'track=' + encodeURIComponent(track);
	}

	function startMusic() {
		var audio = $('ff-audio');
		if (!audio) { return; }
		audio.pause();
		playlist = [];
		if (PSET.music === 'none') { audio.removeAttribute('src'); audio.load(); return; }
		if (PSET.music === 'folder') {
			var folder = PSET.music_path || 'Music';
			api('api/music-list?path=' + encodeURIComponent(folder)).then(function (r) {
				playlist = (r.files || []).slice();
				if (PSET.shuffle) {
					for (var i = playlist.length - 1; i > 0; i--) {
						var j = Math.floor(Math.random() * (i + 1));
						var tmp = playlist[i]; playlist[i] = playlist[j]; playlist[j] = tmp;
					}
				}
				if (!playlist.length) {
					banner('Nessun file audio nella cartella: ' + folder + ' — uso la musica integrata.');
					playAudioSrc(builtinSrc(), true);
					return;
				}
				plIdx = 0;
				playPlItem();
			}).catch(function (e) {
				banner('Musica: ' + e.message + ' — uso la musica integrata.');
				playAudioSrc(builtinSrc(), true);
			});
			return;
		}
		var src = null;
		if (PSET.music === 'custom' && PSET.music_path) {
			src = base + 'api/music?path=' + encodeURIComponent(PSET.music_path);
		} else if (PSET.music === 'builtin') {
			src = builtinSrc();
		}
		if (!src) { return; }
		playAudioSrc(src, true);
	}
	$('ff-audio').addEventListener('ended', function () {
		if (playlist.length > 1) { plIdx = (plIdx + 1) % playlist.length; playPlItem(); }
	});

	['ff-limit', 'ff-seconds', 'ff-fit', 'ff-zoom', 'ff-shuffle', 'ff-music-track'].forEach(function (id) {
		$(id).addEventListener('change', savePlayerSettings);
	});
	$('ff-mute').addEventListener('click', function (e) { e.stopPropagation(); toggleMute(); });
	function toggleMute() {
		var a = $('ff-audio');
		a.muted = !a.muted;
		$('ff-mute').textContent = a.muted ? '🔇' : '🔊';
		$('ff-mute').title = a.muted ? 'Riattiva audio (M)' : 'Silenzia (M)';
	}
	$('ff-music').addEventListener('change', function () {
		$('ff-musicpath-wrap').hidden = !(this.value === 'custom' || this.value === 'folder');
		$('ff-musictrack-wrap').hidden = this.value !== 'builtin';
		$('ff-musicpath-label').textContent = this.value === 'folder' ? 'Cartella musica (playlist)' : 'File audio in Nextcloud';
		$('ff-music-path').placeholder = this.value === 'folder' ? 'Music' : 'Music/brano.mp3';
		savePlayerSettings();
	});
	$('ff-music-path').addEventListener('change', savePlayerSettings);

	/* folder/file picker for the music choice (browse your Nextcloud folders) */
	var pickerPath = '', pickerParent = null;
	function openPicker() {
		var v = $('ff-music-path').value.trim();
		var start = '';
		if (PSET.music === 'custom' && v) {
			var i = v.lastIndexOf('/');
			start = i > -1 ? v.slice(0, i) : '';
		} else {
			start = v;
		}
		$('ff-picker').hidden = false;
		loadPicker(start);
	}
	function closePicker() { $('ff-picker').hidden = true; }
	function loadPicker(path) {
		pickerPath = path;
		$('ff-picker-crumb').textContent = path ? ('📁 ' + path) : '📁 La tua cartella principale';
		$('ff-picker-up').disabled = path === '';
		$('ff-picker-use').style.display = PSET.music === 'folder' ? '' : 'none';
		$('ff-picker-title').textContent = PSET.music === 'folder' ? 'Scegli la cartella della playlist' : 'Scegli un file audio';
		var list = $('ff-picker-list');
		list.innerHTML = '<p class="ff-hint">Carico…</p>';
		api('api/music-picker?path=' + encodeURIComponent(path)).then(function (r) {
			pickerParent = (r.parent === undefined ? null : r.parent);
			list.innerHTML = '';
			(r.folders || []).forEach(function (f) {
				var b = document.createElement('button');
				b.type = 'button'; b.className = 'ff-pick-row'; b.textContent = '📁 ' + f.name;
				b.addEventListener('click', function () { loadPicker(f.path); });
				list.appendChild(b);
			});
			if (PSET.music === 'custom') {
				(r.files || []).forEach(function (f) {
					var bf = document.createElement('button');
					bf.type = 'button'; bf.className = 'ff-pick-row'; bf.textContent = '🎵 ' + f.split('/').pop();
					bf.addEventListener('click', function () {
						$('ff-music-path').value = f;
						savePlayerSettings();
						closePicker();
					});
					list.appendChild(bf);
				});
				if (!(r.files || []).length && !(r.folders || []).length) {
					list.innerHTML = '<p class="ff-hint">Nessun file audio qui.</p>';
				}
			} else if (!(r.folders || []).length) {
				list.innerHTML = '<p class="ff-hint">Nessuna sottocartella qui — premi “Usa questa cartella”.</p>';
			}
		}).catch(function (e) {
			list.innerHTML = '<p class="ff-hint">❌ ' + escapeHtml(e.message) + '</p>';
		});
	}
	$('ff-music-pick').addEventListener('click', openPicker);
	$('ff-picker-close').addEventListener('click', closePicker);
	$('ff-picker-up').addEventListener('click', function () {
		if (pickerParent !== null) { loadPicker(pickerParent); }
	});
	$('ff-picker-use').addEventListener('click', function () {
		$('ff-music-path').value = pickerPath;
		savePlayerSettings();
		closePicker();
	});
	$('ff-picker').addEventListener('click', function (e) {
		if (e.target === this) { closePicker(); }
	});

	$('ff-copy').addEventListener('click', function () {
		var u = new URL(location.href);
		u.hash = 'album=' + $('ff-album').value + '&year=' + $('ff-year').value
			+ '&month=' + $('ff-month').value + '&fav=' + ($('ff-favonly').checked ? 1 : 0)
			+ '&limit=' + $('ff-limit').value + '&shuffle=' + ($('ff-shuffle').checked ? 1 : 0) + '&autoplay=1';
		var msg = $('ff-psettings-msg');
		function done(txt) { msg.textContent = txt; }
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(u.toString()).then(function () { done('Link del film copiato ✓'); },
				function () { done('Link: ' + u.toString()); });
		} else { done('Link: ' + u.toString()); }
	});

	function applyHash() {
		if (!location.hash || location.hash.length < 2) { return; }
		var h = new URLSearchParams(location.hash.slice(1));
		var album = h.get('album'), year = h.get('year');
		if (album !== null && $('ff-album').querySelector('option[value="' + album + '"]')) { $('ff-album').value = album; }
		if (year !== null && $('ff-year').querySelector('option[value="' + year + '"]')) { $('ff-year').value = year; }
		var month = h.get('month');
		if (month !== null && $('ff-month').querySelector('option[value="' + month + '"]')) { $('ff-month').value = month; }
		if (h.get('fav') === '1') { $('ff-favonly').checked = true; }
		if (h.get('limit') && $('ff-limit').querySelector('option[value="' + h.get('limit') + '"]')) { $('ff-limit').value = h.get('limit'); }
		if (h.get('shuffle') === '1') { $('ff-shuffle').checked = true; }
		if (h.get('autoplay') === '1') { setTimeout(function () { $(h.get('highlights') === '1' ? 'ff-play-hl' : 'ff-play').click(); }, 400); }
	}

	$('ff-exit').addEventListener('click', function (e) { e.stopPropagation(); closePlayer(); });
	$('ff-player').addEventListener('click', function (e) {
		if (e.target.id === 'ff-exit') { return; }
		show(e.clientX > window.innerWidth / 2 ? player.cur + 1 : player.cur - 1);
	});
	document.addEventListener('keydown', function (e) {
		if (!$('ff-lightbox').hidden) {
			if (e.key === 'ArrowRight') { lightNav(1); }
			else if (e.key === 'ArrowLeft') { lightNav(-1); }
			else if (e.key === 'Escape') { $('ff-lightbox').hidden = true; }
			return;
		}
		if (!player.open) { return; }
		if (e.code === 'Space') { e.preventDefault(); togglePause(); }
		else if (e.key === 'ArrowRight') { show(player.cur + 1); }
		else if (e.key === 'ArrowLeft') { show(player.cur - 1); }
		else if (e.key === 'm' || e.key === 'M') { toggleMute(); }
		else if (e.key === 'Escape') { closePlayer(); }
	});
	/* click a progress segment to jump there in the film */
	$('ff-bar').addEventListener('click', function (e) {
		e.stopPropagation();
		var seg = e.target.closest ? e.target.closest('i') : null;
		var i = seg ? player.bars.indexOf(seg) : -1;
		if (i > -1) { show(i); }
	});
	/* reshuffle the running film on the spot */
	$('ff-shuffle-now').addEventListener('click', function (e) {
		e.stopPropagation();
		var photos = player.slides.filter(function (s) { return s.type === 'photo'; });
		var stats = player.slides.filter(function (s) { return s.type === 'stats'; });
		if (photos.length < 2) { return; }
		for (var i = photos.length - 1; i > 0; i--) {
			var j = Math.floor(Math.random() * (i + 1));
			var tmp = photos[i]; photos[i] = photos[j]; photos[j] = tmp;
		}
		buildPlayer(photos.concat(stats), $('ff-ptitle').textContent);
		show(0);
	});
	/* hide cursor + controls while idle (TV mode) */
	$('ff-player').addEventListener('mousemove', function () {
		$('ff-player').classList.remove('ff-idle');
		clearTimeout(idleTimer);
		idleTimer = setTimeout(function () { $('ff-player').classList.add('ff-idle'); }, 2500);
	});
	document.addEventListener('fullscreenchange', function () {
		if (player.open && !document.fullscreenElement) { closePlayer(); }
	});

	/* ---------------- grid + lightbox ---------------- */
	function renderStats(stats) {
		var el = $('ff-filmstats');
		if (!stats || !stats.shown) { el.hidden = true; el.innerHTML = ''; return; }
		el.hidden = false;
		el.innerHTML = '';
		[[stats.shown + ' foto nel film'], [stats.total + ' in archivio'], [stats.months + ' mesi'],
			['Giorno top: ' + stats.top_day], [stats.span]].forEach(function (c) {
			var s = document.createElement('span');
			s.textContent = c[0];
			el.appendChild(s);
		});
	}

	function makeFigure(p, idx) {
		var fig = document.createElement('figure');
		var im = document.createElement('img');
		im.loading = 'lazy'; im.src = p.thumb; im.alt = p.label || '';
		imgFallback(im);
		var cap = document.createElement('figcaption');
		cap.textContent = (p.date || '') + ' · ' + (p.label || '');
		var star = document.createElement('button');
		star.type = 'button';
		star.className = 'ff-star';
		star.dataset.id = String(p.id);
		var on = isFav(p.id);
		star.textContent = on ? '★' : '☆';
		star.classList.toggle('on', on);
		star.title = on ? 'Togli dai preferiti' : 'Aggiungi ai preferiti';
		star.addEventListener('click', function (e) { e.stopPropagation(); toggleFav(p.id); });
		fig.appendChild(im); fig.appendChild(star); fig.appendChild(cap);
		fig.addEventListener('click', function () { openLightbox(idx); });
		return fig;
	}

	function renderGrid(photos, title) {
		var grid = $('ff-grid');
		lastGrid = { photos: (photos || []).slice(), title: title || '' };
		$('ff-gridtitle').textContent = title ? ('📸 ' + title) : 'Le foto del film';
		grid.innerHTML = '';
		if (!photos || !photos.length) {
			grid.innerHTML = '<p class="ff-hint">Nessuna foto con questi filtri.</p>';
			return;
		}
		photos.forEach(function (p, idx) { grid.appendChild(makeFigure(p, idx)); });
	}

	function appendGrid(photos) {
		var grid = $('ff-grid');
		var start = lastGrid.photos.length;
		(photos || []).forEach(function (p, i) {
			lastGrid.photos.push(p);
			grid.appendChild(makeFigure(p, start + i));
		});
	}

	function openLightbox(i) {
		if (!lastGrid.photos.length) { return; }
		lightIdx = ((i % lastGrid.photos.length) + lastGrid.photos.length) % lastGrid.photos.length;
		var p = lastGrid.photos[lightIdx];
		var im = $('ff-lightimg');
		im.src = p.full || p.thumb;
		imgFallback(im);
		$('ff-lightcap').textContent = (p.date || '') + ' · ' + (p.label || '')
			+ ' · ' + (lightIdx + 1) + '/' + lastGrid.photos.length;
		refreshFavMarks();
		$('ff-lightbox').hidden = false;
	}
	function lightNav(d) {
		if ($('ff-lightbox').hidden) { return; }
		openLightbox(lightIdx + d);
	}
	var lbSwiped = false;
	$('ff-lightbox').addEventListener('click', function () {
		if (lbSwiped) { lbSwiped = false; return; }
		$('ff-lightbox').hidden = true;
	});
	$('ff-lightprev').addEventListener('click', function (e) { e.stopPropagation(); lightNav(-1); });
	$('ff-lightnext').addEventListener('click', function (e) { e.stopPropagation(); lightNav(1); });
	$('ff-lightfav').addEventListener('click', function (e) {
		e.stopPropagation();
		var p = lastGrid.photos[lightIdx];
		if (p) { toggleFav(p.id); }
	});
	$('ff-lightdl').addEventListener('click', function (e) {
		e.stopPropagation();
		var p = lastGrid.photos[lightIdx];
		if (!p) { return; }
		var btn = this;
		btn.disabled = true;
		fetch(p.full || p.thumb, { headers: { requesttoken: token } }).then(function (r) {
			if (!r.ok) { throw new Error('HTTP ' + r.status); }
			return r.blob();
		}).then(function (blob) {
			var a = document.createElement('a');
			a.href = URL.createObjectURL(blob);
			a.download = p.label || ('fotofilm-' + p.id + '.jpg');
			document.body.appendChild(a);
			a.click();
			a.remove();
			setTimeout(function () { URL.revokeObjectURL(a.href); }, 10000);
			btn.disabled = false;
		}).catch(function (err) {
			btn.disabled = false;
			banner('Download non riuscito: ' + err.message);
		});
	});
	var lbTouchX = null;
	$('ff-lightbox').addEventListener('touchstart', function (e) {
		lbTouchX = e.touches[0].clientX;
	}, { passive: true });
	$('ff-lightbox').addEventListener('touchend', function (e) {
		if (lbTouchX === null) { return; }
		var dx = e.changedTouches[0].clientX - lbTouchX;
		lbTouchX = null;
		if (Math.abs(dx) > 50) {
			lbSwiped = true;
			lightNav(dx < 0 ? 1 : -1);
			setTimeout(function () { lbSwiped = false; }, 400);
		}
	}, { passive: true });

	/* photos load on their own: scroll down and browse, no play needed.
	   Paged gallery: first page on selection change, then infinite scroll. */
	var gridOffset = 0, gridTotal = 0, gridLoading = false, gridDone = false;
	function gridChips() {
		var el = $('ff-filmstats');
		el.hidden = false;
		el.innerHTML = '';
		[[gridOffset + ' foto mostrate'], [gridTotal + ' in archivio']].forEach(function (c) {
			var s = document.createElement('span');
			s.textContent = c[0];
			el.appendChild(s);
		});
		$('ff-more').hidden = gridDone;
	}
	function loadGrid(reset) {
		if (gridLoading) { return Promise.resolve(); }
		if (reset === undefined || reset === null) { reset = true; }
		if (reset) { gridOffset = 0; gridDone = false; }
		if (gridDone) { return Promise.resolve(); }
		gridLoading = true;
		var grid = $('ff-grid');
		if (reset) {
			grid.innerHTML = '';
			for (var i = 0; i < 12; i++) {
				var sk = document.createElement('div');
				sk.className = 'ff-skel';
				grid.appendChild(sk);
			}
			$('ff-filmstats').hidden = true;
			lastGrid = { photos: [], title: '' };
		}
		var q = 'api/photos?album=' + encodeURIComponent($('ff-album').value)
			+ '&year=' + encodeURIComponent($('ff-year').value)
			+ '&month=' + encodeURIComponent($('ff-month').value)
			+ '&favorites=' + ($('ff-favonly').checked ? 1 : 0)
			+ '&offset=' + gridOffset + '&limit=' + encodeURIComponent($('ff-limit').value);
		return api(q).then(function (r) {
			var photos = r.photos || [];
			gridTotal = r.total || 0;
			if (reset) {
				renderGrid(photos, r.mode === 'real' ? 'Biblioteca fotografica' : 'Le foto del film');
			} else {
				appendGrid(photos);
			}
			gridOffset += photos.length;
			gridDone = photos.length === 0 || gridOffset >= gridTotal;
			gridChips();
			if (r.message) { banner(r.message); }
		}).catch(function (e) {
			if (reset) {
				grid.innerHTML = '<p class="ff-hint">Foto non caricate: ' + escapeHtml(e.message) + '</p>';
			}
			gridDone = true;
			$('ff-more').hidden = true;
		}).then(function () { gridLoading = false; });
	}
	function loadGridDebounced() {
		clearTimeout(gridTimer);
		gridTimer = setTimeout(function () { loadGrid(true); }, 350);
	}
	$('ff-album').addEventListener('change', loadGridDebounced);
	$('ff-year').addEventListener('change', loadGridDebounced);
	$('ff-month').addEventListener('change', loadGridDebounced);
	$('ff-favonly').addEventListener('change', function () { loadGrid(true); });
	$('ff-limit').addEventListener('change', loadGridDebounced);
	$('ff-more').addEventListener('click', function () { loadGrid(false); });
	function scrollToGrid() {
		var el = $('ff-gridwrap');
		if (scroller && scroller.scrollTo) {
			var top = el.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop - 12;
			scroller.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
		} else {
			el.scrollIntoView({ behavior: 'smooth' });
		}
	}
	$('ff-togrid').addEventListener('click', scrollToGrid);
	$('ff-togrid-float').addEventListener('click', scrollToGrid);
	/* floating shortcuts once scrolled down into the gallery */
	var floatBar = $('ff-floatbar'), gridInView = false;
	function updateFloatBar() {
		var top = scroller ? scroller.scrollTop : (window.pageYOffset || document.documentElement.scrollTop || 0);
		floatBar.hidden = top < 480;
		/* the floating "go to photos" button would cover the form at the top */
		$('ff-togrid-float').hidden = gridInView || top < 200;
	}
	if (scroller) { scroller.addEventListener('scroll', updateFloatBar, { passive: true }); }
	window.addEventListener('scroll', updateFloatBar, { passive: true });
	$('ff-floatplay').addEventListener('click', function () { $('ff-play').click(); });
	$('ff-floatup').addEventListener('click', function () {
		if (scroller && scroller.scrollTo) { scroller.scrollTo({ top: 0, behavior: 'smooth' }); }
		else if (scroller) { scroller.scrollTop = 0; }
		else { window.scrollTo({ top: 0, behavior: 'smooth' }); }
	});
	/* infinite scroll: load the next page when the sentinel approaches */
	if ('IntersectionObserver' in window) {
		var ioRoot = { root: scroller || null };
		new IntersectionObserver(function (entries) {
			if (entries[0].isIntersecting) { loadGrid(false); }
		}, Object.assign({ rootMargin: '700px' }, ioRoot)).observe($('ff-grid-sentinel'));
		new IntersectionObserver(function (entries) {
			gridInView = entries[0].isIntersecting;
			updateFloatBar();
		}, Object.assign({ threshold: 0.02 }, ioRoot)).observe($('ff-gridwrap'));
	}

	/* ---------------- play ---------------- */
	var playHighlights = false;
	$('ff-play-hl').addEventListener('click', function () { playHighlights = true; $('ff-play').click(); });
	$('ff-play').addEventListener('click', function () {
		var btn = this;
		btn.disabled = true;
		readControls();
		var hl = playHighlights ? 1 : 0;
		playHighlights = false;
		var q = 'api/film?album=' + encodeURIComponent($('ff-album').value)
			+ '&year=' + encodeURIComponent($('ff-year').value)
			+ '&month=' + encodeURIComponent($('ff-month').value)
			+ '&favorites=' + ($('ff-favonly').checked ? 1 : 0)
			+ '&limit=' + encodeURIComponent(PSET.limit)
			+ '&shuffle=' + (PSET.shuffle ? 1 : 0)
			+ '&highlights=' + hl;
		api(q).then(function (r) {
			renderGrid(r.photos, r.title);
			renderStats(r.stats);
			buildPlayer(r.slides || [], r.title || 'FotoFilm');
			if (r.message) { banner(r.message); }
			player.open = true;
			player.playing = true;
			$('ff-paused').style.display = 'none';
			$('ff-player').hidden = false;
			var el = $('ff-player');
			if (el.requestFullscreen) { el.requestFullscreen().catch(function () {}); }
			startMusic();
			show(0);
		}).catch(function (e) {
			banner('Film non creato: ' + e.message);
		}).then(function () { btn.disabled = false; });
	});

	/* wheel / trackpad / swipe navigate the film, like scrolling through photos */
	var wheelLock = false, touchX = null;
	$('ff-player').addEventListener('wheel', function (e) {
		if (wheelLock) { return; }
		if (e.deltaY > 30) { wheelLock = true; show(player.cur + 1); setTimeout(function () { wheelLock = false; }, 350); }
		else if (e.deltaY < -30) { wheelLock = true; show(player.cur - 1); setTimeout(function () { wheelLock = false; }, 350); }
	}, { passive: true });
	$('ff-player').addEventListener('touchstart', function (e) {
		touchX = e.touches[0].clientX;
	}, { passive: true });
	$('ff-player').addEventListener('touchend', function (e) {
		if (touchX === null) { return; }
		var dx = e.changedTouches[0].clientX - touchX;
		touchX = null;
		if (dx < -50) { show(player.cur + 1); }
		else if (dx > 50) { show(player.cur - 1); }
	}, { passive: true });
	$('ff-gallerybtn').addEventListener('click', function (e) {
		e.stopPropagation();
		closePlayer();
		setTimeout(scrollToGrid, 60);
	});

	fillYears();
	fillMonths();
	updateFloatBar();
	/* independent loads in parallel: a slow settings/status/albums response
	   must never block the photo gallery from appearing */
	loadPlayerSettings();
	loadStatus();
	loadFavorites();
	loadAlbums().then(function () {
		applyHash();
		if (location.hash.indexOf('autoplay=1') < 0) { loadGrid(true); }
	});
})();
