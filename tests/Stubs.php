<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Minimal OCP stubs so service tests run without a Nextcloud server.
 */

namespace OCP\Http\Client {
	interface IClientService {
		public function newClient(): IClient;
	}

	interface IClient {
	}

	interface IResponse {
	}
}
