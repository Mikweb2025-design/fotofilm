<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Tests\Service;

use OCA\FotoFilm\Service\SynoClient;
use OCA\FotoFilm\Tests\TestCase;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;

class SynoClientTest extends TestCase {
	private function httpStub(): IClientService {
		return new class implements IClientService {
			public function newClient(): IClient {
				throw new \RuntimeException('transport must be used in tests');
			}
		};
	}

	/** Fake Synology transport recording every request. */
	private function fakeTransport(array &$seen, bool $failLogin = false): callable {
		return function (string $method, string $url, array $options) use (&$seen, $failLogin) {
			$seen[] = ['method' => $method, 'url' => $url, 'options' => $options];
			if (str_contains($url, 'query.cgi')) {
				return ['body' => json_encode(['success' => true, 'data' => [
					'SYNO.API.Auth' => ['maxVersion' => 7],
					'SYNO.Foto.Browse.Album' => ['maxVersion' => 1],
					'SYNO.Foto.Browse.Item' => ['maxVersion' => 1],
					'SYNO.Foto.Thumbnail' => ['maxVersion' => 1],
				]]), 'status' => 200];
			}
			$form = $options['form_params'] ?? [];
			$query = $options['query'] ?? [];
			$api = $form['api'] ?? $query['api'] ?? '';
			if ($api === 'SYNO.API.Auth') {
				if ($failLogin) {
					return ['body' => json_encode(['success' => false, 'error' => ['code' => 403]]), 'status' => 200];
				}
				return ['body' => json_encode(['success' => true, 'data' => ['sid' => 'SID-TEST-1', 'did' => 'DID-9']]), 'status' => 200];
			}
			if ($api === 'SYNO.Foto.Browse.Album') {
				return ['body' => json_encode(['success' => true, 'data' => ['list' => [
					['id' => 19, 'name' => 'Viaggi', 'item_count' => 3, 'type' => 'normal'],
				]]]), 'status' => 200];
			}
			if ($api === 'SYNO.Foto.Browse.Timeline') {
				return ['body' => json_encode(['success' => true, 'data' => ['section' => [
					['list' => [['year' => 2026, 'month' => 12, 'day' => 19, 'item_count' => 4],
						['year' => 2025, 'month' => 1, 'day' => 2, 'item_count' => 7]]],
				]]]), 'status' => 200];
			}
			if ($api === 'SYNO.Foto.Browse.Folder') {
				$method = $form['method'] ?? '';
				if ($method === 'list_parents') {
					$list = [['id' => 2, 'name' => '/'], ['id' => 3, 'name' => '/MobileBackup']];
				} elseif ((int)($form['id'] ?? 0) === 3) {
					$list = [['id' => 30, 'name' => '/MobileBackup/2026'], ['id' => 31, 'name' => '/MobileBackup/2015']];
				} elseif ((int)($form['id'] ?? 0) === 30) {
					$list = [['id' => 300, 'name' => '/MobileBackup/2026/2026-12']];
				} else {
					$list = [];
				}
				return ['body' => json_encode(['success' => true, 'data' => ['list' => $list]]), 'status' => 200];
			}
			if ($api === 'SYNO.Foto.Browse.Item' && isset($form['folder_id'])) {
				$list = ((int)$form['folder_id'] === 300) ? [[
					'id' => 9, 'filename' => 'dec.JPG', 'time' => 1766016000, 'type' => 'photo',
					'additional' => ['thumbnail' => ['cache_key' => '900_1700']],
				]] : [];
				return ['body' => json_encode(['success' => true, 'data' => ['list' => $list]]), 'status' => 200];
			}
			if ($api === 'SYNO.Foto.Browse.Item') {
				return ['body' => json_encode(['success' => true, 'data' => ['list' => [
					['id' => 2, 'filename' => 'b.JPG', 'time' => 1767225600, 'type' => 'photo',
						'additional' => ['thumbnail' => ['cache_key' => '200_1700']]],
					['id' => 1, 'filename' => 'a.JPG', 'time' => 1767139200, 'type' => 'live',
						'additional' => ['thumbnail' => ['cache_key' => '100_1699']]],
					['id' => 3, 'filename' => 'clip.mp4', 'time' => 1767225600, 'type' => 'video',
						'additional' => ['thumbnail' => ['cache_key' => '300_1701']]],
					['id' => 4, 'filename' => 'broken.JPG', 'time' => 1767225600, 'type' => 'photo',
						'additional' => ['thumbnail' => []]],
				]]]), 'status' => 200];
			}
			if ($api === 'SYNO.Foto.Thumbnail') {
				if ((int)($query['id'] ?? 0) === 777 && ($query['size'] ?? '') === 'xl') {
					return ['body' => '{"error":{"code":119}}', 'status' => 200];
				}
				if ((int)($query['id'] ?? 0) === 888) {
					$heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00heic" . str_repeat("\x00", 2048);
					return ['body' => $heic, 'status' => 200];
				}
				$jpeg = "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 2048);
				return ['body' => $jpeg, 'status' => 200];
			}
			return ['body' => '{}', 'status' => 404];
		};
	}

