<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Controller;

use OCA\FotoFilm\AppInfo\Application;
use OCA\FotoFilm\Service\ConfigService;
use OCA\FotoFilm\Service\SlidesBuilder;
use OCA\FotoFilm\Service\SynoClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\File as NcFile;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Http\Client\IClientService;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

class ApiController extends Controller {
	private const DEMO_LABELS = [
		1 => 'Prima neve', 2 => 'Primi fiori', 3 => 'La torta di compleanno',
		4 => 'Pasqua in giardino', 5 => 'Gita al lago', 6 => 'Estate dai nonni',
		7 => 'Mare!', 8 => 'Notte di stelle', 9 => 'Raccolta delle mele',
		10 => 'Halloween', 11 => 'Autunno in famiglia', 12 => 'Natale in famiglia',
	];

	public function __construct(
		IRequest $request,
		private IUserSession $userSession,
		private IConfig $config,
		private IClientService $http,
		private IURLGenerator $urls,
		private LoggerInterface $logger,
		private ICacheFactory $cacheFactory,
		private IRootFolder $rootFolder,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return (string)$this->userSession->getUser()?->getUID();
	}

	private function cfg(): ConfigService {
		return new ConfigService($this->config);
	}

	private function client(string $uid): SynoClient {
		$c = $this->cfg()->get($uid);
		return new SynoClient($this->http, $c['host'], $c['port'], $c['user'], $c['pass'],
			null, $this->cfg()->getSid($uid), $this->cfg()->getDid($uid));
	}

	private function rememberSession(string $uid, SynoClient $client): void {
		$cfg = $this->cfg();
		$sid = $client->knownSid();
		if ($sid !== null && $sid !== '') {
			$cfg->setSid($uid, $sid);
		}
		$did = $client->knownDid();
		if ($did !== null && $did !== '') {
			$cfg->setDid($uid, $did);
		}
	}

	/** Anti-autoblock pause message, or null when a DSM login may be attempted. */
	private function backoffMessage(string $uid): ?string {
		$seconds = $this->cfg()->loginBackoffSeconds($uid);
		if ($seconds <= 0) {
			return null;
		}
		return "Login Synology in pausa per {$seconds}s dopo tentativi falliti (protezione anti-blocco DSM): "
			. 'controlla la password DSM in ⚙️ Synology. L\'app non ritenta automaticamente, '
			. 'così il tuo IP non finisce nel blocco automatico di DSM.';
	}

	private function noteLoginFailure(string $uid, \Throwable $e): void {
		if (str_contains($e->getMessage(), 'Login Synology fallito')) {
			$this->cfg()->recordLoginFailure($uid);
		}
	}

