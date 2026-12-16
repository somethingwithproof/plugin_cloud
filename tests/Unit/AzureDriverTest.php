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
use Somethingwithproof\Cloud\AzureAuth;
use Somethingwithproof\Cloud\AzureDriver;
use Somethingwithproof\Cloud\DriverError;
use Somethingwithproof\Cloud\ErrorClass;
use Somethingwithproof\Cloud\FixedClock;
use Somethingwithproof\Cloud\GuardedTransport;
use Somethingwithproof\Cloud\HttpRequest;
use Somethingwithproof\Cloud\HttpResponse;
use Somethingwithproof\Cloud\HttpTransport;
use Somethingwithproof\Cloud\MetricRequest;
use Somethingwithproof\Cloud\OutboundPolicy;
use Somethingwithproof\Cloud\RefusingTransport;
use Somethingwithproof\Cloud\RequestBudget;
use Somethingwithproof\Cloud\Secret;
use Somethingwithproof\Cloud\TransportError;
use Somethingwithproof\Cloud\VerifyStatus;

const CLOUD_AZ_NOW    = 1731542400;
const CLOUD_AZ_TENANT = '0f8fad5b-d9cb-469f-a165-70867728950e';
const CLOUD_AZ_SUB    = '7c9e6679-7425-40de-944b-e07fc1f90ae7';

function cloud_az_account(array $override = []): Account {
	return Account::fromRow($override + [
		'id'                => 41,
		'provider'          => 'azure',
		'name'              => 'Azure Prod',
		'poller_id'         => 1,
		'scope'             => json_encode([
			'tenant'       => CLOUD_AZ_TENANT,
			'subscription' => CLOUD_AZ_SUB,
			'regions'      => 'eastus',
		]),
		'credential_source' => 'vault',
		'collect_interval'  => 300,
		'discover_interval' => 3600,
		'request_share'     => 50,
		'admin_state'       => 'enabled',
	]);
}

function cloud_az_cred(array $extra = []): Secret {
	return new Secret((string) json_encode($extra + [
		'client_id'     => '11111111-2222-3333-4444-555555555555',
		'client_secret' => 'test-secret-value',
	]));
}

/**
 * @return array{AzureDriver, object{sent: list<HttpRequest>}}
 */
function cloud_az_driver(Account $account, Closure $answer): array {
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

	$probe = new AzureDriver($inner, new FixedClock(CLOUD_AZ_NOW));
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

	return [new AzureDriver($guard, new FixedClock(CLOUD_AZ_NOW)), $inner];
}

it('preserves the one-day Azure identity token limit for callers supplying a timestamp', function () {
	$http = $this->createStub(HttpTransport::class);
	$http->method('send')->willReturn(new HttpResponse(200, [], '{"access_token":"sample","expires_in":90000}'));

	$result = AzureAuth::acquireManagedIdentityToken($http, AzureAuth::ARM_RESOURCE, CLOUD_AZ_NOW);
	expect($result['expiresAt'])->toBe(CLOUD_AZ_NOW + 86400);
});

it('preserves the token throttle delay without sending Azure metrics requests', function (
	int $status,
	string $delay,
	ErrorClass $error,
	int $wait
) {
	$account = cloud_az_account();
	[$driver, $http] = cloud_az_driver($account, static fn () => new HttpResponse($status, ['retry-after' => $delay], '{}'));
	$vm = 'eastus|/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm1';

	$result = $driver->collect($account, cloud_az_cred(), [
		new MetricRequest(1, AzureDriver::TYPE_VM, $vm, 'azvm_cpu_pct'),
	]);

	expect($http->sent)->toHaveCount(1)
		->and($http->sent[0]->url)->toBe('https://login.microsoftonline.com/' . CLOUD_AZ_TENANT . '/oauth2/v2.0/token')
		->and($result->observations)->toBe([])
		->and($result->error)->toBe($error)
		->and($result->retryAfter)->toBe($wait);
})->with([
	'seconds'         => [429, '900', ErrorClass::Throttled, 900],
	'bounded wait'    => [529, '86400', ErrorClass::Throttled, 3600],
	'invalid request' => [400, '900', ErrorClass::Auth, 0],
	'not a throttle'  => [403, '900', ErrorClass::Permission, 0],
]);

