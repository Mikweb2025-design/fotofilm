<?php

declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FotoFilm\Controller;

use OCA\FotoFilm\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;

class PageController extends Controller {
	public function __construct(IRequest $request) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): TemplateResponse {
		$token = '';
		try {
			$token = \OCP\Server::get(\OC\Security\CSRF\CsrfTokenManager::class)->getToken()->getEncryptedValue();
		} catch (\Throwable) {
		}
		return new TemplateResponse(Application::APP_ID, 'main', [
			'requesttoken' => $token,
			'musicurl' => \OCP\Server::get(\OCP\IURLGenerator::class)->linkToRoute('fotofilm.page.music'),
		], TemplateResponse::RENDER_AS_USER);
	}

	/** Built-in film music tracks (original generated ambient loops): calm (default), happy, night. */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function music(string $track = 'calm'): DataDisplayResponse {
		if (!in_array($track, ['calm', 'happy', 'night'], true)) {
			$track = 'calm';
		}
		$file = __DIR__ . '/../../img/audio/music-' . $track . '.mp3';
		$body = is_file($file) ? (string)file_get_contents($file) : '';
		$r = new DataDisplayResponse($body);
		$r->addHeader('Content-Type', 'audio/mpeg');
		$r->addHeader('Cache-Control', 'private, max-age=86400');
		return $r;
	}

	/** Built-in demo artwork (used until a NAS is configured/reachable). */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function demoImage(int $n): DataDisplayResponse {
		$file = __DIR__ . '/../../img/demo/demo_' . sprintf('%02d', $n) . '.jpg';
		$body = is_file($file) ? (string)file_get_contents($file) : '';
		$r = new DataDisplayResponse($body);
		$r->addHeader('Content-Type', 'image/jpeg');
		$r->addHeader('Cache-Control', 'private, max-age=86400');
		return $r;
	}
}