	private function clearLoginFailures(string $uid): void {
		$this->cfg()->clearLoginFailures($uid);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function status(): JSONResponse {
		$uid = $this->uid();
		$c = $this->cfg()->get($uid);
		$base = ['configured' => $this->cfg()->configured($uid),
			'host' => $c['host'], 'port' => $c['port'], 'user' => $c['user']];
		if (!$base['configured']) {
			return new JSONResponse($base + ['mode' => 'demo', 'reachable' => false,
				'message' => 'Nessun NAS collegato: stai guardando il film demo. Aggiungi il tuo Synology nelle impostazioni qui sopra.']);
		}
		$backoff = $this->backoffMessage($uid);
		if ($backoff !== null) {
			return new JSONResponse($base + ['mode' => 'demo', 'reachable' => false, 'message' => $backoff]);
		}
		try {
			$client = $this->client($uid);
			$albums = $client->albums();
			$this->rememberSession($uid, $client);
			$normal = count(array_filter($albums, fn ($a) => $a['type'] === 'normal'));
			$timeline = $client->timelineTotal();
			$message = 'Synology Photos collegato: ' . $normal . ' album';
			if ($timeline > 0) {
				$message .= ' · Timeline con ' . $timeline . ' foto';
			}
			$message .= '.';
			$this->clearLoginFailures($uid);
			return new JSONResponse($base + ['mode' => 'real', 'reachable' => true,
				'albums' => count($albums),
				'message' => $message]);
		} catch (\Throwable $e) {
			$this->noteLoginFailure($uid, $e);
			$this->logger->warning('FotoFilm: NAS non raggiungibile', ['exception' => $e]);
			return new JSONResponse($base + ['mode' => 'demo', 'reachable' => false,
				'message' => 'NAS non raggiungibile dal server (' . $this->short($e->getMessage()) . '). '
					. 'Serve un indirizzo che il server Nextcloud può raggiungere: IP della LAN solo se Nextcloud è in casa, '
					. 'oppure DDNS / QuickConnect. Intanto vedi la demo.'], Http::STATUS_OK);
		}
	}

	#[NoAdminRequired]
	public function settings(string $host = '', int $port = 5000, string $user = '', #[SensitiveParameter] string $pass = ''): JSONResponse {
		$uid = $this->uid();
		$cfg = $this->cfg();
		$v = $cfg->validatedValues($uid, $host, $port, $user);
		if ($v['error'] !== null) {
			return new JSONResponse(['error' => $v['error']], Http::STATUS_BAD_REQUEST);
		}
		// Test the candidate connection BEFORE saving anything: a typo'd
		// password must never overwrite a previously working one (that is
		// how DSM autoblock incidents start).
		$old = $cfg->get($uid);
		$candidatePass = $pass !== '' ? $pass : $old['pass'];
		$sameEndpoint = $v['host'] === $old['host'] && $v['port'] === $old['port'] && $v['user'] === $old['user'];
		// A changed password must be proven with a FRESH login: reusing the
		// cached DSM session would let a wrong password pass the test.
		$reuseSession = $sameEndpoint && $pass === '';
		$test = new SynoClient($this->http, $v['host'], $v['port'], $v['user'], $candidatePass, null,
			$reuseSession ? $cfg->getSid($uid) : null,
			$reuseSession ? $cfg->getDid($uid) : null);
		try {
			$test->albums();
		} catch (\Throwable $e) {
			$this->noteLoginFailure($uid, $e);
			$this->logger->warning('FotoFilm: impostazioni non salvate, test DSM fallito', ['exception' => $e]);
			return new JSONResponse(['error' => 'Impostazioni NON salvate: ' . $this->short($e->getMessage())
				. ' — controlla indirizzo e password DSM. La password salvata prima resta quella precedente.'],
				Http::STATUS_BAD_REQUEST);
		}
		$err = $cfg->save($uid, $v['host'], $v['port'], $v['user'], $pass);
		if ($err !== null) {
			return new JSONResponse(['error' => $err], Http::STATUS_BAD_REQUEST);
		}
		$this->rememberSession($uid, $test);
		$this->clearLoginFailures($uid);
		return $this->status();
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function albums(): JSONResponse {
		$uid = $this->uid();
		if (!$this->cfg()->configured($uid)) {
			return new JSONResponse(['mode' => 'demo', 'albums' => $this->demoAlbums()]);
		}
		$backoff = $this->backoffMessage($uid);
		if ($backoff !== null) {
			return new JSONResponse(['mode' => 'demo', 'albums' => $this->demoAlbums(), 'message' => $backoff]);
		}
		try {
			$client = $this->client($uid);
			$albums = array_values(array_filter($client->albums(), fn ($a) => $a['type'] === 'normal'));
			$this->rememberSession($uid, $client);
			usort($albums, fn ($a, $b) => $b['item_count'] <=> $a['item_count']);
			$timeline = ['id' => 0, 'name' => 'Timeline — tutte le foto',
				'item_count' => $client->timelineTotal(), 'type' => 'timeline'];
			// Timeline first: most libraries live in folders (MobileBackup), not in hand-made albums.
			$this->clearLoginFailures($uid);
			return new JSONResponse(['mode' => 'real', 'albums' => [$timeline, ...$albums]]);
		} catch (\Throwable $e) {
			$this->noteLoginFailure($uid, $e);
			$this->logger->warning('FotoFilm: album non caricati', ['exception' => $e]);
			return new JSONResponse(['mode' => 'demo', 'albums' => $this->demoAlbums(),
				'message' => $this->short($e->getMessage())]);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function film(int $album = 0, int $year = 0, int $limit = 48, int $shuffle = 0): JSONResponse {
		$uid = $this->uid();
		$limit = max(6, min(120, $limit));
		if (!$this->cfg()->configured($uid)) {
			return new JSONResponse($this->demoFilm($year, $limit, 'demo'));
		}
		$backoff = $this->backoffMessage($uid);
		if ($backoff !== null) {
			$r = $this->demoFilm($year, $limit, 'demo:backoff');
			$r['message'] = $backoff;
			return new JSONResponse($r);
		}
		try {
			$client = $this->client($uid);
			if ($album === 0) {
				// Timeline: whole library from the folder tree (no hand-made albums needed).
				// Walking the tree over a tunnel takes seconds on big libraries, so the
				// collected item list is cached locally for an hour (per user + year).
				$cache = $this->cacheFactory->createLocal('fotofilm_timeline');
				$cacheKey = $uid . '_' . ($year > 0 ? $year : 0);
				$items = $cache->get($cacheKey);
				if (!is_array($items)) {
					$items = $client->timelineItems(1500, $year > 0 ? $year : null);
					$cache->set($cacheKey, $items, 3600);
				}
				$this->rememberSession($uid, $client);
				if ($year > 0) {
					$items = array_values(array_filter($items,
						fn ($i) => (int)date('Y', $i['time']) === $year));
				}
				$total = $client->timelineTotal($year > 0 ? $year : null) ?: count($items);
				$picked = SlidesBuilder::sampleEven($items, $limit);
				if ($shuffle === 1) {
					shuffle($picked);
				}
				$built = SlidesBuilder::build($picked, function (array $it): string {
					return $this->urls->linkToRoute('fotofilm.api.thumb',
						['id' => $it['id'], 'ck' => $it['cache_key'], 'size' => 'xl']);
				}, $total, $shuffle !== 1);
				$this->clearLoginFailures($uid);
				return new JSONResponse([
					'mode' => 'real',
					'title' => 'Timeline Synology' . ($year > 0 ? ' · ' . $year : ''),
					'slides' => $built['slides'],
					'stats' => $built['stats'],
					'photos' => array_map(fn ($i) => [
						'id' => $i['id'],
						'label' => $i['filename'],
						'date' => date('j/n/Y', $i['time']),
						'thumb' => $this->urls->linkToRoute('fotofilm.api.thumb',
							['id' => $i['id'], 'ck' => $i['cache_key'], 'size' => 'm']),
						'full' => $this->urls->linkToRoute('fotofilm.api.thumb',
							['id' => $i['id'], 'ck' => $i['cache_key'], 'size' => 'xl']),
					], $picked),
				]);
			}
			$albums = array_values(array_filter($client->albums(), fn ($a) => $a['type'] === 'normal'));
			$this->rememberSession($uid, $client);
			if ($albums === []) {
				return new JSONResponse($this->demoFilm($year, $limit, 'demo:noalbums'));
			}
			$chosen = null;
			foreach ($albums as $a) {
				if ($a['id'] === $album) {
					$chosen = $a;
					break;
				}
			}
			$chosen ??= $albums[0];
			$items = $client->albumItems($chosen['id']);
			$this->rememberSession($uid, $client);
			if ($year > 0) {
				$items = array_values(array_filter($items,
					fn ($i) => (int)date('Y', $i['time']) === $year));
			}
			$total = $chosen['item_count'] > 0 ? $chosen['item_count'] : count($items);
			$picked = SlidesBuilder::sampleEven($items, $limit);
			$built = SlidesBuilder::build($picked, function (array $it): string {
				return $this->urls->linkToRoute('fotofilm.api.thumb',
					['id' => $it['id'], 'ck' => $it['cache_key'], 'size' => 'xl']);
			}, $total, $shuffle !== 1);
			$this->clearLoginFailures($uid);
			return new JSONResponse([
				'mode' => 'real',
				'title' => trim($chosen['name'] . ($year > 0 ? ' · ' . $year : '')),
				'slides' => $built['slides'],
				'stats' => $built['stats'],
				'photos' => array_map(fn ($i) => [
					'id' => $i['id'],
					'label' => $i['filename'],
					'date' => date('j/n/Y', $i['time']),
					'thumb' => $this->urls->linkToRoute('fotofilm.api.thumb',
						['id' => $i['id'], 'ck' => $i['cache_key'], 'size' => 'm']),
					'full' => $this->urls->linkToRoute('fotofilm.api.thumb',
						['id' => $i['id'], 'ck' => $i['cache_key'], 'size' => 'xl']),
				], $picked),
			]);
		} catch (\Throwable $e) {
			$this->noteLoginFailure($uid, $e);
			$this->logger->warning('FotoFilm: film non creato dal NAS', ['exception' => $e]);
			$r = $this->demoFilm($year, $limit, 'demo:error');
			$r['message'] = 'NAS non raggiungibile: ' . $this->short($e->getMessage());
			return new JSONResponse($r);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function thumb(int $id, string $ck = '', string $size = 'xl'): DataDisplayResponse|JSONResponse {
		$uid = $this->uid();
		if (!preg_match('/^\d+_\d+$/', $ck)) {
			return new JSONResponse(['error' => 'cache_key non valido'], Http::STATUS_BAD_REQUEST);
		}
		$backoff = $this->backoffMessage($uid);
		if ($backoff !== null) {
			return new JSONResponse(['error' => $backoff], Http::STATUS_SERVICE_UNAVAILABLE);
		}
		try {
			$client = $this->client($uid);
			$thumb = $client->thumbnailBytes($id, $ck, $size === 'm' ? 'm' : 'xl');
			$this->rememberSession($uid, $client);
			$this->clearLoginFailures($uid);
			$r = new DataDisplayResponse($thumb['data']);
			$r->addHeader('Content-Type', $thumb['mime']);
			$r->addHeader('Cache-Control', 'private, max-age=86400');
			return $r;
		} catch (\Throwable $e) {
			$this->noteLoginFailure($uid, $e);
			$this->logger->warning('FotoFilm: anteprima fallita', ['exception' => $e]);
			return new JSONResponse(['error' => $this->short($e->getMessage())], Http::STATUS_BAD_GATEWAY);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function playerSettingsGet(): JSONResponse {
		$s = $this->cfg()->getPlayerSettings($this->uid());
		$s['music_url'] = $this->urls->linkToRoute('fotofilm.page.music');
		// audio files in the user's own Nextcloud files (for the music picker suggestions)
		try {
			$budget = 3000;
			$s['music_files'] = $this->collectAudio($this->rootFolder->getUserFolder($this->uid()), '', 0, $budget);
		} catch (\Throwable) {
			$s['music_files'] = [];
		}
		return new JSONResponse($s);
	}

	/** Audio files inside one of the user's folders (film playlist source). */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function musicList(string $path = ''): JSONResponse {
		$uid = $this->uid();
		$path = trim(str_replace('\\', '/', $path), '/');
		if (in_array('..', explode('/', $path), true)) {
			return new JSONResponse(['error' => 'Percorso non valido'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$node = $path === '' ? $this->rootFolder->getUserFolder($uid) : $this->rootFolder->getUserFolder($uid)->get($path);
		} catch (NotFoundException) {
			return new JSONResponse(['error' => 'Cartella non trovata: ' . $path], Http::STATUS_NOT_FOUND);
		}
		if ($node instanceof NcFile) {
			return new JSONResponse(['files' => [$path]]);
		}
		if (!$node instanceof \OCP\Files\Folder) {
			return new JSONResponse(['files' => []]);
		}
		$budget = 3000;
		return new JSONResponse(['files' => $this->collectAudio($node, $path, 0, $budget)]);
	}

	/**
	 * Folder-picker data for the music chooser: subfolders + audio files
	 * directly inside one of the user's folders.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function musicPicker(string $path = ''): JSONResponse {
		$uid = $this->uid();
		$path = trim(str_replace('\\', '/', $path), '/');
		if ($path !== '' && in_array('..', explode('/', $path), true)) {
			return new JSONResponse(['error' => 'Percorso non valido'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$folder = $path === '' ? $this->rootFolder->getUserFolder($uid) : $this->rootFolder->getUserFolder($uid)->get($path);
		} catch (NotFoundException) {
			return new JSONResponse(['error' => 'Cartella non trovata: ' . $path], Http::STATUS_NOT_FOUND);
		}
		if (!$folder instanceof \OCP\Files\Folder) {
			return new JSONResponse(['error' => 'Non è una cartella: ' . $path], Http::STATUS_BAD_REQUEST);
		}
		$folders = [];
		$files = [];
		foreach ($folder->getDirectoryListing() as $child) {
			$childRel = $path === '' ? $child->getName() : $path . '/' . $child->getName();
			if ($child instanceof \OCP\Files\Folder) {
				$folders[] = ['name' => $child->getName(), 'path' => $childRel];
			} elseif ($child instanceof NcFile) {
				$ext = strtolower(pathinfo($child->getName(), PATHINFO_EXTENSION));
				$mime = (string)$child->getMimeType();
				if (str_starts_with($mime, 'audio/') || in_array($ext, ['mp3', 'm4a', 'aac', 'ogg', 'wav', 'opus', 'flac'], true)) {
					$files[] = $childRel;
				}
			}
			if (count($folders) + count($files) > 500) {
				break;
			}
		}
		$byName = fn ($a, $b) => strnatcasecmp($a['name'], $b['name']);
		usort($folders, $byName);
		sort($files, SORT_NATURAL | SORT_FLAG_CASE);
		return new JSONResponse([
			'path' => $path,
			'parent' => $path === '' ? null : (str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : ''),
			'folders' => $folders,
			'files' => $files,
		]);
	}

	/**
	 * Recursively collect audio file paths (relative to the user root),
	 * bounded by $budget visited nodes.
	 * @return string[]
	 */
	private function collectAudio(\OCP\Files\Node $node, string $rel, int $depth, int &$budget): array {
		$out = [];
		if ($budget-- <= 0 || $depth > 5) {
			return $out;
		}
		if ($node instanceof NcFile) {
			$ext = strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION));
			$mime = (string)$node->getMimeType();
			if (str_starts_with($mime, 'audio/') || in_array($ext, ['mp3', 'm4a', 'aac', 'ogg', 'wav', 'opus', 'flac'], true)) {
				$out[] = $rel;
			}
			return $out;
		}
		if ($node instanceof \OCP\Files\Folder) {
			foreach ($node->getDirectoryListing() as $child) {
				$childRel = $rel === '' ? $child->getName() : $rel . '/' . $child->getName();
				$out = array_merge($out, $this->collectAudio($child, $childRel, $depth + 1, $budget));
				if ($budget <= 0) {
					break;
				}
			}
		}
		sort($out, SORT_NATURAL | SORT_FLAG_CASE);
		return $out;
	}

	#[NoAdminRequired]
	public function playerSettingsSet(): JSONResponse {
		$in = [];
		foreach (['limit', 'seconds', 'zoom', 'fit', 'shuffle', 'music', 'music_path'] as $k) {
			$v = $this->request->getParam($k);
			if ($v !== null) {
				$in[$k] = $v;
			}
		}
		$s = $this->cfg()->savePlayerSettings($this->uid(), $in);
		$s['music_url'] = $this->urls->linkToRoute('fotofilm.page.music');
		return new JSONResponse($s);
	}

	/** Stream a user-chosen audio file from their own Nextcloud files (film music). */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function music(string $path = ''): DataDisplayResponse|JSONResponse {
		$uid = $this->uid();
		$path = trim(str_replace('\\', '/', $path), '/');
		if ($path === '' || in_array('..', explode('/', $path), true)) {
			return new JSONResponse(['error' => 'Percorso audio non valido'], Http::STATUS_BAD_REQUEST);
		}
		try {
			$file = $this->rootFolder->getUserFolder($uid)->get($path);
		} catch (NotFoundException) {
			return new JSONResponse(['error' => 'File audio non trovato in Nextcloud: ' . $path], Http::STATUS_NOT_FOUND);
		}
		if (!$file instanceof NcFile) {
			return new JSONResponse(['error' => 'Non è un file: ' . $path], Http::STATUS_BAD_REQUEST);
		}
		$mime = (string)$file->getMimeType();
		$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
		if (!str_starts_with($mime, 'audio/') && !in_array($ext, ['mp3', 'm4a', 'aac', 'ogg', 'wav', 'opus'], true)) {
			return new JSONResponse(['error' => 'Non è un file audio: ' . $path], Http::STATUS_BAD_REQUEST);
		}
		$r = new DataDisplayResponse($file->getContent());
		$r->addHeader('Content-Type', $mime !== '' && $mime !== 'application/octet-stream' ? $mime : 'audio/mpeg');
		$r->addHeader('Cache-Control', 'private, max-age=3600');
		return $r;
	}

	/** @return array<int,array{id:int,name:string,item_count:int,type:string}> */
	private function demoAlbums(): array {
		$y = (int)date('Y');
		return [
			['id' => 1, 'name' => 'Foto di famiglia ' . $y, 'item_count' => 1284, 'type' => 'normal'],
			['id' => 2, 'name' => 'Viaggi', 'item_count' => 642, 'type' => 'normal'],
			['id' => 3, 'name' => 'Compleanni', 'item_count' => 318, 'type' => 'normal'],
		];
	}

	/** @return array<string,mixed> */
	private function demoFilm(int $year, int $limit, string $mode): array {
		$y = $year > 0 ? $year : (int)date('Y');
		$items = [];
		for ($m = 1; $m <= 12; $m++) {
			$items[] = ['id' => $m, 'time' => (int)mktime(15, 30, 0, $m, 8, $y),
				'filename' => self::DEMO_LABELS[$m], 'cache_key' => ''];
			$items[] = ['id' => 100 + $m, 'time' => (int)mktime(18, 5, 0, $m, 19, $y),
				'filename' => self::DEMO_LABELS[$m] . ' — sera', 'cache_key' => ''];
		}
		$picked = SlidesBuilder::sampleEven($items, $limit);
		$built = SlidesBuilder::build($picked, function (array $it): string {
			$n = $it['id'] > 100 ? $it['id'] - 100 : $it['id'];
			return $this->urls->linkToRoute('fotofilm.page.demoImage', ['n' => $n]);
		}, 2244);
		return [
			'mode' => $mode,
			'title' => 'Il nostro ' . $y . ' in film (demo)',
			'slides' => $built['slides'],
			'stats' => $built['stats'],
			'photos' => array_map(function (array $i): array {
				$n = $i['id'] > 100 ? $i['id'] - 100 : $i['id'];
				$url = $this->urls->linkToRoute('fotofilm.page.demoImage', ['n' => $n]);
				return ['id' => $i['id'], 'label' => $i['filename'],
					'date' => date('j/n/Y', $i['time']), 'thumb' => $url, 'full' => $url];
			}, $picked),
		];
	}

	private function short(string $msg): string {
		$msg = trim(preg_replace('/\s+/', ' ', $msg) ?? $msg);
		return mb_strlen($msg) > 220 ? mb_substr($msg, 0, 217) . '…' : $msg;
	}
}