it('encodes Entra ID client credentials form per Microsoft docs and refuses certificate assertions', function () {
	$body = AzureAuth::buildClientCredentialsBody(
		'11111111-2222-3333-4444-555555555555',
		'secret+value/1=',
		AzureAuth::ARM_SCOPE
	);

	expect($body)->toBe(
		'client_id=11111111-2222-3333-4444-555555555555'
			. '&scope=https%3A%2F%2Fmanagement.azure.com%2F.default'
			. '&client_secret=secret%2Bvalue%2F1%3D'
			. '&grant_type=client_credentials'
	);

	$account  = cloud_az_account();
	[$driver] = cloud_az_driver($account, static fn (): HttpResponse => new HttpResponse(200, [], '{}'));
	$certCred = new Secret((string) json_encode(['client_id' => 'abc', 'client_certificate' => 'pem']));

	expect($driver->verify($account, $certCred))->toBe(VerifyStatus::Config);
});

it('discovers VMs via Resource Graph with eventual-consistency deduplication and pagination', function () {
	$account = cloud_az_account();
	$vm1     = '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm-1';
	$vm2     = '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm-2';
	$pages   = 0;

	[$driver, $http] = cloud_az_driver($account, static function (HttpRequest $req) use ($vm1, $vm2, &$pages): HttpResponse {
		if (str_contains($req->url, 'login.microsoftonline.com')) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'arm-token', 'expires_in' => 3600]));
		}

		$pages++;

		if ($pages === 1) {
			return new HttpResponse(200, [], (string) json_encode([
				'data'       => [
					['id' => $vm1, 'name' => 'vm-1', 'location' => 'eastus'],
				],
				'$skipToken' => 'page-2-token',
				'count'      => 1,
				'totalRecords' => 2,
			]));
		}

		// Page 2 repeats vm-1 (eventual consistency) and adds vm-2.
		return new HttpResponse(200, [], (string) json_encode([
			'data' => [
				['id' => strtoupper($vm1), 'name' => 'vm-1', 'location' => 'eastus'],
				['id' => $vm2, 'name' => 'vm-2', 'location' => 'eastus'],
				['id' => $vm2 . '-west', 'name' => 'vm-west', 'location' => 'westus'],
			],
			'resultTruncated' => 'false',
			'count'           => 3,
			'totalRecords'    => 3,
		]));
	});

	$inventory = $driver->discover($account, cloud_az_cred());

	expect($inventory->requests)->toBe(2)
		->and(json_decode($http->sent[2]->body, true)['options']['$skipToken'])->toBe('page-2-token')
		->and($inventory->resources)->toHaveCount(2)
		->and($inventory->resources[0]->providerId)->toBe('eastus|' . $vm1)
		->and($inventory->resources[1]->providerId)->toBe('eastus|' . $vm2);
});

