<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Tests\Service;

use OCA\FotoFilm\Service\Highlights;
use OCA\FotoFilm\Tests\TestCase;

class HighlightsTest extends TestCase {
	private function item(int $id, string $when, int $w = 4000, int $h = 3000): array {
		return ['id' => $id, 'time' => (int)strtotime($when), 'width' => $w, 'height' => $h,
			'filename' => 'IMG_' . $id . '.JPG', 'cache_key' => $id . '_1'];
	}

	public function testEmptyAndLimit(): void {
		$this->assertSame([], Highlights::pick([], [], 24));
		$items = [$this->item(1, '2026-01-01 10:00'), $this->item(2, '2026-02-01 10:00')];
		$this->assertSame(2, count(Highlights::pick($items, [], 24)));
		$this->assertSame(1, count(Highlights::pick($items, [], 1)));
	}

	public function testFavoriteWinsAndCarriesWhy(): void {
		$items = [];
		for ($i = 1; $i <= 10; $i++) {
			$items[] = $this->item($i, '2026-05-0' . ($i % 9 + 1) . ' 10:00');
		}
		$picked = Highlights::pick($items, [7], 3);
		$byId = [];
		foreach ($picked as $p) {
			$byId[$p['id']] = $p;
		}
		$this->assertTrue(isset($byId[7]), 'the favourite must be picked');
		$this->assertTrue(in_array('favorite', $byId[7]['why'], true));
		$this->assertTrue($byId[7]['score'] >= 50, 'favorite bonus applies');
	}

	public function testMonthCoverageFirst(): void {
		// January has a favourite, the other months only plain shots: with limit 3
		// every active month must still appear exactly once first.
		$items = [
			$this->item(1, '2026-01-05 10:00'),
			$this->item(2, '2026-01-06 10:00'),
			$this->item(3, '2026-03-05 10:00'),
			$this->item(4, '2026-03-06 10:00'),
			$this->item(5, '2026-06-05 10:00'),
		];
		$picked = Highlights::pick($items, [1], 3);
		$months = array_map(fn ($p) => gmdate('n', $p['time']), $picked);
		sort($months);
		$this->assertSame(['1', '3', '6'], $months);
	}

	public function testEventDayBestShotAndRareDay(): void {
		$items = [];
		// Busy day: 9 photos on 2026-07-01, item 5 is the biggest.
		for ($i = 1; $i <= 9; $i++) {
			$items[] = $this->item($i, '2026-07-01 ' . str_pad((string)(8 + $i), 2, '0', STR_PAD_LEFT) . ':00',
				$i === 5 ? 8000 : 1000, $i === 5 ? 6000 : 750);
		}
		// Rare day: a single photo on 2026-08-10.
		$items[] = $this->item(10, '2026-08-10 09:00', 1000, 750);
		$picked = Highlights::pick($items, [], 3);
		$byId = [];
		foreach ($picked as $p) {
			$byId[$p['id']] = $p;
		}
		$this->assertTrue(isset($byId[5]), 'best shot of the busy day must be picked');
		$this->assertTrue(in_array('event', $byId[5]['why'], true));
		$this->assertTrue(in_array('detail', $byId[5]['why'], true), '48 MP counts as detail');
		$this->assertTrue(isset($byId[10]), 'the only photo of its day must be picked (month coverage)');
		$this->assertTrue(in_array('rare_day', $byId[10]['why'], true));
	}

	public function testChronologicalOrderAndNoDuplicates(): void {
		$items = [];
		for ($i = 1; $i <= 30; $i++) {
			$items[] = $this->item($i, '2026-' . str_pad((string)(($i % 12) + 1), 2, '0', STR_PAD_LEFT) . '-15 10:00');
		}
		$picked = Highlights::pick($items, [3, 9], 10);
		$times = array_map(fn ($p) => $p['time'], $picked);
		$sorted = $times;
		sort($sorted);
		$this->assertSame($sorted, $times);
		$ids = array_map(fn ($p) => $p['id'], $picked);
		$this->assertSame(count($ids), count(array_unique($ids)));
		$this->assertSame(10, count($ids));
	}
}
