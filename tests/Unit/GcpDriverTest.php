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

use Somethingwithproof\Cloud\Account;
use Somethingwithproof\Cloud\DriverError;
use Somethingwithproof\Cloud\ErrorClass;
use Somethingwithproof\Cloud\FixedClock;
use Somethingwithproof\Cloud\GcpAuth;
use Somethingwithproof\Cloud\GcpDriver;
use Somethingwithproof\Cloud\GuardedTransport;
use Somethingwithproof\Cloud\HttpRequest;
use Somethingwithproof\Cloud\HttpResponse;
use Somethingwithproof\Cloud\HttpTransport;
use Somethingwithproof\Cloud\MetricRequest;
use Somethingwithproof\Cloud\OutboundPolicy;
use Somethingwithproof\Cloud\RequestBudget;
use Somethingwithproof\Cloud\Secret;
use Somethingwithproof\Cloud\TransportError;
use Somethingwithproof\Cloud\VerifyStatus;

const CLOUD_GCP_NOW = 1731542400;

function cloud_gcp_account(array $override = []): Account {
	return Account::fromRow($override + [
		'id'                => 31,
		'provider'          => 'gcp',
		'name'              => 'GCP Prod',
		'poller_id'         => 1,
		'scope'             => json_encode(['project' => 'my-cacti-prod-1']),
		'credential_source' => 'vault',
		'collect_interval'  => 300,
		'discover_interval' => 3600,
		'request_share'     => 50,
		'admin_state'       => 'enabled',
	]);
}

/**
 * @return array{privatePem: string, publicPem: string}
 */
function cloud_gcp_keypair(): array {
	$key = openssl_pkey_new([
		'private_key_bits' => 2048,
		'private_key_type' => OPENSSL_KEYTYPE_RSA,
	]);
	openssl_pkey_export($key, $privatePem);
	$details = openssl_pkey_get_details($key);

	return ['privatePem' => (string) $privatePem, 'publicPem' => (string) $details['key']];
}

/**
 * @return array{GcpDriver, object{sent: list<HttpRequest>}}
 */
function cloud_gcp_driver(Account $account, Closure $answer, ?FixedClock $clock = null): array {
	$inner = new class ($answer) implements HttpTransport {
		/** @var list<HttpRequest> */
		public array $sent = [];

		public function __construct(private readonly Closure $answer) {
		}

		public function send(HttpRequest $request): HttpResponse {
			$this->sent[] = $request;

			return ($this->answer)($request);
		}
	};

	$probe = new GcpDriver($inner, new FixedClock(CLOUD_GCP_NOW));
	$guard = new class ($inner, $probe->operations(), $probe->endpoints($account)) implements HttpTransport {
		public function __construct(
			private readonly HttpTransport $inner,
			private readonly array $operations,
			private readonly OutboundPolicy $policy,
		) {
		}

		public function send(HttpRequest $request): HttpResponse {
			$this->policy->check($request->url);

			return (new GuardedTransport($this->inner, $this->operations))->send($request);
		}
	};

	return [new GcpDriver($guard, $clock ?? new FixedClock(CLOUD_GCP_NOW)), $inner];
}

it('passes a metadata token throttle deadline to discovery without listing instances', function () {
	$account = cloud_gcp_account(['credential_source' => 'instance']);
	$clock   = new FixedClock(CLOUD_GCP_NOW);
	[$driver, $http] = cloud_gcp_driver($account, static function () use ($clock): HttpResponse {
		$clock->advance(12);

		return new HttpResponse(429, ['retry-after' => gmdate(DATE_RFC7231, CLOUD_GCP_NOW + 732)], '{}');
	}, $clock);

	expect(fn () => $driver->discover($account, new Secret('')))->toThrow(function (DriverError $error) {
		expect($error->errorClass)->toBe(ErrorClass::Throttled)
			->and($error->retryAfter)->toBe(720);
	});
	expect($http->sent)->toHaveCount(1)
		->and($http->sent[0]->url)->toBe(GcpAuth::METADATA_URL);
});