it('rejects incomplete Resource Graph pages before earlier rows can replace the inventory', function (
	array $lastPage,
	ErrorClass $expected
) {
	$account = cloud_az_account();
	[$driver, $http] = cloud_az_driver($account, static function (HttpRequest $req) use ($lastPage): HttpResponse {
		if (str_contains($req->url, 'login.microsoftonline.com')) {
			return new HttpResponse(200, [], '{"access_token":"arm-token","expires_in":3600}');
		}

		$body = json_decode($req->body, true);
		$page = isset($body['options']['$skipToken']) ? $lastPage : [
			'data' => [[
				'id'       => '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm1',
				'location' => 'eastus',
			]],
			'$skipToken' => 'next',
		];

		return new HttpResponse(200, [], (string) json_encode($page));
	});

	expect(fn () => $driver->discover($account, cloud_az_cred()))->toThrow(function (DriverError $error) use ($expected) {
		expect($error->errorClass)->toBe($expected);
	});
	expect($http->sent)->toHaveCount(3);
})->with([
	'truncated without continuation' => [['data' => [], 'resultTruncated' => 'true'], ErrorClass::Transient],
	'boolean truncation flag'         => [['data' => [], 'resultTruncated' => true], ErrorClass::Transient],
	'missing data'                    => [['count' => 1], ErrorClass::Malformed],
	'empty object instead of list'    => [['data' => (object) []], ErrorClass::Malformed],
	'mismatched page count'           => [['data' => [], 'count' => 1, 'totalRecords' => 1], ErrorClass::Malformed],
	'invalid continuation'            => [['data' => [], '$skipToken' => 123], ErrorClass::Malformed],
	'invalid truncation flag'         => [['data' => [], 'resultTruncated' => 'unknown'], ErrorClass::Malformed],
	'invalid VM list'                 => [['data' => ['rows' => []]], ErrorClass::Malformed],
	'non-object VM'                   => [['data' => [null]], ErrorClass::Malformed],
	'invalid VM row'                  => [['data' => [['location' => 'eastus']]], ErrorClass::Malformed],
	'missing VM location'             => [['data' => [[
		'id' => '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm2',
	]]], ErrorClass::Malformed],
]);

it('accepts an empty complete Resource Graph inventory', function () {
	$account = cloud_az_account();
	[$driver] = cloud_az_driver($account, static fn (HttpRequest $req): HttpResponse =>
		str_contains($req->url, 'login.microsoftonline.com')
			? new HttpResponse(200, [], '{"access_token":"arm-token","expires_in":3600}')
			: new HttpResponse(200, [], '{"data":[],"count":0,"totalRecords":0,"resultTruncated":false}'));

	expect($driver->discover($account, cloud_az_cred())->resources)->toBe([]);
});

it('rejects a single Resource Graph page with fewer rows than its reported total', function () {
	$account = cloud_az_account();
	[$driver] = cloud_az_driver($account, static fn (HttpRequest $req): HttpResponse =>
		str_contains($req->url, 'login.microsoftonline.com')
			? new HttpResponse(200, [], '{"access_token":"arm-token","expires_in":3600}')
			: new HttpResponse(200, [], '{"data":[],"count":0,"totalRecords":2}'));

	expect(fn () => $driver->discover($account, cloud_az_cred()))->toThrow(DriverError::class);
});