	public function testAlbumsItemsAndThumbnailFlow(): void {
		$seen = [];
		$client = new SynoClient($this->httpStub(), '192.168.1.88', 5000, 'Samuel', 'secret',
			$this->fakeTransport($seen));

		$albums = $client->albums();
		$this->assertSame(1, count($albums));
		$this->assertSame('Viaggi', $albums[0]['name']);
		$this->assertSame(19, $albums[0]['id']);

		$items = $client->albumItems(19);
		// video and cache_key-less items skipped; chronological order enforced
		$this->assertSame(2, count($items));
		$this->assertSame(1, $items[0]['id']);
		$this->assertSame('100_1699', $items[0]['cache_key']);
		$this->assertSame(2, $items[1]['id']);

		$thumb = $client->thumbnailBytes(100, '100_1699', 'xl');
		$this->assertSame('image/jpeg', $thumb['mime']);
		$this->assertSame("\xFF\xD8", substr($thumb['data'], 0, 2));

		// every authenticated call carried the session id from the single login
		$logins = 0;
		foreach ($seen as $r) {
			$form = $r['options']['form_params'] ?? [];
			$query = $r['options']['query'] ?? [];
			$api = $form['api'] ?? $query['api'] ?? '';
			if ($api === 'SYNO.API.Auth') {
				$logins++;
			}
			if (str_starts_with($api, 'SYNO.Foto.')) {
				$this->assertSame('SID-TEST-1', $form['_sid'] ?? $query['_sid'] ?? null);
			}
		}
		$this->assertSame(1, $logins);
	}

	public function testLoginFailureExplains2fa(): void {
		$seen = [];
		$client = new SynoClient($this->httpStub(), 'nas.example', 5001, 'u', 'p',
			$this->fakeTransport($seen, true));
		try {
			$client->albums();
			$this->fail('expected RuntimeException');
		} catch (\RuntimeException $e) {
			$this->assertContains('2FA', $e->getMessage());
		}
	}

	public function testTimelineItemsPruneOtherYearsAndTotals(): void {
		$seen = [];
		$client = new SynoClient($this->httpStub(), 'nas.example', 5000, 'u', 'p',
			$this->fakeTransport($seen));

		$items = $client->timelineItems(100, 2026);
		$this->assertSame(1, count($items));
		$this->assertSame(9, $items[0]['id']);
		$this->assertSame('dec.JPG', $items[0]['filename']);
		// the 2015 subtree must never be read when filtering by 2026
		foreach ($seen as $r) {
			$fid = $r['options']['form_params']['folder_id'] ?? null;
			$this->assertTrue($fid === null || (int)$fid !== 31);
		}
		$this->assertSame(4, $client->timelineTotal(2026));
		$this->assertSame(11, $client->timelineTotal());
		$this->assertSame(0, $client->timelineTotal(2024));
	}

	public function testLoginReturnsAndReusesDeviceId(): void {
		$seen = [];
		$first = new SynoClient($this->httpStub(), 'nas.example', 5000, 'u', 'p',
			$this->fakeTransport($seen));
		$first->albums();
		$this->assertSame('DID-9', $first->knownDid());

		$seen2 = [];
		$second = new SynoClient($this->httpStub(), 'nas.example', 5000, 'u', 'p',
			$this->fakeTransport($seen2), null, 'DID-9');
		$second->albums();
		$sentDid = null;
		foreach ($seen2 as $r) {
			if (($r['options']['form_params']['api'] ?? '') === 'SYNO.API.Auth') {
				$sentDid = $r['options']['form_params']['device_id'] ?? null;
			}
		}
		$this->assertSame('DID-9', $sentDid);
	}

	public function testBaseUrlSchemes(): void {
		$mk = fn (int $port) => new SynoClient($this->httpStub(), 'nas.example', $port, 'u', 'p');
		$this->assertSame('http://nas.example:5000/webapi', $mk(5000)->baseUrl());
		$this->assertSame('https://nas.example:5001/webapi', $mk(5001)->baseUrl());
		$this->assertSame('https://nas.example:443/webapi', $mk(443)->baseUrl());
	}

	public function testThumbnailFallsBackToSmallerSize(): void {
		$seen = [];
		$client = new SynoClient($this->httpStub(), 'nas.example', 5000, 'u', 'p',
			$this->fakeTransport($seen));
		$thumb = $client->thumbnailBytes(777, '777_1700', 'xl');
		$this->assertSame('image/jpeg', $thumb['mime']);
		$this->assertSame("\xFF\xD8", substr($thumb['data'], 0, 2));
	}

	public function testThumbnailHeicPayloadIsDetected(): void {
		$seen = [];
		$client = new SynoClient($this->httpStub(), 'nas.example', 5000, 'u', 'p',
			$this->fakeTransport($seen));
		$thumb = $client->thumbnailBytes(888, '888_1700', 'xl');
		// invalid fake HEIC bytes cannot be converted anywhere -> passthrough mime
		$this->assertSame('image/heic', $thumb['mime']);
	}

	public function testThumbnailRejectsBadCacheKey(): void {
		$seen = [];
		$client = new SynoClient($this->httpStub(), 'nas.example', 5001, 'u', 'p',
			$this->fakeTransport($seen));
		try {
			$client->thumbnailBytes(1, '../../etc/passwd', 'xl');
			$this->fail('expected RuntimeException');
		} catch (\RuntimeException $e) {
			$this->assertContains('cache_key', $e->getMessage());
		}
	}
}