it('does not apply Azure throttling rules to Google metadata errors', function () {
	$account = cloud_gcp_account(['credential_source' => 'instance']);
	[$driver] = cloud_gcp_driver($account, static fn () => new HttpResponse(529, ['retry-after' => '900'], '{}'));

	expect(fn () => $driver->discover($account, new Secret('')))->toThrow(function (DriverError $error) {
		expect($error->errorClass)->toBe(ErrorClass::Transient)
			->and($error->retryAfter)->toBe(0);
	});
});

it('caps metadata token expiry at one hour from the request even after a slow response', function () {
	$clock = new FixedClock(CLOUD_GCP_NOW);
	$http  = $this->createStub(HttpTransport::class);
	$http->method('send')->willReturnCallback(static function () use ($clock): HttpResponse {
		$clock->advance(12);

		return new HttpResponse(200, [], '{"access_token":"sample","expires_in":90000}');
	});

	$result = GcpAuth::fetchMetadataToken($http, $clock->now(), $clock);
	expect($result['expiresAt'])->toBe(CLOUD_GCP_NOW + 3600);
});

it('builds and verifies RS256 service-account JWT assertions with ext-openssl', function () {
	$pair = cloud_gcp_keypair();
	$jwt  = GcpAuth::buildJwt(
		'cacti-reader@my-cacti-prod-1.iam.gserviceaccount.com',
		$pair['privatePem'],
		GcpAuth::DEFAULT_SCOPE,
		GcpAuth::TOKEN_URL,
		CLOUD_GCP_NOW,
		7200,
		'kid-abc-123'
	);

	$parts = explode('.', $jwt);
	expect($parts)->toHaveCount(3);

	$header = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true, 8, JSON_THROW_ON_ERROR);
	$claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true, 8, JSON_THROW_ON_ERROR);
	$sig    = base64_decode(strtr($parts[2], '-_', '+/'), true);

	expect($header)->toBe(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'kid-abc-123'])
		->and($claims['iss'])->toBe('cacti-reader@my-cacti-prod-1.iam.gserviceaccount.com')
		->and($claims['aud'])->toBe(GcpAuth::TOKEN_URL)
		->and($claims['iat'])->toBe(CLOUD_GCP_NOW)
		// Capped to Google's 1-hour maximum lifetime.
		->and($claims['exp'])->toBe(CLOUD_GCP_NOW + 3600)
		->and(openssl_verify($parts[0] . '.' . $parts[1], (string) $sig, $pair['publicPem'], OPENSSL_ALGO_SHA256))->toBe(1);
});

it('enforces a strict read-only GCP operation allowlist and metadata gating', function () {
	$account = cloud_gcp_account();
	$probe   = new GcpDriver(
		new class () implements HttpTransport {
			public function send(HttpRequest $request): HttpResponse {
				return new HttpResponse(200, [], '{}');
			}
		},
		new FixedClock(CLOUD_GCP_NOW)
	);
	$guard = new GuardedTransport(
		new class () implements HttpTransport {
			public function send(HttpRequest $request): HttpResponse {
				return new HttpResponse(200, [], '{}');
			}
		},
		$probe->operations()
	);

	expect($guard->allows(new HttpRequest('DELETE', 'https://compute.googleapis.com/compute/v1/projects/my-cacti-prod-1/zones/us-central1-a/instances/vm1')))->toBeNull()
		->and($guard->allows(new HttpRequest('POST', 'https://monitoring.googleapis.com/v3/projects/my-cacti-prod-1/timeSeries', ['Content-Type' => 'application/json'], '{}')))->toBeNull()
		->and($guard->allows(new HttpRequest('POST', 'https://oauth2.googleapis.com/token', ['Content-Type' => 'application/x-www-form-urlencoded'], 'grant_type=client_credentials')))->toBeNull();

	expect(fn () => $probe->endpoints($account)->check(GcpAuth::METADATA_URL))
		->toThrow(TransportError::class);
});

