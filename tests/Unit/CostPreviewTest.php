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
use Somethingwithproof\Cloud\AwsDriver;
use Somethingwithproof\Cloud\AzureDriver;
use Somethingwithproof\Cloud\CostPreview;
use Somethingwithproof\Cloud\DigitalOceanDriver;
use Somethingwithproof\Cloud\Drivers;
use Somethingwithproof\Cloud\EstimateView;
use Somethingwithproof\Cloud\FixedClock;
use Somethingwithproof\Cloud\RefusingTransport;
use Somethingwithproof\Cloud\ResourceRepository;
use Somethingwithproof\Cloud\SeriesRepository;

/*
 * #41's acceptance: estimates for a fixture selection match hand-computed
 * values. Three Droplets and one load balancer, collected every 300 s, so a
 * series costs 12 requests an hour and 8,640 a month (30 days).
 */

function cloud_cost_account(array $row = []): Account {
	return Account::fromRow($row + [
		'id'                => 4,
		'provider'          => 'digitalocean',
		'name'              => 'Ops',
		'credential_source' => 'vault',
		'collect_interval'  => 300,
		'request_share'     => 50,
		'admin_state'       => 'enabled',
	]);
}

/**
 * @param list<string> $collected Droplet metrics the collector reads, one series each on d1
 */
function cloud_cost_world(array $collected = ['do_cpu_pct', 'do_load_1']): void {
	$GLOBALS['__cloud_db_rows'] = [
		'FROM plugin_cloud_resource' => fn (string $sql, array $params): array => match ($params[1]) {
			'droplet'       => [
				['id' => 1, 'provider_id' => '101', 'name' => 'a', 'first_seen' => 0],
				['id' => 2, 'provider_id' => '102', 'name' => 'b', 'first_seen' => 0],
				['id' => 3, 'provider_id' => '103', 'name' => 'c', 'first_seen' => 0],
			],
			'load_balancer' => [
				['id' => 9, 'provider_id' => '4de7ac8b-495b-4884-9a69-1050c6793cd6', 'name' => 'lb', 'first_seen' => 0],
			],
			default         => [],
		},
		'FROM plugin_cloud_series'   => array_map(fn (string $metric): array => [
			'resource_id' => 1,
			'type'        => 'droplet',
			'provider_id' => '101',
			'metric'      => $metric,
		], $collected),
	];
}

function cloud_cost_view(): EstimateView {
	$clock = new FixedClock(1_800_000_000);

	return new EstimateView(
		new CostPreview(new ResourceRepository(false, $clock), new SeriesRepository(false)),
		Drivers::production()
	);
}

function cloud_cost_driver(): DigitalOceanDriver {
	return new DigitalOceanDriver(new RefusingTransport(), new FixedClock(1_800_000_000));
}

it('previews unprefixed AWS resources in the same batch as the first configured region', function () {
	$account = cloud_cost_account([
		'provider'        => 'aws',
		'scope'           => json_encode(['account_id' => '123456789012', 'regions' => 'sa-east-1,us-east-1']),
		'monthly_ceiling' => 0.25,
	]);
	$clock   = new FixedClock(1_800_000_000);
	$driver  = new AwsDriver(new RefusingTransport(), $clock);
	$preview = new CostPreview(new ResourceRepository(false, $clock), new SeriesRepository(false));

	$GLOBALS['__cloud_db_rows'] = [
		'FROM plugin_cloud_series' => [
			['resource_id' => 1, 'type' => AwsDriver::TYPE_ELB, 'provider_id' => 'app/example/0123456789abcdef', 'metric' => 'alb_req_ps'],
			['resource_id' => 2, 'type' => AwsDriver::TYPE_EC2, 'provider_id' => 'sa-east-1/i-01234567', 'metric' => 'ec2_cpu_pct'],
			['resource_id' => 3, 'type' => AwsDriver::TYPE_EC2, 'provider_id' => 'us-east-1/i-01234567', 'metric' => 'ec2_cpu_pct'],
		],
	];

	try {
		$requested = $preview->requested($account, $driver);
		$collected = $preview->collected($account, $driver);

		expect($requested->requestsPerCollection)->toBe(2)
			->and($requested->monthlyCost)->toBe(0.3283)
			->and($collected->requestsPerCollection)->toBe(1)
			->and($collected->monthlyCost)->toBe(0.2419);
	} finally {
		$GLOBALS['__cloud_db_rows'] = [];
	}
});

it('previews Azure batches using the account default region before and after applying the ceiling', function () {
	$account = cloud_cost_account([
		'provider'        => 'azure',
		'scope'           => json_encode(['regions' => 'westus,eastus']),
		'monthly_ceiling' => 0.10,
	]);
	$clock   = new FixedClock(1_800_000_000);
	$driver  = new AzureDriver(new RefusingTransport(), $clock);
	$preview = new CostPreview(new ResourceRepository(false, $clock), new SeriesRepository(false));
	$base    = '/subscriptions/7c9e6679-7425-40de-944b-e07fc1f90ae7/resourceGroups/rg1/providers/Microsoft.Compute/virtualMachines/';
	$GLOBALS['__cloud_db_rows'] = [
		'FROM plugin_cloud_series' => [
			['resource_id' => 1, 'type' => AzureDriver::TYPE_VM, 'provider_id' => $base . 'a', 'metric' => 'azvm_cpu_pct'],
			['resource_id' => 2, 'type' => AzureDriver::TYPE_VM, 'provider_id' => 'westus|' . $base . 'b', 'metric' => 'azvm_cpu_pct'],
			['resource_id' => 3, 'type' => AzureDriver::TYPE_VM, 'provider_id' => 'eastus|' . $base . 'c', 'metric' => 'azvm_cpu_pct'],
		],
	];

	try {
		$requested = $preview->requested($account, $driver);
		$collected = $preview->collected($account, $driver);

		expect($requested->requestsPerCollection)->toBe(2)
			->and($requested->monthlyCost)->toBe(0.1728)
			->and($collected->requestsPerCollection)->toBe(1)
			->and($collected->monthlyCost)->toBe(0.0864);
	} finally {
		$GLOBALS['__cloud_db_rows'] = [];
	}
});

