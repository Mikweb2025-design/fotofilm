<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Service;

use OCP\Http\Client\IClientService;

/**
 * Minimal Synology Photos API client (SYNO.Foto.*).
 *
 * Transport is injectable for unit tests: a callable
 *   fn(string $method, string $url, array $options): array{body:string,status:int}
 * where $options may contain 'form_params' and/or 'query'.
 * In production the Nextcloud HTTP client (IClientService) is used.
 */
class SynoClient {
	/** @var null|callable(string,string,array):array{body:string,status:int} */
	private $transport;
	private ?string $sid = null;
	private ?string $did = null;
	/** @var array<string,array{maxVersion:int}> */
	private array $apiInfo = [];

	/**
	 * @param null|callable(string,string,array):array{body:string,status:int} $transport
	 */
	public function __construct(
		private IClientService $http,
		private string $host,
		private int $port,
		private string $user,
		private string $pass,
		?callable $transport = null,
		private ?string $knownSid = null,
		?string $knownDid = null,
	) {
		$this->transport = $transport;
		$this->sid = ($knownSid !== null && $knownSid !== '') ? $knownSid : null;
		$this->did = ($knownDid !== null && $knownDid !== '') ? $knownDid : null;
	}

	public function baseUrl(): string {
		// 5001 = DSM HTTPS, 443 = QuickConnect relay / reverse proxy HTTPS
		$scheme = in_array($this->port, [443, 5001], true) ? 'https' : 'http';
		return $scheme . '://' . $this->host . ':' . $this->port . '/webapi';
	}

	public function knownSid(): ?string {
		return $this->sid;
	}

	public function knownDid(): ?string {
		return $this->did;
	}

	/**
	 * @param array<string,mixed> $options
	 * @return array{body:string,status:int}
	 */
	private function request(string $method, string $url, array $options): array {
		if ($this->transport !== null) {
			return ($this->transport)($method, $url, $options);
		}
		$client = $this->http->newClient();
		$opts = [
			'timeout' => 15,
			'connect_timeout' => 6,
			'nextcloud' => ['allow_local_address' => false],
		] + $options;
		$resp = $method === 'POST' ? $client->post($url, $opts) : $client->get($url, $opts);
		return ['body' => (string)$resp->getBody(), 'status' => $resp->getStatusCode()];
	}

	/** @return array<string,array{maxVersion:int}> */
	private function info(): array {
		if ($this->apiInfo !== []) {
			return $this->apiInfo;
		}
		$r = $this->request('GET', $this->baseUrl() . '/query.cgi', ['query' => [
			'api' => 'SYNO.API.Info', 'version' => 1, 'method' => 'query', 'query' => 'all',
		]]);
		$data = json_decode($r['body'], true);
		$this->apiInfo = (isset($data['data']) && is_array($data['data'])) ? $data['data'] : [];
		return $this->apiInfo;
	}

	private function version(string $api, int $fallback): int {
		return (int)($this->info()[$api]['maxVersion'] ?? $fallback);
	}