it('discovers GCE instances, collects Cloud Monitoring time series, and supports GCE metadata identity', function () {
	$pair    = cloud_gcp_keypair();
	$account = cloud_gcp_account();
	$cred    = new Secret((string) json_encode([
		'client_email'   => 'cacti@my-cacti-prod-1.iam.gserviceaccount.com',
		'private_key'    => $pair['privatePem'],
		'private_key_id' => 'key-1',
	]));

	[$driver, $http] = cloud_gcp_driver($account, static function (HttpRequest $req): HttpResponse {
		if ($req->url === GcpAuth::TOKEN_URL) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'ya29.test-token', 'expires_in' => 3600]));
		}

		if (str_contains($req->url, '/aggregated/instances')) {
			return new HttpResponse(200, [], (string) json_encode([
				'items' => [
					'zones/us-central1-a' => [
						'instances' => [
							['id' => '1234567890123456789', 'name' => 'gce-web-1'],
						],
					],
				],
			]));
		}

		return new HttpResponse(200, [], (string) json_encode([
			'timeSeries' => [
				[
					'resource' => ['labels' => ['instance_id' => '1234567890123456789']],
					'points'   => [
						[
							'interval' => ['endTime' => '2024-11-13T23:55:00Z'],
							'value'    => ['doubleValue' => 0.425],
						],
					],
				],
			],
		]));
	});

	$inventory = $driver->discover($account, $cred);
	$collected = $driver->collect($account, $cred, [
		new MetricRequest(5, GcpDriver::TYPE_INSTANCE, '1234567890123456789', 'gce_cpu_pct'),
	]);

	expect($inventory->resources)->toHaveCount(1)
		->and($inventory->resources[0]->providerId)->toBe('1234567890123456789')
		->and($inventory->resources[0]->region)->toBe('us-central1-a')
		->and($collected->error)->toBeNull()
		->and($collected->observations)->toHaveCount(1)
		->and($collected->observations[0]->value)->toBe(42.5)
		// Token was cached between discover and collect.
		->and(count($http->sent))->toBe(3);

	// GCE Instance metadata identity path.
	$metaAccount = cloud_gcp_account(['credential_source' => 'instance']);
	[$metaDriver, $metaHttp] = cloud_gcp_driver($metaAccount, static function (HttpRequest $req): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'ya29.meta-token', 'expires_in' => 1800]));
		}

		return new HttpResponse(200, [], '{}');
	});

	expect($metaDriver->verify($metaAccount, new Secret('')))->toBe(VerifyStatus::Ok)
		->and($metaHttp->sent[0]->headers['Metadata-Flavor'] ?? null)->toBe('Google')
		->and($metaHttp->sent[2]->url)->toContain('view=FULL')
		->and(rawurldecode($metaHttp->sent[2]->url))->toContain('resource.labels.project_id="my-cacti-prod-1"');

	// Verify collect() sent view=FULL and project+instance server-side filter.
	expect($http->sent[2]->url)->toContain('view=FULL')
		->and(rawurldecode($http->sent[2]->url))->toContain('resource.labels.project_id="my-cacti-prod-1"')
		->and(rawurldecode($http->sent[2]->url))->toContain('resource.labels.instance_id="1234567890123456789"');

	// Estimate check.
	$estimate = $driver->estimate([
		new MetricRequest(1, GcpDriver::TYPE_INSTANCE, '100', 'gce_cpu_pct'),
		new MetricRequest(2, GcpDriver::TYPE_INSTANCE, '200', 'gce_cpu_pct'),
		new MetricRequest(1, GcpDriver::TYPE_INSTANCE, '100', 'gce_net_in_Bps'),
	], 300);

	expect($estimate->requestsPerCollection)->toBe(2)
		->and($estimate->requestsPerMonth)->toBe(2 * 8640)
		->and($estimate->monthlyCost)->toBeGreaterThan(0.0);
});

