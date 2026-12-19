<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Service;

use OCP\IConfig;

/**
 * Per-user Synology connection settings (host, port, user, password).
 * Stored as Nextcloud user values under the fotofilm app key.
 */
class ConfigService {
	public const APP = 'fotofilm';

	/** @var null|callable():int */
	private $clock;

	public function __construct(private IConfig $config, ?callable $clock = null) {
		$this->clock = $clock;
	}

	private function now(): int {
		return $this->clock !== null ? (int)($this->clock)() : time();
	}

	/** @return array{host:string,port:int,user:string,pass:string} */
	public function get(string $uid): array {
		return [
			'host' => trim((string)$this->config->getUserValue($uid, self::APP, 'syno_host', '')),
			'port' => (int)$this->config->getUserValue($uid, self::APP, 'syno_port', '5000'),
			'user' => trim((string)$this->config->getUserValue($uid, self::APP, 'syno_user', '')),
			'pass' => (string)$this->config->getUserValue($uid, self::APP, 'syno_pass', ''),
		];
	}

	public function configured(string $uid): bool {
		$c = $this->get($uid);
		return $c['host'] !== '' && $c['user'] !== '';
	}

	/**
	 * Normalize + validate candidate settings WITHOUT writing anything.
	 * The controller tests these against DSM first, so a typo'd password
	 * can never overwrite a working stored one.
	 *
	 * @return array{error:?string,host:string,port:int,user:string}
	 */
	public function validatedValues(string $uid, string $host, int $port, string $user): array {
		$host = trim($host);
		$user = trim($user);
		$fail = fn (string $e) => ['error' => $e, 'host' => $host, 'port' => $port, 'user' => $user];
		if ($host === '' || preg_match('/\s/', $host)) {
			return $fail('Indirizzo NAS non valido (nessuno spazio, es. 192.168.1.88 oppure nome.quickconnect.to).');
		}
		// Accept "https://host:5001" style input: keep host[:port] part only.
		if (preg_match('#^https?://#i', $host)) {
			$parts = parse_url($host);
			if ($parts === false || empty($parts['host'])) {
				return $fail('URL del NAS non valido.');
			}
			$host = $parts['host'];
			if (!empty($parts['port'])) {
				$port = (int)$parts['port'];
			}
			if (($parts['scheme'] ?? '') === 'https' && (int)$this->config->getUserValue($uid, self::APP, 'syno_port', '0') === 0) {
				$port = $port === 5000 ? 5001 : $port;
			}
		} else {
			$host = rtrim($host, '/');
		}
		if ($port < 1 || $port > 65535) {
			return $fail('Porta non valida (1–65535).');
		}
		if ($user === '') {
			return $fail('Utente DSM obbligatorio.');
		}
		return ['error' => null, 'host' => $host, 'port' => $port, 'user' => $user];
	}

	/**
	 * Save settings. An empty password keeps the previously stored one
	 * (the settings form never shows the stored password back).
	 *
	 * @return string|null validation error message, or null on success
	 */
	public function save(string $uid, string $host, int $port, string $user, string $pass): ?string {
		$v = $this->validatedValues($uid, $host, $port, $user);
		if ($v['error'] !== null) {
			return $v['error'];
		}
		$host = $v['host'];
		$port = $v['port'];
		$user = $v['user'];
		$this->config->setUserValue($uid, self::APP, 'syno_host', $host);
		$this->config->setUserValue($uid, self::APP, 'syno_port', (string)$port);
		$this->config->setUserValue($uid, self::APP, 'syno_user', $user);
		if ($pass !== '') {
			$this->config->setUserValue($uid, self::APP, 'syno_pass', $pass);
		}
		$this->config->deleteUserValue($uid, self::APP, 'syno_sid');
		$this->config->deleteUserValue($uid, self::APP, 'syno_did');
		$this->clearLoginFailures($uid);
		return null;
	}

	public function getDid(string $uid): string {
		return (string)$this->config->getUserValue($uid, self::APP, 'syno_did', '');
	}

	public function setDid(string $uid, string $did): void {
		$this->config->setUserValue($uid, self::APP, 'syno_did', $did);
	}

	/**
	 * Anti-autoblock backoff: after a failed DSM login the app waits before
	 * retrying (30s for the first strikes, 5min from the third). Page loads
	 * must never hammer DSM with failing logins — DSM autoblocks the source
	 * IP after a handful of failures.
	 */
	public function loginBackoffSeconds(string $uid): int {
		$count = (int)$this->config->getUserValue($uid, self::APP, 'syno_fail_count', '0');
		$at = (int)$this->config->getUserValue($uid, self::APP, 'syno_fail_at', '0');
		if ($count <= 0 || $at <= 0) {
			return 0;
		}
		$wait = $count >= 3 ? 300 : 30;
		return max(0, $at + $wait - $this->now());
	}

	public function recordLoginFailure(string $uid): void {
		$count = (int)$this->config->getUserValue($uid, self::APP, 'syno_fail_count', '0');
		$this->config->setUserValue($uid, self::APP, 'syno_fail_count', (string)($count + 1));
		$this->config->setUserValue($uid, self::APP, 'syno_fail_at', (string)$this->now());
	}

