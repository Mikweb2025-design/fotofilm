<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Service;

/**
 * Pure logic for turning Synology Photos items into film slides + year stats.
 * No Nextcloud classes here, so it is fully unit-testable standalone.
 */
class SlidesBuilder {
	/** @var string[] */
	private const MONTHS_IT = ['', 'Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno',
		'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre'];

	/**
	 * Evenly spaced sample of at most $limit items (chronology preserved).
	 * @param array<int,mixed> $items
	 * @return array<int,mixed>
	 */
	public static function sampleEven(array $items, int $limit): array {
		$items = array_values($items);
		$n = count($items);
		if ($limit <= 0 || $n <= $limit) {
			return $items;
		}
		$out = [];
		$step = $n / $limit;
		for ($i = 0; $i < $limit; $i++) {
			$out[] = $items[(int)floor($i * $step)];
		}
		return $out;
	}

	/**
	 * @param array<int,array{id:int,time:int,filename:string,cache_key:string}> $items chronological
	 * @param callable(array):string $urlFor thumbnail URL builder (receives one item)
	 * @param int $total total photos in the source album (for the stats card)
	 * @return array{slides:array<int,array<string,mixed>>,stats:array<string,mixed>}
	 */
	public static function build(array $items, callable $urlFor, int $total, bool $withChapters = true): array {
		$slides = [];
		$months = [];
		$days = [];
		$lastMonth = null;
		foreach ($items as $it) {
			$dt = new \DateTimeImmutable('@' . $it['time']);
			$key = (int)$dt->format('Y') * 100 + (int)$dt->format('n');
			$months[$dt->format('Y-m')] = ($months[$dt->format('Y-m')] ?? 0) + 1;
			$days[$dt->format('Y-m-d')] = ($days[$dt->format('Y-m-d')] ?? 0) + 1;
			if ($withChapters && $key !== $lastMonth) {
				$slides[] = ['type' => 'chapter',
					'title' => self::MONTHS_IT[(int)$dt->format('n')] . ' ' . $dt->format('Y')];
				$lastMonth = $key;
			}
			$slides[] = [
				'type' => 'photo',
				'img' => $urlFor($it),
				'id' => $it['id'],
				'cache_key' => $it['cache_key'] ?? '',
				'caption' => (int)$dt->format('j') . ' ' . self::MONTHS_IT[(int)$dt->format('n')] . ' ' . $dt->format('Y'),
				'label' => $it['filename'] ?? '',
				'why' => $it['why'] ?? [],
			];
		}
		$stats = self::stats($items, $months, $days, $total);
		$slides[] = ['type' => 'stats', 'stats' => $stats];
		return ['slides' => $slides, 'stats' => $stats];
	}

	/**
	 * @param array<int,array{time:int}> $items
	 * @param array<string,int> $months
	 * @param array<string,int> $days
	 * @return array<string,mixed>
	 */
	private static function stats(array $items, array $months, array $days, int $total): array {
		if ($items === []) {
			return ['total' => $total, 'shown' => 0, 'months' => 0,
				'span' => '', 'top_month' => '—', 'top_day' => '—'];
		}
		arsort($months);
		arsort($days);
		$topMonthKey = array_key_first($months);
		$first = new \DateTimeImmutable('@' . (int)$items[0]['time']);
		$last = new \DateTimeImmutable('@' . (int)$items[count($items) - 1]['time']);
		return [
			'total' => $total,
			'shown' => count($items),
			'months' => count($months),
			'span' => $first->format('j') . ' ' . self::MONTHS_IT[(int)$first->format('n')] . ' ' . $first->format('Y')
				. ' → ' . $last->format('j') . ' ' . self::MONTHS_IT[(int)$last->format('n')] . ' ' . $last->format('Y'),
			'top_month' => self::MONTHS_IT[(int)substr($topMonthKey, 5, 2)] . ' ' . substr($topMonthKey, 0, 4)
				. ' (' . $months[$topMonthKey] . ' nel film)',
			'top_day' => array_key_first($days),
		];
	}
}
