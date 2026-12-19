<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Test bootstrap without Nextcloud: loads lib/Service and minimal OCP stubs.
 */

require __DIR__ . '/Stubs.php';

spl_autoload_register(static function (string $class): void {
	$map = ['OCA\\FotoFilm\\Tests\\' => __DIR__ . '/', 'OCA\\FotoFilm\\' => dirname(__DIR__) . '/lib/'];
	foreach ($map as $prefix => $dir) {
		if (str_starts_with($class, $prefix)) {
			$file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
			if (is_file($file)) {
				require $file;
			}
			return;
		}
	}
});
