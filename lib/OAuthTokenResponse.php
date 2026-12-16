<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_cloud, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_cloud
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

namespace Somethingwithproof\Cloud;

/**
 * Common OAuth response body after the provider has checked the HTTP status.
 */
final class OAuthTokenResponse {
	/**
	 * Token lifetime starts at the request, even if the response was slow.
	 *
	 * @return array{token: Secret, expiresAt: int}
	 * @throws DriverError
	 */
	public static function decode(HttpResponse $response, int $requestedAt, string $provider, int $maxLifetime): array {
		try {
			$decoded = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new DriverError(ErrorClass::Malformed, $provider . ' token response is not JSON');
		}

		if (!is_array($decoded) || !is_string($decoded['access_token'] ?? null) || $decoded['access_token'] === '') {
			throw new DriverError(ErrorClass::Malformed, $provider . ' token response missing access_token');
		}

		$expiresIn = is_numeric($decoded['expires_in'] ?? null) ? (int) $decoded['expires_in'] : 3600;
		$expiresIn = max(60, min($maxLifetime, $expiresIn));

		return [
			'token'     => new Secret($decoded['access_token']),
			'expiresAt' => $requestedAt + $expiresIn,
		];
	}
}
