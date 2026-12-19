<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Minimal OCP stubs so service tests run without a Nextcloud server.
 */

namespace OCP {
	interface IConfig {
		public function getUserValue(string $userId, string $appName, string $key, ?string $default = null): ?string;

		public function setUserValue(string $userId, string $appName, string $key, string $value): void;

		public function deleteUserValue(string $userId, string $appName, string $key): void;
	}
}

namespace OCP\Http\Client {
	interface IClientService {
		public function newClient(): IClient;
	}

	interface IClient {
	}

	interface IResponse {
	}
}
