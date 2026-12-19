<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'page#demoImage', 'url' => '/demo/{n}', 'verb' => 'GET', 'requirements' => ['n' => '([1-9]|1[0-2])']],
		['name' => 'page#music', 'url' => '/music', 'verb' => 'GET'],
		['name' => 'api#status', 'url' => '/api/status', 'verb' => 'GET'],
		['name' => 'api#settings', 'url' => '/api/settings', 'verb' => 'POST'],
		['name' => 'api#albums', 'url' => '/api/albums', 'verb' => 'GET'],
		['name' => 'api#film', 'url' => '/api/film', 'verb' => 'GET'],
		['name' => 'api#thumb', 'url' => '/api/thumb/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'api#playerSettingsGet', 'url' => '/api/player-settings', 'verb' => 'GET'],
		['name' => 'api#playerSettingsSet', 'url' => '/api/player-settings', 'verb' => 'POST'],
		['name' => 'api#music', 'url' => '/api/music', 'verb' => 'GET'],
		['name' => 'api#musicList', 'url' => '/api/music-list', 'verb' => 'GET'],
		['name' => 'api#musicPicker', 'url' => '/api/music-picker', 'verb' => 'GET'],
		['name' => 'api#photos', 'url' => '/api/photos', 'verb' => 'GET'],
		['name' => 'api#favoritesGet', 'url' => '/api/favorites', 'verb' => 'GET'],
		['name' => 'api#favoriteToggle', 'url' => '/api/favorite', 'verb' => 'POST'],
	],
];
