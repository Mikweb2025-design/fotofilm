<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Tests\Service;

use OCA\FotoFilm\Service\SlidesBuilder;
use OCA\FotoFilm\Tests\TestCase;

class SlidesBuilderTest extends TestCase {
	public function testSampleEvenKeepsLimitAndChronology(): void {
		$items = range(1, 100);
		$picked = SlidesBuilder::sampleEven($items, 48);
		$this->assertSame(48, count($picked));
		$this->assertSame(1, $picked[0]);
		$sorted = $picked;
		sort($sorted);
		$this->assertSame($sorted, $picked); // still chronological
		$this->assertSame([1, 2, 3], SlidesBuilder::sampleEven([1, 2, 3], 48)); // under limit: unchanged
	}

	public function testBuildChaptersStatsAndUrls(): void {
		$mk = fn (string $d, int $id) => ['id' => $id, 'time' => (int)strtotime($d),
			'filename' => 'IMG_' . $id . '.JPG', 'cache_key' => $id . '_1700'];
		$items = [
			$mk('2026-01-08 10:00', 1),
			$mk('2026-01-08 11:00', 2),
			$mk('2026-03-02 09:00', 3),
			$mk('2026-12-24 18:00', 4),
		];
		$built = SlidesBuilder::build($items, fn ($i) => '/apps/fotofilm/api/thumb/' . $i['id'], 999);
		$types = array_map(fn ($s) => $s['type'], $built['slides']);
		$this->assertSame(
			['chapter', 'photo', 'photo', 'chapter', 'photo', 'chapter', 'photo', 'stats'],
			$types);
		$this->assertSame('Gennaio 2026', $built['slides'][0]['title']);
		$this->assertSame('Marzo 2026', $built['slides'][3]['title']);
		$this->assertSame('/apps/fotofilm/api/thumb/1', $built['slides'][1]['img']);
		$this->assertSame('8 Gennaio 2026', $built['slides'][1]['caption']);
		$st = $built['stats'];
		$this->assertSame(999, $st['total']);
		$this->assertSame(4, $st['shown']);
		$this->assertSame(3, $st['months']);
		$this->assertContains('Gennaio 2026 (2 nel film)', $st['top_month']);
		$this->assertSame('2026-01-08', $st['top_day']);
		$this->assertContains('8 Gennaio 2026', $st['span']);
		$this->assertContains('24 Dicembre 2026', $st['span']);
	}

	public function testBuildWithoutChaptersForShuffle(): void {
		$mk = fn (string $d, int $id) => ['id' => $id, 'time' => (int)strtotime($d),
			'filename' => 'IMG_' . $id . '.JPG', 'cache_key' => $id . '_1700'];
		$items = [$mk('2026-01-08 10:00', 1), $mk('2026-03-02 09:00', 2)];
		$built = SlidesBuilder::build($items, fn ($i) => '/t/' . $i['id'], 2, false);
		$types = array_map(fn ($s) => $s['type'], $built['slides']);
		$this->assertSame(['photo', 'photo', 'stats'], $types);
	}

	public function testBuildEmptyStillHasStatsCard(): void {
		$built = SlidesBuilder::build([], fn ($i) => '', 0);
		$this->assertSame(1, count($built['slides']));
		$this->assertSame('stats', $built['slides'][0]['type']);
		$this->assertSame(0, $built['stats']['shown']);
	}
}
