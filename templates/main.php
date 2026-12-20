<?php
declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
use OCP\Util;

/** @var array{requesttoken?:string} $_ */
Util::addScript('fotofilm', 'fotofilm');
Util::addStyle('fotofilm', 'fotofilm');
?>
<div id="fotofilm-root" data-requesttoken="<?php p($_['requesttoken'] ?? ''); ?>" data-musicurl="<?php p($_['musicurl'] ?? ''); ?>">
	<header class="ff-hero">
		<div>
			<h1>🎬 FotoFilm</h1>
			<p class="ff-sub">Il film della tua famiglia, dalle foto di <strong>Synology Photos</strong> — senza copiare nulla in Nextcloud.</p>
		</div>
		<div id="ff-status" class="ff-pill ff-pill--wait">Connessione…</div>
	</header>

	<div id="ff-banner" class="ff-banner" hidden></div>

	<section class="ff-card">
		<div class="ff-row">
			<label>Album
				<select id="ff-album"><option value="0">Caricamento album…</option></select>
			</label>
			<label>Anno
				<select id="ff-year"></select>
			</label>
			<label>Mese
				<select id="ff-month"><option value="0">Tutti i mesi</option></select>
			</label>
			<button id="ff-play" class="primary ff-playbtn">▶ Guarda il film</button>
			<button id="ff-play-hl" class="ff-ghostbtn" title="Montaggio automatico dei momenti migliori dell’anno">✨ Momenti salienti</button>
			<button id="ff-settings-toggle" class="ff-ghostbtn">⚙️ Synology</button>
		</div>

		<div class="ff-row ff-controls2">
			<label>Foto nel film
				<select id="ff-limit">
					<option value="12">12</option><option value="24">24</option>
					<option value="48" selected>48</option><option value="96">96</option><option value="150">150</option>
				</select>
			</label>
			<label>Secondi per foto
				<select id="ff-seconds">
					<option value="2">2</option><option value="3.5" selected>3,5</option>
					<option value="5">5</option><option value="8">8</option>
				</select>
			</label>
			<label>Adattamento
				<select id="ff-fit">
					<option value="contain" selected>Foto intera</option>
					<option value="cover">Schermo pieno</option>
				</select>
			</label>
			<label>Musica
				<select id="ff-music">
					<option value="builtin" selected>Integrata</option>
					<option value="custom">Un mio file</option>
					<option value="folder">Cartella (playlist)</option>
					<option value="none">Nessuna</option>
				</select>
			</label>
			<label id="ff-musicpath-wrap" hidden><span id="ff-musicpath-label">File audio in Nextcloud</span>
				<input id="ff-music-path" type="text" list="ff-music-files" placeholder="Music/brano.mp3">
				<datalist id="ff-music-files"></datalist>
				<button type="button" id="ff-music-pick">📂 Scegli…</button>
			</label>
			<label id="ff-musictrack-wrap" hidden>Traccia integrata
				<select id="ff-music-track">
					<option value="calm" selected>Calma</option>
					<option value="happy">Allegra</option>
					<option value="night">Notturna</option>
				</select>
			</label>
			<label class="ff-check"><input type="checkbox" id="ff-zoom"> Zoom lento</label>
			<label class="ff-check"><input type="checkbox" id="ff-shuffle"> Ordine casuale</label>
			<label class="ff-check"><input type="checkbox" id="ff-favonly"> ⭐ Solo preferiti</label>
			<button type="button" id="ff-copy">🔗 Copia link film</button>
			<button type="button" id="ff-togrid">⬇ Vedi le foto</button>
			<span id="ff-psettings-msg" class="ff-hint"></span>
		</div>

		<form id="ff-settings" class="ff-settings" hidden>
			<p class="ff-hint">Collega il tuo NAS Synology: l'indirizzo deve essere raggiungibile da questo server Nextcloud
				(IP locale solo se Nextcloud è in casa, altrimenti DDNS o QuickConnect, es. <code>tuonome.direct.quickconnect.to</code>, porta 5001).
				La password resta sul server, per il tuo utente, e non viene mai mostrata.</p>
			<div class="ff-row">
				<label>Indirizzo NAS <input id="ff-host" type="text" placeholder="192.168.1.88" autocomplete="off"></label>
				<label class="ff-port">Porta <input id="ff-port" type="number" value="5000" min="1" max="65535"></label>
				<label>Utente DSM <input id="ff-user" type="text" placeholder="Samuel" autocomplete="username"></label>
				<label>Password <input id="ff-pass" type="password" placeholder="•••••••• (vuota = invariata)" autocomplete="current-password"></label>
			</div>
			<div class="ff-row">
				<button type="submit" class="primary">Salva e collega</button>
				<span id="ff-settings-msg" class="ff-hint"></span>
			</div>
		</form>
	</section>

	<section id="ff-gridwrap">
		<h2 id="ff-gridtitle">Le foto del film</h2>
		<div id="ff-filmstats" class="ff-filmstats" hidden></div>
		<div id="ff-grid" class="ff-grid"><p class="ff-hint">Scorri qui per vedere le foto dell'album e dell'anno scelti, senza premere play.</p></div>
		<div id="ff-grid-sentinel"></div>
		<p style="text-align:center"><button type="button" id="ff-more" hidden>Mostra altre foto</button></p>
	</section>

	<button type="button" id="ff-togrid-float" class="ff-togrid-float" hidden>⬇ Foto</button>
	<div id="ff-floatbar" class="ff-floatbar" hidden>
		<button type="button" id="ff-floatplay" title="Avvia il film">▶ Film</button>
		<button type="button" id="ff-floatup" title="Torna in cima">⬆ Su</button>
	</div>

	<div id="ff-player" class="ff-player" hidden>
		<audio id="ff-audio" loop preload="none"></audio>
		<div id="ff-bar"></div>
		<div id="ff-stage"></div>
		<div id="ff-ptitle"></div>
		<button id="ff-gallerybtn" title="Vai alla galleria">🖼</button>
		<button id="ff-mute" title="Silenzia (M)">🔊</button>
		<button id="ff-shuffle-now" title="Mescola ora">🔀</button>
		<button id="ff-exit" title="Esci (Esc)">✕</button>
		<div id="ff-paused">⏸</div>
		<div id="ff-phint">Spazio = pausa · ← → = scorri · M = audio · Esc = chiudi</div>
	</div>

	<div id="ff-picker" class="ff-picker" hidden>
		<div class="ff-picker-card">
			<div class="ff-picker-head">
				<strong id="ff-picker-title">Scegli cartella</strong>
				<button type="button" id="ff-picker-close" title="Chiudi">✕</button>
			</div>
			<div id="ff-picker-crumb" class="ff-hint"></div>
			<div id="ff-picker-list"></div>
			<div class="ff-picker-foot">
				<button type="button" id="ff-picker-up">⬆ Cartella sopra</button>
				<span class="ff-hint">Clicca una cartella per aprirla</span>
				<button type="button" id="ff-picker-use" class="primary">Usa questa cartella</button>
			</div>
		</div>
	</div>

	<div id="ff-lightbox" class="ff-lightbox" hidden>
		<button id="ff-lightfav" class="ff-lightbtn" title="Aggiungi ai preferiti">☆</button>
		<button id="ff-lightdl" class="ff-lightbtn" title="Scarica foto">⬇</button>
		<button id="ff-lightprev" class="ff-lightnav ff-lightnav--prev" title="Foto precedente">‹</button>
		<img id="ff-lightimg" alt="">
		<button id="ff-lightnext" class="ff-lightnav ff-lightnav--next" title="Foto successiva">›</button>
		<div id="ff-lightcap"></div>
	</div>
</div>
