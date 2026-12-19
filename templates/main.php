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
<div id="fotofilm-root" data-requesttoken="<?php p($_['requesttoken'] ?? ''); ?>">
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
			<button id="ff-play" class="primary ff-playbtn">▶ Guarda il film</button>
			<button id="ff-settings-toggle" class="ff-ghostbtn">⚙️ Synology</button>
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
		<div id="ff-grid" class="ff-grid"><p class="ff-hint">Premi “Guarda il film”: qui compariranno le foto dell'album scelto.</p></div>
	</section>

	<div id="ff-player" class="ff-player" hidden>
		<div id="ff-bar"></div>
		<div id="ff-stage"></div>
		<div id="ff-ptitle"></div>
		<button id="ff-exit" title="Esci (Esc)">✕</button>
		<div id="ff-paused">⏸</div>
		<div id="ff-phint">Spazio = pausa · ← → = scorri · Esc = chiudi</div>
	</div>

	<div id="ff-lightbox" class="ff-lightbox" hidden>
		<img id="ff-lightimg" alt="">
		<div id="ff-lightcap"></div>
	</div>
</div>
