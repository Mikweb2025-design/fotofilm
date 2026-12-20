<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Service;

/**
 * Highlights reel: instead of an even sample of the year, pick the moments a
 * director would keep. Pure and explainable — every picked item carries the
 * reasons ("why") it earned its place:
 *  - favorite:   marked as a favourite by the user            (+50)
 *  - event:      best shot of a busy day (8+ photos that day) (+20)
 *  - rare_day:   the only photo of its day                   (+12)
 *  - detail:     very high resolution (20 MP or more)        (+10)
 * Selection guarantees one pick per active month first (so the short film
 * still tells the whole year), then fills the remaining slots by score.
 * The result is chronological again for the film.
 */
class Highlights {
	/**
	 * @param array<int,array{id:int,time:int,width?:int,height?:int}> $items
	 * @param array<int,int>|array<int,string> $favoriteIds
	 * @return array<int,array> picked items in chronological order, each with 'score' and 'why'
	 */
	public static function pick(array $items, array $favoriteIds = [], int $limit = 24): array {
		$items = array_values($items);
		if ($items === [] || $limit <= 0) {
			return [];
		}
		$fav = [];
		foreach ($favoriteIds as $id) {
			$fav[(int)$id] = true;
		}
		$dayCount = [];
		$bestOfDay = [];
		foreach ($items as $i => $it) {
			$day = gmdate('Y-m-d', (int)$it['time']);
			$dayCount[$day] = ($dayCount[$day] ?? 0) + 1;
			$mp = self::megapixels($it);
			if (!isset($bestOfDay[$day]) || $mp > self::megapixels($items[$bestOfDay[$day]])) {
				$bestOfDay[$day] = $i;
			}
		}

		$scored = [];
		foreach ($items as $i => $it) {
			$score = 0;
			$why = [];
			if (isset($fav[(int)$it['id']])) {
				$score += 50;
				$why[] = 'favorite';
			}
			$day = gmdate('Y-m-d', (int)$it['time']);
			if ($dayCount[$day] >= 8 && $bestOfDay[$day] === $i) {
				$score += 20;
				$why[] = 'event';
			}
			if ($dayCount[$day] === 1) {
				$score += 12;
				$why[] = 'rare_day';
			}
			if (self::megapixels($it) >= 20.0) {
				$score += 10;
				$why[] = 'detail';
			}
			$it['score'] = $score;
			$it['why'] = $why;
			$scored[] = $it;
		}

		usort($scored, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ((int)$a['time'] <=> (int)$b['time']));

		$chosen = [];
		$seenMonths = [];
		// One per active month first (the year's arc), best score wins the month.
		foreach ($scored as $it) {
			$month = gmdate('Y-m', (int)$it['time']);
			if (!isset($seenMonths[$month]) && count($chosen) < $limit) {
				$chosen[(int)$it['id']] = $it;
				$seenMonths[$month] = true;
			}
		}
		foreach ($scored as $it) {
			if (count($chosen) >= $limit) {
				break;
			}
			$chosen[(int)$it['id']] = $it;
		}

		$out = array_values($chosen);
		usort($out, static fn (array $a, array $b): int => (int)$a['time'] <=> (int)$b['time']);
		return $out;
	}

	private static function megapixels(array $it): float {
		$w = (int)($it['width'] ?? 0);
		$h = (int)($it['height'] ?? 0);
		return $w > 0 && $h > 0 ? ($w * $h) / 1_000_000 : 0.0;
	}
}