it('estimates each graph, everything, and what is collected now from the driver\'s request count', function () {
	cloud_cost_world();

	$rows = array_column(cloud_cost_view()->rows(cloud_cost_account(), cloud_cost_driver()), 'cells');
	$by   = array_column($rows, null, 1);
	$none = 'No charge documented';

	// Account, selection, resources, per hour on one resource, per hour, per month, cost.
	expect($rows[0])->toBe(['Ops', 'Collected now', '-', '-', '-', '24', '17,280', $none])
		->and($rows[1])->toBe(['', 'Every graph on every resource', '-', '-', '-', '624', '449,280', $none])
		->and($by['Droplet: CPU'])->toBe(['', 'Droplet: CPU', '3', '12', '8,640', '36', '25,920', $none])
		->and($by['Droplet: Bandwidth'])->toBe(['', 'Droplet: Bandwidth', '3', '48', '34,560', '144', '103,680', $none])
		->and($by['Droplet: Load Average'])->toBe(['', 'Droplet: Load Average', '3', '36', '25,920', '108', '77,760', $none])
		->and($by['Droplet: Memory'])->toBe(['', 'Droplet: Memory', '3', '48', '34,560', '144', '103,680', $none])
		->and($by['Droplet: Collection Age'])->toBe(['', 'Droplet: Collection Age', '3', '0', '0', '0', '0', $none])
		->and($by['Load Balancer: Throughput'])->toBe(['', 'Load Balancer: Throughput', '1', '60', '43,200', '60', '43,200', $none])
		->and($rows)->toHaveCount(2 + 15);
});

it('agrees with the graphs: every graph on every resource is the sum of the graph rows', function () {
	cloud_cost_world();

	$rows  = array_column(cloud_cost_view()->rows(cloud_cost_account(), cloud_cost_driver()), 'cells');
	$total = array_sum(array_map(fn (array $row): int => (int) str_replace(',', '', $row[5]), array_slice($rows, 2)));

	expect($total)->toBe(624);
});

it('names the price source and check date, and that estimates use list prices', function () {
	cloud_cost_world();
	$rows = cloud_cost_view()->rows(cloud_cost_account(), cloud_cost_driver());

	expect($rows[0]['source'])->toBe('https://docs.digitalocean.com/reference/api/reference/openapi.json')
		->and($rows[0]['checked'])->toBe('2026-11-14');

	ob_start();
	cloud_cost_view()->render([cloud_cost_account()]);
	$html = (string) ob_get_clean();

	expect($html)->toContain('Estimates use list prices and exclude discounts and shared free tiers.')
		->and($html)->toContain('href="https://docs.digitalocean.com/reference/api/reference/openapi.json"')
		->and($html)->toContain('checked 2026-11-14.')
		->and($html)->toContain('id="cloud-estimate-4"');
});

it('compares collection and everything with the account\'s request share', function () {
	cloud_cost_world();
	expect(cloud_cost_view()->budgetNote(cloud_cost_account(), cloud_cost_driver()))->toBe([
		'Request share: 2,500 requests per hour, 50 percent of the token limit. Collected now: 24. Every graph: 624. Metric estimate between discovery runs; discovery requests reduce the collection allowance.',
		false,
	]);

	// 1% of 5,000 is 50 an hour; five series are 60.
	cloud_cost_world(['do_cpu_pct', 'do_load_1', 'do_load_5', 'do_load_15', 'do_mem_free']);
	expect(cloud_cost_view()->budgetNote(cloud_cost_account(['request_share' => 1]), cloud_cost_driver()))->toBe([
		'Request share: 50 requests per hour, 1 percent of the token limit. Collected now: 24. Every graph: 624. '
			. 'Collection is capped; the remaining series read U. Metric estimate between discovery runs; discovery requests reduce the collection allowance.',
		true,
	]);
});

it('scales with the interval: every 60 s costs five times every 300 s', function () {
	cloud_cost_world();
	$view = cloud_cost_view();
	$rows = array_column($view->rows(cloud_cost_account(['collect_interval' => 60]), cloud_cost_driver()), 'cells');

	expect($rows[1])->toBe(['', 'Every graph on every resource', '-', '-', '-', '3,120', '2,246,400', 'No charge documented']);
});


it('uses the collector split after discovery spends part of the per-run cap', function () {
	cloud_cost_world(['do_cpu_pct', 'do_load_1', 'do_load_5']);
	$cost = new CostPreview(new ResourceRepository(false, new FixedClock(1_800_000_000)), new SeriesRepository(false));
	$account = cloud_cost_account(['request_share' => 1]);
	$driver = cloud_cost_driver();
	expect(CostPreview::perHour($cost->collected($account, $driver), 300))->toBe(24)
		->and(CostPreview::perHour($cost->collected($account, $driver, 1), 300))->toBe(12)
		->and(CostPreview::perHour($cost->collected($account, $driver, 2), 300))->toBe(0);
});