	public function clearLoginFailures(string $uid): void {
		$this->config->deleteUserValue($uid, self::APP, 'syno_fail_count');
		$this->config->deleteUserValue($uid, self::APP, 'syno_fail_at');
	}

	/**
	 * Player preferences (film length, pace, zoom, fit, shuffle, music).
	 * @return array{limit:int,seconds:float,zoom:bool,fit:string,shuffle:bool,music:string,music_path:string}
	 */
	public function getPlayerSettings(string $uid): array {
		$get = fn (string $k, string $d) => (string)$this->config->getUserValue($uid, self::APP, $k, $d);
		$fit = $get('ff_fit', 'contain');
		$music = $get('ff_music', 'builtin');
		$track = $get('ff_music_track', 'calm');
		return [
			'limit' => max(6, min(150, (int)$get('ff_limit', '48'))),
			'seconds' => max(1.0, min(15.0, (float)$get('ff_seconds', '3.5'))),
			'zoom' => $get('ff_zoom', '0') === '1',
			'fit' => in_array($fit, ['contain', 'cover'], true) ? $fit : 'contain',
			'shuffle' => $get('ff_shuffle', '0') === '1',
			'music' => in_array($music, ['none', 'builtin', 'custom', 'folder'], true) ? $music : 'builtin',
			'music_path' => trim($get('ff_music_path', '')),
			'music_track' => in_array($track, ['calm', 'happy', 'night'], true) ? $track : 'calm',
		];
	}

	/**
	 * @param array<string,mixed> $in raw request values (all optional)
	 * @return array{limit:int,seconds:float,zoom:bool,fit:string,shuffle:bool,music:string,music_path:string}
	 */
	public function savePlayerSettings(string $uid, array $in): array {
		$cur = $this->getPlayerSettings($uid);
		$out = $cur;
		if (isset($in['limit'])) {
			$out['limit'] = max(6, min(150, (int)$in['limit']));
		}
		if (isset($in['seconds'])) {
			$out['seconds'] = max(1.0, min(15.0, (float)$in['seconds']));
		}
		if (isset($in['zoom'])) {
			$out['zoom'] = filter_var($in['zoom'], FILTER_VALIDATE_BOOLEAN);
		}
		if (isset($in['fit']) && in_array($in['fit'], ['contain', 'cover'], true)) {
			$out['fit'] = $in['fit'];
		}
		if (isset($in['shuffle'])) {
			$out['shuffle'] = filter_var($in['shuffle'], FILTER_VALIDATE_BOOLEAN);
		}
		if (isset($in['music']) && in_array($in['music'], ['none', 'builtin', 'custom', 'folder'], true)) {
			$out['music'] = $in['music'];
		}
		if (isset($in['music_path'])) {
			$out['music_path'] = trim((string)$in['music_path']);
		}
		if (isset($in['music_track']) && in_array($in['music_track'], ['calm', 'happy', 'night'], true)) {
			$out['music_track'] = $in['music_track'];
		}
		$this->config->setUserValue($uid, self::APP, 'ff_limit', (string)$out['limit']);
		$this->config->setUserValue($uid, self::APP, 'ff_seconds', (string)$out['seconds']);
		$this->config->setUserValue($uid, self::APP, 'ff_zoom', $out['zoom'] ? '1' : '0');
		$this->config->setUserValue($uid, self::APP, 'ff_fit', $out['fit']);
		$this->config->setUserValue($uid, self::APP, 'ff_shuffle', $out['shuffle'] ? '1' : '0');
		$this->config->setUserValue($uid, self::APP, 'ff_music', $out['music']);
		$this->config->setUserValue($uid, self::APP, 'ff_music_path', $out['music_path']);
		$this->config->setUserValue($uid, self::APP, 'ff_music_track', $out['music_track']);
		return $out;
	}

	/** @return int[] photo ids marked as favorites by this user */
	public function getFavorites(string $uid): array {
		$raw = (string)$this->config->getUserValue($uid, self::APP, 'ff_favorites', '[]');
		$arr = json_decode($raw, true);
		if (!is_array($arr)) {
			return [];
		}
		$out = [];
		foreach ($arr as $v) {
			$id = (int)$v;
			if ($id > 0) {
				$out[$id] = $id;
			}
		}
		return array_values($out);
	}

	/**
	 * Add or remove a photo from the user's favorites.
	 * @return int[] the updated list
	 */
	public function toggleFavorite(string $uid, int $id): array {
		if ($id <= 0) {
			return $this->getFavorites($uid);
		}
		$fav = $this->getFavorites($uid);
		$pos = array_search($id, $fav, true);
		if ($pos === false) {
			$fav[] = $id;
			if (count($fav) > 10000) {
				$fav = array_slice($fav, -10000);
			}
		} else {
			array_splice($fav, $pos, 1);
		}
		$this->config->setUserValue($uid, self::APP, 'ff_favorites', json_encode(array_values($fav)));
		return array_values($fav);
	}

	public function getSid(string $uid): string {
		return (string)$this->config->getUserValue($uid, self::APP, 'syno_sid', '');
	}

	public function setSid(string $uid, string $sid): void {
		$this->config->setUserValue($uid, self::APP, 'syno_sid', $sid);
	}

	public function clearSid(string $uid): void {
		$this->config->deleteUserValue($uid, self::APP, 'syno_sid');
	}
}
