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

use Somethingwithproof\Cloud\FixedClock;
use Somethingwithproof\Cloud\Freshness;
use Somethingwithproof\Cloud\FreshnessEvaluator;
use Somethingwithproof\Cloud\Observation;

it('classifies datapoints by their provider time against period, delay, and interval', function (
	int $age,
	Freshness $expected
) {
	$now   = 1_800_000_000;
	$fresh = new FreshnessEvaluator(new FixedClock($now));

	// Window: 60 s period + 120 s delay + 300 s interval = 480 s.
	expect($fresh->evaluate(new Observation(1, 'cpu', 1.0, $now - $age, $now), 60, 120, 300))->toBe($expected);
})->with([
	[0, Freshness::Current],
	[480, Freshness::Current],
	[481, Freshness::Delayed],
	[960, Freshness::Delayed],
	[961, Freshness::Stale],
	[-120, Freshness::Current],
	[-121, Freshness::ClockSkew],
]);

it('never counts the fetch time as a measurement', function () {
	$now = 1_800_000_000;

	expect(
		(new FreshnessEvaluator(new FixedClock($now)))->evaluate(
			new Observation(1, 'cpu', 1.0, $now - 86400, $now),
			60,
			0,
			300
		)
	)->toBe(Freshness::Stale);
});

it('reports never-observed series as never, and only current or delayed as usable', function () {
	$fresh = new FreshnessEvaluator(new FixedClock(100));

	expect($fresh->evaluate(null, 60, 0, 300))->toBe(Freshness::Never)
		->and($fresh->evaluate(new Observation(1, 'cpu', null, 0, 100), 60, 0, 300))->toBe(Freshness::Never)
		->and(array_map(fn (Freshness $f) => $f->usable(), Freshness::cases()))->toBe([true, true, false, false, false]);
});

it('pins observation rows with NULL, empty, and malformed values', function () {
	expect(
		Observation::fromRow([
			'resource_id' => '3',
			'metric' => 'cpu',
			'value' => null,
			'observed_at' => '',
			'fetched_at' => 'x'
		])
	)
		->toEqual(new Observation(3, 'cpu', null, 0, 0))
		->and(
			Observation::fromRow(['resource_id' => '3', 'metric' => 'cpu', 'value' => 'U'])
		)->toEqual(new Observation(3, 'cpu', null, 0, 0))
		->and(
			Observation::fromRow(['resource_id' => '3', 'metric' => 'cpu', 'value' => '0'])
		)->toEqual(new Observation(3, 'cpu', 0.0, 0, 0))
		->and(Observation::fromRow(['resource_id' => '0', 'metric' => 'cpu']))->toBeNull()
		->and(Observation::fromRow(['resource_id' => '3', 'metric' => '']))->toBeNull();
});

it('pins health rows with unknown states', function () {
	$health = \Somethingwithproof\Cloud\AccountHealth::fromRow([
		'account_id' => '2',
		'collection' => 'weird',
		'error_class' => 'nope',
		'run_duration' => '-1'
	]);

	expect($health->collection)->toBe(\Somethingwithproof\Cloud\CollectionState::Never)
		->and($health->error)->toBeNull()
		->and($health->runDuration)->toBe(0.0)
		->and(\Somethingwithproof\Cloud\AccountHealth::fromRow(['account_id' => '']))->toBeNull();
});

it('ages Compute Engine points by sampling period, publication delay and account interval', function (int $interval) {
	$now   = 1_800_000_000;
	$fresh = new FreshnessEvaluator(new FixedClock($now));
	$age   = 60 + 240 + $interval;
	$state = static fn (int $seconds) => $fresh->state(new Observation(1, 'gce_cpu_pct', 0.0, $now - $seconds, $now), 'ok', $interval);

	expect($state(240))->toBe('current')
		->and($state($age))->toBe('current')
		->and($state($age + 1))->toBe('delayed')
		->and($state(2 * $age))->toBe('delayed')
		->and($state(2 * $age + 1))->toBe('stale')
		->and($state(-121))->toBe('clock_skew')
		->and($fresh->state(new Observation(1, 'gce_cpu_pct', null, $now, $now), 'ok', $interval))->toBe('unknown')
		->and($fresh->state(new Observation(1, 'gce_cpu_pct', 1.0, $now, $now), 'budget', $interval))->toBe('budget');
})->with([60, 300, 900]);

it('keeps the account freshness window for metrics outside the Compute Engine timing policy', function (string $metric) {
	$now   = 1_800_000_000;
	$fresh = new FreshnessEvaluator(new FixedClock($now));

	expect($fresh->state(new Observation(1, $metric, 0.0, $now - 120, $now), 'ok', 60))->toBe('current')
		->and($fresh->state(new Observation(1, $metric, 0.0, $now - 121, $now), 'ok', 60))->toBe('delayed')
		->and($fresh->state(new Observation(1, $metric, 0.0, $now - 241, $now), 'ok', 60))->toBe('stale');
})->with(['gce_mem_used_pct', 'csql_cpu_pct', 'glb_req_ps', 'azvm_cpu_pct', 'do_mem_free']);

it('has a row in the operations guide for every state and error class', function () {
	$guide = (string) file_get_contents(__DIR__ . '/../../docs/operations.md');
	$cases = [
		...\Somethingwithproof\Cloud\CollectionState::cases(),
		...\Somethingwithproof\Cloud\ErrorClass::cases(),
		...\Somethingwithproof\Cloud\Freshness::cases(),
	];

	foreach ($cases as $case) {
		expect($guide)->toContain('| `' . $case->value . '` |');
	}

	// Every test file the guide names exists.
	preg_match_all('#`(tests/[a-z_/]+\.php)`#', $guide, $m);
	expect($m[1])->not->toBe([]);

	foreach (array_unique($m[1]) as $file) {
		expect(is_file(__DIR__ . '/../../' . $file))->toBeTrue($file);
	}
});
