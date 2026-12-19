<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Tests\Service;

use OCA\FotoFilm\Service\ConfigService;
use OCA\FotoFilm\Tests\TestCase;
use OCP\IConfig;

class ArrayConfig implements IConfig {
	/** @var array<string,array<string,array<string,string>>> */
	public array $data = [];

	public function getUserValue(string $userId, string $appName, string $key, ?string $default = null): ?string {
		return $this->data[$userId][$appName][$key] ?? $default;
	}

	public function setUserValue(string $userId, string $appName, string $key, string $value): void {
		$this->data[$userId][$appName][$key] = $value;
	}

	public function deleteUserValue(string $userId, string $appName, string $key): void {
		unset($this->data[$userId][$appName][$key]);
	}
}

class ConfigServiceTest extends TestCase {
	public function testLoginBackoffWindows(): void {
		$now = 1000;
		$svc = new ConfigService(new ArrayConfig(), function () use (&$now) {
			return $now;
		});
		$this->assertSame(null, $svc->save('u', 'nas.example', 5000, 'Samuel', 'pw'));
		$this->assertSame(0, $svc->loginBackoffSeconds('u'));

		// 1st failure: 30s pause, then free again
		$svc->recordLoginFailure('u');
		$this->assertSame(30, $svc->loginBackoffSeconds('u'));
		$now += 29;
		$this->assertSame(1, $svc->loginBackoffSeconds('u'));
		$now += 2;

		// 3rd strike: 5 minutes
		$svc->recordLoginFailure('u');
		$svc->recordLoginFailure('u');
		$this->assertSame(300, $svc->loginBackoffSeconds('u'));

		// a success clears everything
		$svc->clearLoginFailures('u');
		$this->assertSame(0, $svc->loginBackoffSeconds('u'));

		// saving new settings also resets the failure state
		$svc->recordLoginFailure('u');
		$this->assertSame(30, $svc->loginBackoffSeconds('u'));
		$this->assertSame(null, $svc->save('u', 'nas.example', 5000, 'Samuel', 'pw2'));
		$this->assertSame(0, $svc->loginBackoffSeconds('u'));
	}

	public function testValidatedValuesNormalizesWithoutWriting(): void {
		$cfg = new ArrayConfig();
		$svc = new ConfigService($cfg);
		$v = $svc->validatedValues('u', 'https://nas.example:5001', 5000, ' Samuel ');
		$this->assertSame(null, $v['error']);
		$this->assertSame('nas.example', $v['host']);
		$this->assertSame(5001, $v['port']);
		$this->assertSame('Samuel', $v['user']);
		// nothing was written by validation alone
		$this->assertSame('', $svc->get('u')['host']);

		$bad = $svc->validatedValues('u', 'nas example', 5000, 'Samuel');
		$this->assertTrue($bad['error'] !== null);
		$badPort = $svc->validatedValues('u', 'nas.example', 70000, 'Samuel');
		$this->assertTrue($badPort['error'] !== null);
	}

	public function testPlayerSettingsDefaultsAndClamping(): void {
		$svc = new ConfigService(new ArrayConfig());
		$d = $svc->getPlayerSettings('u');
		$this->assertSame(48, $d['limit']);
		$this->assertSame(3.5, $d['seconds']);
		$this->assertSame(false, $d['zoom']);
		$this->assertSame('contain', $d['fit']);
		$this->assertSame(false, $d['shuffle']);
		$this->assertSame('builtin', $d['music']);

		$saved = $svc->savePlayerSettings('u', [
			'limit' => 9999, 'seconds' => 99, 'zoom' => '1', 'fit' => 'cover',
			'shuffle' => '1', 'music' => 'custom', 'music_path' => ' Music/x.mp3 ',
		]);
		$this->assertSame(150, $saved['limit']);
		$this->assertSame(15.0, $saved['seconds']);
		$this->assertSame(true, $saved['zoom']);
		$this->assertSame('cover', $saved['fit']);
		$this->assertSame(true, $saved['shuffle']);
		$this->assertSame('custom', $saved['music']);
		$this->assertSame('Music/x.mp3', $saved['music_path']);
		// folder playlist mode is a valid music choice
		$folder = $svc->savePlayerSettings('u', ['music' => 'folder', 'music_path' => 'Music']);
		$this->assertSame('folder', $folder['music']);
		$this->assertSame('Music', $folder['music_path']);
		$this->assertSame('calm', $folder['music_track']);
		$tracked = $svc->savePlayerSettings('u', ['music_track' => 'happy']);
		$this->assertSame('happy', $tracked['music_track']);
		$badTrack = $svc->savePlayerSettings('u', ['music_track' => 'loud']);
		$this->assertSame('happy', $badTrack['music_track']);
		// invalid enum inputs are ignored, previous values kept
		$again = $svc->savePlayerSettings('u', ['fit' => 'weird', 'music' => 'loud']);
		$this->assertSame('cover', $again['fit']);
		$this->assertSame('folder', $again['music']);
	}

	public function testSettingsRoundTripAndDid(): void {
		$svc = new ConfigService(new ArrayConfig());
		$this->assertSame(null, $svc->save('u', 'https://nas.example:5001', 5000, 'Samuel', 'secret'));
		$c = $svc->get('u');
		$this->assertSame('nas.example', $c['host']);
		$this->assertSame(5001, $c['port']);
		$this->assertSame('Samuel', $c['user']);
		$this->assertSame('secret', $c['pass']);

		// empty password on re-save keeps the stored one
		$this->assertSame(null, $svc->save('u', 'nas.example', 5001, 'Samuel', ''));
		$this->assertSame('secret', $svc->get('u')['pass']);

		$svc->setDid('u', 'DID-42');
		$this->assertSame('DID-42', $svc->getDid('u'));
		// saving settings clears the trusted-device id as well
		$this->assertSame(null, $svc->save('u', 'nas.example', 5000, 'Samuel', ''));
		$this->assertSame('', $svc->getDid('u'));
	}

	public function testFavoritesToggleAndPersistence(): void {
		$cfg = new ArrayConfig();
		$svc = new ConfigService($cfg);
		$this->assertSame([], $svc->getFavorites('u'));
		$this->assertSame([7], $svc->toggleFavorite('u', 7));
		$this->assertSame([7, 42], $svc->toggleFavorite('u', 42));
		// toggling again removes it, order of the others is preserved
		$this->assertSame([42], $svc->toggleFavorite('u', 7));
		$this->assertSame([42], $svc->getFavorites('u'));
		// invalid ids are ignored and corrupt stored json degrades to empty
		$this->assertSame([42], $svc->toggleFavorite('u', 0));
		$this->assertSame([42], $svc->toggleFavorite('u', -5));
		$cfg->setUserValue('u', ConfigService::APP, 'ff_favorites', 'not-json');
		$this->assertSame([], $svc->getFavorites('u'));
		// favorites are per-user
		$this->assertSame([5], $svc->toggleFavorite('other', 5));
		$this->assertSame([], $svc->getFavorites('u'));
	}
}