it('applies the Google Cloud ceiling before rounding the monthly preview', function (
	int $interval, int $count, ?float $ceiling, float $preview, int $allowed
) {
	$account = cloud_gcp_account(['collect_interval' => $interval, 'monthly_ceiling' => $ceiling]);
	[$driver] = cloud_gcp_driver($account, static fn () => throw new LogicException('Unexpected provider call'));
	$wanted = [];

	for ($i = 1; $i <= $count; $i++) {
		$wanted[] = new MetricRequest($i, GcpDriver::TYPE_INSTANCE, (string) (1000 + $i), 'gce_cpu_pct');
	}

	expect($driver->estimate($wanted, $interval)->monthlyCost)->toBe($preview)
		->and(RequestBudget::split($account, $driver, $wanted, 0))
		->toBe([array_slice($wanted, 0, $allowed), array_slice($wanted, $allowed)]);
})->with([
	// Each daily series returns 30 samples a month at $0.50 per million.
	'zero ceiling with a rounded zero preview' => [86400, 1, 0.0, 0.0, 0],
	'one cent buys 666 daily series'           => [86400, 669, 0.01, 0.01, 666],
	'rounded up preview at an exact limit'     => [300, 3, 0.01296, 0.013, 3],
	'exact limit for the first two'            => [300, 3, 0.00864, 0.013, 2],
	'no ceiling'                               => [300, 3, null, 0.013, 3],
]);

it('rejects incomplete GCE inventory pages after a valid zone', function (string $lastPage, ErrorClass $expected) {
	$account = cloud_gcp_account(['credential_source' => 'instance']);
	[$driver, $http] = cloud_gcp_driver($account, static function (HttpRequest $req) use ($lastPage): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], '{"access_token":"fixture","expires_in":3600}');
		}

		return new HttpResponse(200, [], str_contains($req->url, 'pageToken=')
			? $lastPage
			: '{"items":{"zones/us-central1-a":{"instances":[{"id":"123"}]}},"nextPageToken":"next"}');
	});

	expect(fn () => $driver->discover($account, new Secret('')))->toThrow(function (DriverError $error) use ($expected) {
		expect($error->errorClass)->toBe($expected);
	});
	expect($http->sent)->toHaveCount(3)
		->and($http->sent[2]->url)->toContain('pageToken=next');
})->with([
	'unreachable zone'      => ['{"items":{},"unreachables":["zones/us-central1-b"]}', ErrorClass::Transient],
	'partial success'       => ['{"items":{},"warning":{"code":"PARTIAL_SUCCESS"}}', ErrorClass::Transient],
	'embedded error'        => ['{"items":{},"error":{"code":500}}', ErrorClass::Malformed],
	'failed zone'           => ['{"items":{"zones/us-central1-b":{"warning":{"code":"UNREACHABLE"}}}}', ErrorClass::Transient],
	'wrong envelope'        => ['{"error":{"code":500}}', ErrorClass::Malformed],
	'invalid scope map'     => ['{"items":"invalid"}', ErrorClass::Malformed],
	'invalid instance list' => ['{"items":{"zones/us-central1-b":{"instances":{}}}}', ErrorClass::Malformed],
	'invalid instance'      => ['{"items":{"zones/us-central1-b":{"instances":[null]}}}', ErrorClass::Malformed],
	'invalid continuation'  => ['{"items":{},"nextPageToken":123}', ErrorClass::Malformed],
]);

it('keeps instances from both GCE pages with an informational warning', function () {
	$account = cloud_gcp_account(['credential_source' => 'instance']);
	[$driver] = cloud_gcp_driver($account, static function (HttpRequest $req): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], '{"access_token":"fixture","expires_in":3600}');
		}

		return new HttpResponse(200, [], str_contains($req->url, 'pageToken=next')
			? '{"items":{"zones/us-central1-b":{"instances":[{"id":"456"}]}},"warning":{"code":"DEPRECATED_RESOURCE_USED"}}'
			: '{"items":{"zones/us-central1-a":{"instances":[{"id":"123"}]}},"nextPageToken":"next"}');
	});

	$inventory = $driver->discover($account, new Secret(''));

	expect($inventory->requests)->toBe(2)
		->and(array_column($inventory->resources, 'providerId'))->toBe(['123', '456'])
		->and(array_column($inventory->resources, 'region'))->toBe(['us-central1-a', 'us-central1-b']);
});

