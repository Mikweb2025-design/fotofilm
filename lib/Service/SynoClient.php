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
	) {
		$this->transport = $transport;
		$this->sid = ($knownSid !== null && $knownSid !== '') ? $knownSid : null;
	}

	public function baseUrl(): string {
		$scheme = $this->port === 5001 ? 'https' : 'http';
		return $scheme . '://' . $this->host . ':' . $this->port . '/webapi';
	}

	public function knownSid(): ?string {
		return $this->sid;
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
		$r = $this->request('POST', $this->baseUrl() . '/entry.cgi', ['form_params' => [
			'api' => 'SYNO.API.Auth',
			'version' => $this->version('SYNO.API.Auth', 3),
			'method' => 'login',
			'account' => $this->user,
			'passwd' => $this->pass,
			'session' => 'webui',
			'format' => 'sid',
			'enable_device_token' => 'yes',
			'device_name' => 'fotofilm-nextcloud',
		]]);
		$data = json_decode($r['body'], true);
		if (!is_array($data) || empty($data['success'])) {
			$code = (int)($data['error']['code'] ?? 0);
			$hint = match ($code) {
				400 => 'credenziali DSM errate',
				403 => 'DSM chiede il codice 2FA: accedi prima da DSM e ricorda questo dispositivo, oppure usa un utente senza 2FA',
				407 => 'IP bloccato da DSM (autoblock)',
				default => 'login rifiutato dal DSM',
			};
			throw new \RuntimeException("Login Synology fallito (errore $code: $hint)");
		}
		$this->sid = (string)$data['data']['sid'];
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
		$out = [];
		$offset = 0;
		while (count($out) < $max) {
			$d = $this->call('SYNO.Foto.Browse.Item', 'list', [
				'album_id' => $albumId,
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
			foreach ($list as $it) {
				$ck = (string)($it['additional']['thumbnail']['cache_key'] ?? '');
				if (($it['type'] ?? 'photo') === 'video' || $ck === '') {
					continue; // film = photos only; no cache_key, no thumbnail
				}
				$out[] = [
					'id' => (int)$it['id'],
					'time' => (int)($it['time'] ?? 0),
					'filename' => (string)($it['filename'] ?? ''),
					'cache_key' => $ck,
				];
			}
			$offset += count($list);
			if (count($list) < 500) {
				break;
			}
		}
		usort($out, fn ($a, $b) => $a['time'] <=> $b['time']);
		return $out;
	}

	/** Raw JPEG/PNG bytes of one thumbnail, proxied from the NAS. */
	public function thumbnailBytes(int $id, string $cacheKey, string $size = 'xl'): string {
		if (!preg_match('/^\d+_\d+$/', $cacheKey)) {
			throw new \RuntimeException('cache_key non valido');
		}
		if (!in_array($size, ['sm', 'm', 'xl'], true)) {
			$size = 'xl';
		}
		$r = $this->request('GET', $this->baseUrl() . '/entry.cgi', ['query' => [
			'api' => 'SYNO.Foto.Thumbnail',
			'method' => 'get',
			'version' => 1,
			'id' => $id,
			'cache_key' => $cacheKey,
			'type' => 'unit',
			'size' => $size,
			'_sid' => $this->login(),
		]]);
		$body = $r['body'];
		$magic = substr($body, 0, 2);
		if (strlen($body) < 512 || ($magic !== "\xFF\xD8" && substr($body, 0, 4) !== "\x89PNG")) {
			throw new \RuntimeException('Anteprima non valida dal NAS (' . strlen($body) . ' byte)');
		}
		return $body;
	}
}
