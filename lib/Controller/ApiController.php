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
use OCP\Http\Client\IClientService;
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
			null, $this->cfg()->getSid($uid));
	}

	private function rememberSid(string $uid, SynoClient $client): void {
		$sid = $client->knownSid();
		if ($sid !== null && $sid !== '') {
			$this->cfg()->setSid($uid, $sid);
		}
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
		try {
			$client = $this->client($uid);
			$albums = $client->albums();
			$this->rememberSid($uid, $client);
			$normal = count(array_filter($albums, fn ($a) => $a['type'] === 'normal'));
			$timeline = $client->timelineTotal();
			$message = 'Synology Photos collegato: ' . $normal . ' album';
			if ($timeline > 0) {
				$message .= ' · Timeline con ' . $timeline . ' foto';
			}
			$message .= '.';
			return new JSONResponse($base + ['mode' => 'real', 'reachable' => true,
				'albums' => count($albums),
				'message' => $message]);
		} catch (\Throwable $e) {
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
		$err = $this->cfg()->save($uid, $host, $port, $user, $pass);
		if ($err !== null) {
			return new JSONResponse(['error' => $err], Http::STATUS_BAD_REQUEST);
		}
		return $this->status();
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function albums(): JSONResponse {
		$uid = $this->uid();
		if (!$this->cfg()->configured($uid)) {
			return new JSONResponse(['mode' => 'demo', 'albums' => $this->demoAlbums()]);
		}
		try {
			$client = $this->client($uid);
			$albums = array_values(array_filter($client->albums(), fn ($a) => $a['type'] === 'normal'));
			$this->rememberSid($uid, $client);
			usort($albums, fn ($a, $b) => $b['item_count'] <=> $a['item_count']);
			$timeline = ['id' => 0, 'name' => 'Timeline — tutte le foto',
				'item_count' => $client->timelineTotal(), 'type' => 'timeline'];
			// Timeline first: most libraries live in folders (MobileBackup), not in hand-made albums.
			return new JSONResponse(['mode' => 'real', 'albums' => [$timeline, ...$albums]]);
		} catch (\Throwable $e) {
			$this->logger->warning('FotoFilm: album non caricati', ['exception' => $e]);
			return new JSONResponse(['mode' => 'demo', 'albums' => $this->demoAlbums(),
				'message' => $this->short($e->getMessage())]);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function film(int $album = 0, int $year = 0, int $limit = 48): JSONResponse {
		$uid = $this->uid();
		$limit = max(6, min(120, $limit));
		if (!$this->cfg()->configured($uid)) {
			return new JSONResponse($this->demoFilm($year, $limit, 'demo'));
		}
		try {
			$client = $this->client($uid);
			if ($album === 0) {
				// Timeline: whole library from the folder tree (no hand-made albums needed)
				$items = $client->timelineItems(1500, $year > 0 ? $year : null);
				$this->rememberSid($uid, $client);
				if ($year > 0) {
					$items = array_values(array_filter($items,
						fn ($i) => (int)date('Y', $i['time']) === $year));
				}
				$total = $client->timelineTotal($year > 0 ? $year : null) ?: count($items);
				$picked = SlidesBuilder::sampleEven($items, $limit);
				$built = SlidesBuilder::build($picked, function (array $it): string {
					return $this->urls->linkToRoute('fotofilm.api.thumb',
						['id' => $it['id'], 'ck' => $it['cache_key'], 'size' => 'xl']);
				}, $total);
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
			$this->rememberSid($uid, $client);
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
			$this->rememberSid($uid, $client);
			if ($year > 0) {
				$items = array_values(array_filter($items,
					fn ($i) => (int)date('Y', $i['time']) === $year));
			}
			$total = $chosen['item_count'] > 0 ? $chosen['item_count'] : count($items);
			$picked = SlidesBuilder::sampleEven($items, $limit);
			$built = SlidesBuilder::build($picked, function (array $it): string {
				return $this->urls->linkToRoute('fotofilm.api.thumb',
					['id' => $it['id'], 'ck' => $it['cache_key'], 'size' => 'xl']);
			}, $total);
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
		try {
			$client = $this->client($uid);
			$bytes = $client->thumbnailBytes($id, $ck, $size === 'm' ? 'm' : 'xl');
			$this->rememberSid($uid, $client);
			$r = new DataDisplayResponse($bytes);
			$r->addHeader('Content-Type', 'image/jpeg');
			$r->addHeader('Cache-Control', 'private, max-age=86400');
			return $r;
		} catch (\Throwable $e) {
			$this->logger->warning('FotoFilm: anteprima fallita', ['exception' => $e]);
			return new JSONResponse(['error' => $this->short($e->getMessage())], Http::STATUS_BAD_GATEWAY);
		}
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
