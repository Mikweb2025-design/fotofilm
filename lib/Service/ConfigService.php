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