it('accepts empty GCE scope maps and no-results warnings', function (string $body) {
	$account = cloud_gcp_account(['credential_source' => 'instance']);
	[$driver] = cloud_gcp_driver($account, static fn (HttpRequest $req): HttpResponse => $req->url === GcpAuth::METADATA_URL
		? new HttpResponse(200, [], '{"access_token":"fixture","expires_in":3600}')
		: new HttpResponse(200, [], $body));

	expect($driver->discover($account, new Secret(''))->resources)->toBe([]);
})->with([
	'empty project' => ['{"items":{},"unreachables":[]}'],
	'empty page'    => ['{"warning":{"code":"NO_RESULTS_ON_PAGE"}}'],
	'empty zone'    => ['{"items":{"zones/us-central1-a":{"warning":{"code":"NO_RESULTS_ON_PAGE"}}}}'],
]);

it('offsets only Compute Engine query windows and keeps point and fetch times distinct (REQ-GCP-021)', function (int $interval) {
	$account = cloud_gcp_account(['credential_source' => 'instance', 'collect_interval' => $interval]);
	$clock   = new FixedClock(CLOUD_GCP_NOW);
	$windows = [];

	[$driver] = cloud_gcp_driver($account, static function (HttpRequest $req) use ($clock, &$windows): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], json_encode(['access_token' => 'fixture', 'expires_in' => 1800], JSON_THROW_ON_ERROR));
		}

		parse_str((string) parse_url($req->url, PHP_URL_QUERY), $query);
		$windows[] = [
			strtotime($query['interval_startTime']),
			strtotime($query['interval_endTime']),
			$query['aggregation_alignmentPeriod'],
		];
		$clock->advance(2);

		if (!str_contains($query['filter'], 'instance/cpu/utilization')) {
			return new HttpResponse(200, [], '{}');
		}

		return new HttpResponse(200, [], json_encode(['timeSeries' => [[
			'resource' => ['labels' => ['instance_id' => '1001']],
			'points'   => [[
				'interval' => ['endTime' => gmdate('c', CLOUD_GCP_NOW - 300)],
				'value'    => ['doubleValue' => 0.25],
			]],
		]]], JSON_THROW_ON_ERROR));
	}, $clock);

	$metrics = [
		'gce_cpu_pct', 'gce_net_in_Bps', 'gce_net_out_Bps', 'gce_pkt_in_ps', 'gce_pkt_out_ps',
		'gce_dsk_rd_Bps', 'gce_dsk_wr_Bps', 'gce_dsk_rd_ops', 'gce_dsk_wr_ops',
	];
	$requests = array_map(static fn (string $metric) => new MetricRequest(1, GcpDriver::TYPE_INSTANCE, '1001', $metric), $metrics);
	$requests[] = new MetricRequest(1, GcpDriver::TYPE_INSTANCE, '1001', 'gce_mem_used_pct');
	$requests[] = new MetricRequest(2, GcpDriver::TYPE_CLOUDSQL, 'pg-main', 'csql_cpu_pct');
	$requests[] = new MetricRequest(3, GcpDriver::TYPE_HTTPS_LB, 'lb-main', 'glb_req_ps');
	$result = $driver->collect($account, new Secret(''), $requests);

	$start = CLOUD_GCP_NOW - max(600, 2 * $interval);
	expect($result->error)->toBeNull()
		->and($result->observations)->toHaveCount(1)
		->and($result->observations[0]->observedAt)->toBe(CLOUD_GCP_NOW - 300)
		->and($result->observations[0]->fetchedAt)->toBe(CLOUD_GCP_NOW + 2)
		->and(array_slice($windows, 0, 9))->toBe(array_fill(0, 9, [$start - 240, CLOUD_GCP_NOW - 240, $interval . 's']))
		->and(array_slice($windows, 9))->toBe(array_fill(0, 3, [$start, CLOUD_GCP_NOW, $interval . 's']));
})->with([60, 300, 900]);

