<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Tests;

/** Tiny test base class so the tests run without composer, phpunit or Nextcloud. */
abstract class TestCase {
	public static int $checks = 0;

	protected function fail(string $msg): never {
		throw new \RuntimeException($msg);
	}

	protected function assertTrue(mixed $v, string $msg = ''): void {
		self::$checks++;
		if ($v !== true) {
			$this->fail('expected true' . ($msg !== '' ? ': ' . $msg : ''));
		}
	}

	protected function assertSame(mixed $expected, mixed $actual, string $msg = ''): void {
		self::$checks++;
		if ($expected !== $actual) {
			$this->fail('expected ' . json_encode($expected) . ' got ' . json_encode($actual) . ($msg !== '' ? ' (' . $msg . ')' : ''));
		}
	}

	protected function assertContains(string $needle, string $haystack, string $msg = ''): void {
		self::$checks++;
		if (!str_contains($haystack, $needle)) {
			$this->fail('expected "' . $haystack . '" to contain "' . $needle . '"' . ($msg !== '' ? ': ' . $msg : ''));
		}
	}
}