it('batches Azure Monitor metrics:getBatch up to 50 resources, handles 429/529 throttling, and supports IMDS', function () {
	$account = cloud_az_account();
	$batches = [];

	[$driver] = cloud_az_driver($account, static function (HttpRequest $req) use (&$batches): HttpResponse {
		if (str_contains($req->url, 'login.microsoftonline.com')) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'metrics-token', 'expires_in' => 3600]));
		}

		$decoded   = json_decode($req->body ?? '', true, 16, JSON_THROW_ON_ERROR);
		$batches[] = count($decoded['resourceids']);
		$firstId   = $decoded['resourceids'][0];

		return new HttpResponse(200, [], (string) json_encode([
			'values' => [
				[
					'resourceid' => $firstId,
					'value'      => [
						[
							'name'       => ['value' => 'Network In Total'],
							'timeseries' => [
								['data' => [['timeStamp' => '2024-11-13T23:55:00Z', 'total' => 12000.0]]],
							],
						],
					],
				],
			],
		]));
	});

	$requests = [];

	for ($i = 1; $i <= 55; $i++) {
		$armId      = '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm-' . $i;
		$requests[] = new MetricRequest($i, AzureDriver::TYPE_VM, 'eastus|' . $armId, 'azvm_net_in_Bps');
	}

	$result = $driver->collect($account, cloud_az_cred(), $requests);

	expect($batches)->toBe([50, 5])
		->and($result->requests)->toBe(2)
		->and($result->error)->toBeNull()
		// 12000 bytes / 60s = 200 B/s.
		->and($result->observations[0]->value)->toBe(200.0);

	// 529 throttling response with Retry-After.
	[$throttled] = cloud_az_driver($account, static function (HttpRequest $req): HttpResponse {
		if (str_contains($req->url, 'login.microsoftonline.com')) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'metrics-token', 'expires_in' => 3600]));
		}

		return new HttpResponse(529, ['retry-after' => '180'], '{}');
	});

	$throttledResult = $throttled->collect($account, cloud_az_cred(), [$requests[0]]);

	expect($throttledResult->error)->toBe(ErrorClass::Throttled)
		->and($throttledResult->retryAfter)->toBe(180);

	// Managed identity IMDS path (strictly gated to Instance accounts).
	$probe = new AzureDriver(
		new class () implements HttpTransport {
			public function send(HttpRequest $request): HttpResponse {
				return new HttpResponse(200, [], '{}');
			}
		},
		new FixedClock(CLOUD_AZ_NOW)
	);
	expect(fn () => $probe->endpoints($account)->check('http://169.254.169.254/metadata/identity/oauth2/token'))
		->toThrow(TransportError::class);

	$miAccount = cloud_az_account(['credential_source' => 'instance']);
	[$miDriver, $miHttp] = cloud_az_driver($miAccount, static function (HttpRequest $req): HttpResponse {
		if (str_contains($req->url, '169.254.169.254')) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'mi-token', 'expires_in' => 3600]));
		}

		return new HttpResponse(200, [], (string) json_encode(['value' => []]));
	});

	// With no VM available in configured regions, verify() distinguishes untested metrics access from full Ok.
	expect($miDriver->verify($miAccount, new Secret('')))->toBe(VerifyStatus::Partial)
		->and(VerifyStatus::Partial->message())->not->toBe(VerifyStatus::Ok->message())
		->and($miHttp->sent[0]->headers['Metadata'] ?? null)->toBe('true');

	// Estimate check for 55 VMs across 1 aggregation = 2 batch calls per collection.
	$estimate = $driver->estimate($requests, 300);
	expect($estimate->requestsPerCollection)->toBe(2)
		->and($estimate->requestsPerMonth)->toBe(2 * 8640)
		->and($estimate->monthlyCost)->toBeGreaterThan(0.0);
});

it('estimates the Azure batches sent for each region, namespace and aggregation', function () {
	$account = cloud_az_account([
		'scope' => json_encode(['tenant' => CLOUD_AZ_TENANT, 'subscription' => CLOUD_AZ_SUB, 'regions' => 'eastus,westus']),
	]);
	[$driver] = cloud_az_driver($account, static function (HttpRequest $request): HttpResponse {
		return str_contains($request->url, 'login.microsoftonline.com')
			? new HttpResponse(200, [], '{"access_token":"metrics-token","expires_in":3600}')
			: new HttpResponse(200, [], '{"values":[]}');
	});
	$base = '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/';
	$vm   = $base . 'Microsoft.Compute/virtualMachines/';
	$net  = 'eastus|' . $base . 'Microsoft.Network/';
	$requests = [
		new MetricRequest(1, AzureDriver::TYPE_VM, 'eastus|' . $vm . 'vm1', 'azvm_cpu_pct'),
		new MetricRequest(1, AzureDriver::TYPE_VM, 'eastus|' . $vm . 'vm1', 'azvm_net_in_Bps'),
		new MetricRequest(2, AzureDriver::TYPE_VM, 'westus|' . $vm . 'vm2', 'azvm_cpu_pct'),
		new MetricRequest(3, AzureDriver::TYPE_APPGW, $net . 'applicationGateways/gw', 'azgw_healthy_hosts'),
		new MetricRequest(4, AzureDriver::TYPE_APPGW, $net . 'loadBalancers/lb', 'azgw_healthy_hosts'),
	];

	$result   = $driver->collect($account, cloud_az_cred(), $requests);
	$estimate = $driver->estimate($requests, 300);

	expect($result->error)->toBeNull()
		->and($result->requests)->toBe(5)
		->and($estimate->requestsPerCollection)->toBe($result->requests)
		->and($estimate->requestsPerMonth)->toBe(43200)
		->and($estimate->monthlyCost)->toBe(0.432);
});