it('chunks GCP Monitoring instance filters server-side and reports executionErrors and unreachable partial failures', function () {
	$account = cloud_gcp_account(['credential_source' => 'instance']);
	$filters = [];

	[$driver] = cloud_gcp_driver($account, static function (HttpRequest $req) use (&$filters): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'ya29.meta', 'expires_in' => 1800]));
		}

		parse_str((string) parse_url($req->url, PHP_URL_QUERY), $q);
		$filters[] = (string) ($q['filter'] ?? '');

		return new HttpResponse(200, [], (string) json_encode([
			'timeSeries' => [
				[
					'resource' => ['labels' => ['instance_id' => '1001']],
					'points'   => [
						[
							'interval' => ['endTime' => '2024-11-13T23:55:00Z'],
							'value'    => ['doubleValue' => 0.25],
						],
					],
				],
			],
		]));
	});

	$requests = [];

	for ($i = 1; $i <= 55; $i++) {
		$requests[] = new MetricRequest($i, GcpDriver::TYPE_INSTANCE, (string) (1000 + $i), 'gce_cpu_pct');
	}

	$chunked = $driver->collect($account, new Secret(''), $requests);

	expect($chunked->requests)->toBe(2)
		->and($chunked->error)->toBeNull()
		->and($filters)->toHaveCount(2)
		->and($filters[0])->toContain('resource.labels.project_id="my-cacti-prod-1"')
		->and($filters[0])->toContain('resource.labels.instance_id = one_of(')
		->and($filters[1])->toContain('"1055"')
		->and($driver->estimate($requests, 300)->requestsPerCollection)->toBe(2);

	// HTTP 200 with valid points AND nonempty unreachable retains valid points and reports Transient error.
	[$unreachableDriver] = cloud_gcp_driver($account, static function (HttpRequest $req): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'ya29.meta', 'expires_in' => 1800]));
		}

		return new HttpResponse(200, [], (string) json_encode([
			'timeSeries'  => [
				[
					'resource' => ['labels' => ['instance_id' => '1001']],
					'points'   => [
						[
							'interval' => ['endTime' => '2024-11-13T23:55:00Z'],
							'value'    => ['doubleValue' => 0.5],
						],
					],
				],
			],
			'unreachable' => ['projects/other-scoped-project'],
		]));
	});

	$partial = $unreachableDriver->collect($account, new Secret(''), [$requests[0]]);
	expect($partial->observations)->toHaveCount(1)
		->and($partial->observations[0]->value)->toBe(50.0)
		->and($partial->error)->toBe(\Somethingwithproof\Cloud\ErrorClass::Transient);

	// HTTP 200 with empty timeSeries AND executionErrors code 7 is distinguished from a clean empty response.
	[$execErrDriver] = cloud_gcp_driver($account, static function (HttpRequest $req): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'ya29.meta', 'expires_in' => 1800]));
		}

		return new HttpResponse(200, [], (string) json_encode([
			'executionErrors' => [['code' => 7, 'message' => 'denied']],
		]));
	});

	$execErr = $execErrDriver->collect($account, new Secret(''), [$requests[0]]);
	expect($execErr->observations)->toBe([])
		->and($execErr->error)->toBe(\Somethingwithproof\Cloud\ErrorClass::Permission);
});