	public function login(): string {
		if ($this->sid !== null) {
			return $this->sid;
		}
		$form = [
			'api' => 'SYNO.API.Auth',
			'version' => $this->version('SYNO.API.Auth', 3),
			'method' => 'login',
			'account' => $this->user,
			'passwd' => $this->pass,
			'session' => 'webui',
			'format' => 'sid',
			'enable_device_token' => 'yes',
			'device_name' => 'fotofilm-nextcloud',
		];
		if ($this->did !== null) {
			$form['device_id'] = $this->did; // trusted-device token from a previous login
		}
		$r = $this->request('POST', $this->baseUrl() . '/entry.cgi', ['form_params' => $form]);
		$data = json_decode($r['body'], true);
		if (!is_array($data) || empty($data['success'])) {
			$code = (int)($data['error']['code'] ?? 0);
			$hint = match ($code) {
				400 => 'credenziali DSM errate',
				403 => 'DSM chiede il codice 2FA: accedi prima da DSM e ricorda questo dispositivo, oppure usa un utente senza 2FA',
				407 => 'IP bloccato da DSM (blocco automatico per troppi tentativi): sblocca questo IP in DSM (Pannello di controllo → Sicurezza → Blocco automatico) oppure attendi lo sblocco automatico, poi controlla la password salvata in ⚙️ Synology',
				default => 'login rifiutato dal DSM',
			};
			throw new \RuntimeException("Login Synology fallito (errore $code: $hint)");
		}
		$this->sid = (string)$data['data']['sid'];
		if (!empty($data['data']['did'])) {
			$this->did = (string)$data['data']['did'];
		}
		return $this->sid;
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	public function call(string $api, string $method, array $params = []): array {
		$sid = $this->login();
		$resp = $this->callOnce($api, $method, $params, $sid);
		if (isset($resp['error']['code']) && in_array((int)$resp['error']['code'], [105, 106, 107, 119], true)) {
			$this->sid = null; // session expired: login again and retry once
			$resp = $this->callOnce($api, $method, $params, $this->login());
		}
		if (empty($resp['success'])) {
			throw new \RuntimeException("$api.$method errore: " . json_encode($resp['error'] ?? 'sconosciuto'));
		}
		return is_array($resp['data'] ?? null) ? $resp['data'] : [];
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	private function callOnce(string $api, string $method, array $params, string $sid): array {
		$form = ['api' => $api, 'method' => $method, 'version' => $this->version($api, 1), '_sid' => $sid];
		foreach ($params as $k => $v) {
			$form[$k] = is_array($v) ? json_encode($v) : $v;
		}
		$r = $this->request('POST', $this->baseUrl() . '/entry.cgi', ['form_params' => $form]);
		$data = json_decode($r['body'], true);
		return is_array($data) ? $data : ['success' => false, 'error' => ['code' => -1]];
	}

	/** @return array<int,array{id:int,name:string,item_count:int,type:string}> */
	public function albums(): array {
		$out = [];
		$offset = 0;
		do {
			$d = $this->call('SYNO.Foto.Browse.Album', 'list', ['offset' => $offset, 'limit' => 100]);
			$list = is_array($d['list'] ?? null) ? $d['list'] : [];
			foreach ($list as $a) {
				$out[] = [
					'id' => (int)($a['id'] ?? 0),
					'name' => (string)($a['name'] ?? ('Album ' . ($a['id'] ?? '?'))),
					'item_count' => (int)($a['item_count'] ?? 0),
					'type' => (string)($a['type'] ?? 'normal'),
				];
			}
			$offset += count($list);
		} while (count($list) === 100);
		return $out;
	}

	/**
	 * Items of one album, chronological. Shape:
	 *   ['id'=>int,'time'=>int,'filename'=>string,'cache_key'=>string]
	 * @return array<int,array{id:int,time:int,filename:string,cache_key:string}>
	 */
	public function albumItems(int $albumId, int $max = 1000): array {
		return $this->pagedItems(['album_id' => $albumId], $max);
	}

	/**
	 * Map a raw Browse.Item list to photo items (videos skipped, items
	 * without a thumbnail cache_key skipped).
	 * @param array<int,mixed> $list
	 * @return array<int,array{id:int,time:int,filename:string,cache_key:string}>
	 */
	private static function mapItems(array $list): array {
		$out = [];
		foreach ($list as $it) {
			if (!is_array($it)) {
				continue;
			}
			$ck = (string)($it['additional']['thumbnail']['cache_key'] ?? '');
			if (($it['type'] ?? 'photo') === 'video' || $ck === '') {
				continue;
			}
			$res = $it['additional']['resolution'] ?? [];
			$out[] = [
				'id' => (int)$it['id'],
				'time' => (int)($it['time'] ?? 0),
				'filename' => (string)($it['filename'] ?? ''),
				'cache_key' => $ck,
				'width' => (int)($res['width'] ?? 0),
				'height' => (int)($res['height'] ?? 0),
			];
		}
		return $out;
	}

	/**
	 * Paged Browse.Item list with either album_id or folder_id.
	 * @param array<string,mixed> $scope
	 * @return array<int,array{id:int,time:int,filename:string,cache_key:string}>
	 */
	private function pagedItems(array $scope, int $max): array {
		$out = [];
		$offset = 0;
		while (count($out) < $max) {
			$d = $this->call('SYNO.Foto.Browse.Item', 'list', $scope + [
				'offset' => $offset,
				'limit' => 500,
				'additional' => ['thumbnail', 'resolution', 'orientation'],
				'sort_by' => 'takentime',
				'sort_direction' => 'asc',
			]);
			$list = is_array($d['list'] ?? null) ? $d['list'] : [];
			if ($list === []) {
				break;
			}
			$out = array_merge($out, self::mapItems($list));
			$offset += count($list);
			if (count($list) < 500) {
				break;
			}
		}
		usort($out, fn ($a, $b) => $a['time'] <=> $b['time']);
		return $out;
	}

	/** @return array<int,array{id:int,name:string}> */
	private function childFolders(int $folderId): array {
		$out = [];
		$offset = 0;
		do {
			$d = $this->call('SYNO.Foto.Browse.Folder', 'list',
				['id' => $folderId, 'offset' => $offset, 'limit' => 100]);
			$list = is_array($d['list'] ?? null) ? $d['list'] : [];
			foreach ($list as $f) {
				$out[] = ['id' => (int)$f['id'], 'name' => (string)($f['name'] ?? '')];
			}
			$offset += count($list);
		} while (count($list) === 100);
		usort($out, fn ($a, $b) => strcmp($b['name'], $a['name'])); // newest names first
		return $out;
	}

	/** Does a folder path belong to $year? Year segments look like 2026 or 2026-12. */
	private static function folderMatchesYear(string $name, ?int $year): bool {
		if ($year === null) {
			return true;
		}
		foreach (explode('/', $name) as $segment) {
			if (preg_match('/^((?:19|20)\d{2})(?:-\d{2})?$/', $segment, $m) && (int)$m[1] !== $year) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Timeline/library items by walking the Personal Space folder tree
	 * (e.g. /MobileBackup/2026/2026-12), newest folders first. Bounded:
	 * at most $max photos, at most 600 folders visited. Optional $year
	 * prunes whole subtrees whose path carries a different year segment.
	 * @return array<int,array{id:int,time:int,filename:string,cache_key:string}>
	 */
	public function timelineItems(int $max = 1000, ?int $year = null): array {
		$rootsData = $this->call('SYNO.Foto.Browse.Folder', 'list_parents');
		$roots = [];
		foreach ((is_array($rootsData['list'] ?? null) ? $rootsData['list'] : []) as $f) {
			$roots[] = ['id' => (int)$f['id'], 'name' => (string)($f['name'] ?? '')];
		}
		usort($roots, fn ($a, $b) => strcmp($b['name'], $a['name']));
		$queue = $roots;
		$out = [];
		$visited = 0;
		while ($queue !== [] && count($out) < $max && $visited < 600) {
			$folder = array_shift($queue);
			$visited++;
			if (!self::folderMatchesYear($folder['name'], $year)) {
				continue;
			}
			$out = array_merge($out, $this->pagedItems(['folder_id' => $folder['id']], $max - count($out)));
			foreach ($this->childFolders($folder['id']) as $child) {
				$queue[] = $child;
			}
		}
		usort($out, fn ($a, $b) => $a['time'] <=> $b['time']);
		return $out;
	}

	/** Total timeline photos (optionally for one year) from Browse.Timeline sections. */
	public function timelineTotal(?int $year = null): int {
		try {
			$d = $this->call('SYNO.Foto.Browse.Timeline', 'get');
		} catch (\Throwable) {
			return 0;
		}
		$total = 0;
		foreach ((is_array($d['section'] ?? null) ? $d['section'] : []) as $section) {
			foreach ((is_array($section['list'] ?? null) ? $section['list'] : []) as $day) {
				if ($year === null || (int)($day['year'] ?? 0) === $year) {
					$total += (int)($day['item_count'] ?? 0);
				}
			}
		}
		return $total;
	}

	/**
	 * Thumbnail bytes proxied from the NAS, with size fallback and
	 * HEIC/AVIF conversion: tries the requested size, then smaller ones
	 * (some libraries have items whose xl preview is missing/broken
	 * while m/sm are ready). HEIC/AVIF payloads are converted to JPEG
	 * when Imagick with HEIF support is available.
	 *
	 * @return array{data:string,mime:string}
	 */
	public function thumbnailBytes(int $id, string $cacheKey, string $size = 'xl'): array {
		if (!preg_match('/^\d+_\d+$/', $cacheKey)) {
			throw new \RuntimeException('cache_key non valido');
		}
		if (!in_array($size, ['sm', 'm', 'xl'], true)) {
			$size = 'xl';
		}
		$order = [$size];
		foreach (['xl', 'm', 'sm'] as $s) {
			if ($s !== $size) {
				$order[] = $s;
			}
		}
		$lastError = '';
		foreach ($order as $trySize) {
			try {
				$r = $this->request('GET', $this->baseUrl() . '/entry.cgi', ['query' => [
					'api' => 'SYNO.Foto.Thumbnail',
					'method' => 'get',
					'version' => 1,
					'id' => $id,
					'cache_key' => $cacheKey,
					'type' => 'unit',
					'size' => $trySize,
					'_sid' => $this->login(),
				]]);
			} catch (\Throwable $e) {
				$lastError = $e->getMessage();
				continue;
			}
			$body = $r['body'];
			$mime = self::detectImageMime($body);
			if ($mime === null) {
				$lastError = 'risposta non valida (' . strlen($body) . ' byte, size ' . $trySize . ')';
				continue;
			}
			if ($mime === 'image/heic' || $mime === 'image/avif') {
				$converted = self::convertToJpeg($body);
				if ($converted !== null) {
					return ['data' => $converted, 'mime' => 'image/jpeg'];
				}
			}
			return ['data' => $body, 'mime' => $mime];
		}
		throw new \RuntimeException('Anteprima non disponibile dal NAS (' . $lastError . ')');
	}

	private static function detectImageMime(string $body): ?string {
		if (strlen($body) < 512) {
			return null;
		}
		if (substr($body, 0, 2) === "\xFF\xD8") {
			return 'image/jpeg';
		}
		if (substr($body, 0, 4) === "\x89PNG") {
			return 'image/png';
		}
		if (substr($body, 0, 6) === 'GIF87a' || substr($body, 0, 6) === 'GIF89a') {
			return 'image/gif';
		}
		if (substr($body, 0, 4) === 'RIFF' && substr($body, 8, 4) === 'WEBP') {
			return 'image/webp';
		}
		$brand = substr($body, 8, 4);
		if (substr($body, 4, 4) === 'ftyp' && in_array($brand, ['heic', 'heix', 'heif', 'mif1', 'mif2', 'msf1'], true)) {
			return 'image/heic';
		}
		if (substr($body, 4, 4) === 'ftyp' && in_array($brand, ['avif', 'avis'], true)) {
			return 'image/avif';
		}
		return null;
	}

	private static function convertToJpeg(string $body): ?string {
		if (!extension_loaded('imagick')) {
			return null;
		}
		try {
			$imagick = new \Imagick();
			$imagick->readImageBlob($body);
			$imagick->setImageFormat('jpeg');
			$imagick->setImageCompressionQuality(88);
			$out = $imagick->getImageBlob();
			$imagick->clear();
			return ($out !== false && $out !== '') ? $out : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