it('ignores Azure batch errors only for metrics requested exclusively on other VMs', function (
	mixed $failedName,
	?ErrorClass $expected,
) {
	$account  = cloud_az_account();
	$vm       = '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm';
	$requests = [
		new MetricRequest(1, AzureDriver::TYPE_VM, 'eastus|' . $vm . '1', 'azvm_cpu_pct'),
		new MetricRequest(2, AzureDriver::TYPE_VM, 'eastus|' . $vm . '2', 'azvm_mem_avail'),
	];
	[$driver] = cloud_az_driver($account, static function (HttpRequest $request) use ($failedName, $vm): HttpResponse {
		if (str_contains($request->url, 'login.microsoftonline.com')) {
			return new HttpResponse(200, [], '{"access_token":"metrics-token","expires_in":3600}');
		}

		parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);
		expect($query['metricnames'])->toBe('Percentage CPU,Available Memory Bytes')
			->and(json_decode($request->body ?? '', true, 16, JSON_THROW_ON_ERROR)['resourceids'])->toBe([$vm . '1', $vm . '2']);

		$point = static fn (string $name, int $value): array => [
			'name'       => ['value' => $name],
			'timeseries' => [['data' => [['timeStamp' => '2024-11-13T23:55:00Z', 'average' => $value]]]],
		];
		$first = [['name' => $failedName, 'errorCode' => 'InvalidSamplingType']];

		if ($failedName !== 'Percentage CPU') {
			$first[] = $point('Percentage CPU', 23);
		}

		return new HttpResponse(200, [], json_encode(['values' => [
			['resourceid' => $vm . '1', 'value' => $first],
			['resourceid' => $vm . '2', 'value' => [$point('Available Memory Bytes', 4096)]],
		]], JSON_THROW_ON_ERROR));
	});

	$result = $driver->collect($account, cloud_az_cred(), $requests);
	expect($result->requests)->toBe(1)
		->and($driver->estimate($requests, 300, $account)->requestsPerCollection)->toBe(1)
		->and(array_column($result->observations, 'value', 'resourceId'))
		->toBe($failedName === 'Percentage CPU' ? [2 => 4096.0] : [1 => 23.0, 2 => 4096.0])
		->and($result->error)->toBe($expected);
})->with([
	'other VM only' => [['value' => 'Available Memory Bytes'], null],
	'selected'      => ['Percentage CPU', ErrorClass::Transient],
	'unnamed'       => [null, ErrorClass::Transient],
	'outside batch' => ['Disk Read Operations/Sec', ErrorClass::Transient],
	'unknown'       => ['Unknown Metric', ErrorClass::Transient],
]);

it('keeps the first affordable Azure series in order across batch boundaries', function () {
	$account = cloud_az_account(['monthly_ceiling' => 0.0864]);
	$driver  = new AzureDriver(new RefusingTransport(), new FixedClock(CLOUD_AZ_NOW));
	$base    = '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/';
	$wanted  = [];

	for ($id = 1; $id <= 51; $id++) {
		$armId    = ($id === 1 ? '' : 'eastus|') . $base . $id;
		$wanted[] = new MetricRequest($id, AzureDriver::TYPE_VM, $armId, 'azvm_cpu_pct');
		$wanted[] = new MetricRequest($id, AzureDriver::TYPE_VM, $armId, 'azvm_dsk_rd_ops');
	}

	// Both metrics on each of the first 50 VMs fit in a single Average batch.
	[$fit, $left] = RequestBudget::split($account, $driver, $wanted, 0);
	expect($fit)->toBe(array_slice($wanted, 0, 100))
		->and($left)->toBe(array_slice($wanted, 100));
});