it('retains valid points but stops paging, chunking and reading other metrics on a Monitoring throttle', function (
	array $errors,
	array $headers,
	ErrorClass $expectedError,
	int $expectedWait,
	int $expectedCalls
) {
	$account = cloud_gcp_account(['credential_source' => 'instance']);
	$calls   = 0;

	[$driver] = cloud_gcp_driver($account, static function (HttpRequest $req) use (&$calls, $errors, $headers): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'ya29.meta', 'expires_in' => 1800]));
		}

		if (++$calls > 1) {
			return new HttpResponse(200, [], '{}');
		}

		return new HttpResponse(200, $headers, json_encode([
			'executionErrors' => $errors,
			'nextPageToken'   => 'page2',
			'timeSeries'      => [[
				'resource' => ['labels' => ['instance_id' => '1001']],
				'points'   => [[
					'interval' => ['endTime' => '2024-11-13T23:55:00Z'],
					'value'    => ['doubleValue' => 0.5],
				]],
			]],
		], JSON_THROW_ON_ERROR));
	});

	$requests = [];

	for ($i = 1; $i <= 51; $i++) {
		$requests[] = new MetricRequest($i, GcpDriver::TYPE_INSTANCE, (string) (1000 + $i), 'gce_cpu_pct');
	}

	$requests[] = new MetricRequest(1, GcpDriver::TYPE_INSTANCE, '1001', 'gce_net_in_Bps');
	$result     = $driver->collect($account, new Secret(''), $requests);

	expect($calls)->toBe($expectedCalls)
		->and($result->requests)->toBe($expectedCalls)
		->and($result->error)->toBe($expectedError)
		->and($result->retryAfter)->toBe($expectedWait)
		->and($result->observations)->toHaveCount(1)
		->and($result->observations[0]->value)->toBe(50.0);
})->with([
	'throttle'             => [[['code' => 8]], ['retry-after' => '900'], ErrorClass::Throttled, 900, 1],
	'no delay specified'   => [[['code' => 8]], [], ErrorClass::Throttled, 0, 1],
	'permission and quota' => [[['code' => 7], ['code' => 8]], ['retry-after' => '7200'], ErrorClass::Permission, 3600, 1],
	'non-throttle error'   => [[['code' => 14]], ['retry-after' => '900'], ErrorClass::Transient, 0, 4],
]);

it('reads only used memory regardless of the order of Ops Agent states', function (array $states, ?float $expected) {
	$account = cloud_gcp_account(['credential_source' => 'instance']);
	[$driver, $http] = cloud_gcp_driver($account, static function (HttpRequest $req) use ($states): HttpResponse {
		if ($req->url === GcpAuth::METADATA_URL) {
			return new HttpResponse(200, [], json_encode(['access_token' => 'fixture', 'expires_in' => 1800], JSON_THROW_ON_ERROR));
		}

		$series = [];

		foreach ($states as $state => $value) {
			$series[] = [
				'metric'   => ['labels' => $state === '' ? [] : ['state' => $state]],
				'resource' => ['labels' => ['instance_id' => '1001']],
				'points'   => [[
					'interval' => ['endTime' => '2024-11-13T23:55:00Z'],
					'value'    => ['doubleValue' => $value],
				]],
			];
		}

		return new HttpResponse(200, [], json_encode(['timeSeries' => $series], JSON_THROW_ON_ERROR));
	});

	$result = $driver->collect($account, new Secret(''), [
		new MetricRequest(1, GcpDriver::TYPE_INSTANCE, '1001', 'gce_mem_used_pct'),
	]);
	parse_str((string) parse_url($http->sent[1]->url, PHP_URL_QUERY), $query);

	expect($result->error)->toBeNull()
		->and(array_column($result->observations, 'value'))->toBe($expected === null ? [] : [$expected])
		->and($query['filter'])->toContain('metric.labels.state="used"', 'resource.labels.instance_id="1001"');
})->with([
	'free first'      => [['free' => 8, 'used' => 72, 'cached' => 20], 72.0],
	'used first'      => [['used' => 72, 'free' => 8, 'cached' => 20], 72.0],
	'zero used'       => [['cached' => 100, 'used' => 0], 0.0],
	'no used series'  => [['cached' => 20, 'free' => 80], null],
	'no state label'  => [['' => 71.4], null],
]);