it('stops before the first unaffordable Azure batch even when later metrics could share the first call', function () {
	$account = cloud_az_account(['monthly_ceiling' => 0.10]);
	$driver  = new AzureDriver(new RefusingTransport(), new FixedClock(CLOUD_AZ_NOW));
	$base    = 'eastus|/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/';
	$wanted  = [
		new MetricRequest(1, AzureDriver::TYPE_VM, $base . 'vm1', 'azvm_cpu_pct'),
		new MetricRequest(1, AzureDriver::TYPE_VM, $base . 'vm1', 'azvm_net_in_Bps'),
		new MetricRequest(2, AzureDriver::TYPE_VM, $base . 'vm2', 'azvm_cpu_pct'),
		new MetricRequest(3, AzureDriver::TYPE_VM, $base . 'vm3', 'azvm_cpu_pct'),
	];

	expect(RequestBudget::split($account, $driver, $wanted, 0))->toBe([[$wanted[0]], array_slice($wanted, 1)]);
});

it('compares the Azure ceiling before rounding the monthly preview', function () {
	$account = cloud_az_account(['collect_interval' => 420, 'monthly_ceiling' => 0.0617]);
	$driver  = new AzureDriver(new RefusingTransport(), new FixedClock(CLOUD_AZ_NOW));
	$id      = 'eastus|/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm';
	$wanted  = [new MetricRequest(1, AzureDriver::TYPE_VM, $id, 'azvm_cpu_pct')];

	// 6,172 calls cost $0.06172, above a ceiling equal to the four-decimal preview.
	expect($driver->estimate($wanted, 420)->monthlyCost)->toBe(0.0617)
		->and(RequestBudget::split($account, $driver, $wanted, 0))->toBe([[], $wanted]);
});

it('verifies Azure Monitor metrics:getBatch access when a VM is available and reports permission failures', function () {
	$account = cloud_az_account();
	$vmId    = '/subscriptions/' . CLOUD_AZ_SUB . '/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/vm-probe';

	[$okDriver, $okHttp] = cloud_az_driver($account, static function (HttpRequest $req) use ($vmId): HttpResponse {
		if (str_contains($req->url, 'login.microsoftonline.com')) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'tok', 'expires_in' => 3600]));
		}

		if (str_contains($req->url, '/providers/Microsoft.Compute/virtualMachines')) {
			return new HttpResponse(200, [], (string) json_encode([
				'value' => [
					['id' => $vmId, 'location' => 'eastus'],
				],
			]));
		}

		return new HttpResponse(200, [], (string) json_encode(['values' => []]));
	});

	expect($okDriver->verify($account, cloud_az_cred()))->toBe(VerifyStatus::Ok)
		->and($okHttp->sent)->toHaveCount(4)
		->and($okHttp->sent[3]->url)->toContain('eastus.metrics.monitor.azure.com')
		->and($okHttp->sent[3]->url)->toContain('/metrics:getBatch');

	// Principal can list VMs via ARM but lacks Monitoring Reader on Azure Monitor.
	[$deniedDriver] = cloud_az_driver($account, static function (HttpRequest $req) use ($vmId): HttpResponse {
		if (str_contains($req->url, 'login.microsoftonline.com')) {
			return new HttpResponse(200, [], (string) json_encode(['access_token' => 'tok', 'expires_in' => 3600]));
		}

		if (str_contains($req->url, '/providers/Microsoft.Compute/virtualMachines')) {
			return new HttpResponse(200, [], (string) json_encode([
				'value' => [
					['id' => $vmId, 'location' => 'eastus'],
				],
			]));
		}

		return new HttpResponse(403, [], '{"error":{"code":"AuthorizationFailed"}}');
	});

	expect($deniedDriver->verify($account, cloud_az_cred()))->toBe(VerifyStatus::Permission);
});
