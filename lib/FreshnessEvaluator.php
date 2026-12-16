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
 * Freshness of a datapoint from its provider timestamp (REQ-STATE-002).
 *
 * A value is current within the metric's period plus its publication delay
 * plus the collection interval, delayed up to twice that, and stale beyond.
 * A datapoint stamped in the future by more than the allowance means the
 * poller's clock or the provider's disagrees, and the value is unknown with
 * reason clock_skew (REQ-STATE-005). The fetch time never counts: a recent
 * fetch of an old datapoint is still old.
 */
final class FreshnessEvaluator {
	/**
	 * Maximum permitted future clock skew in seconds before flagging clock_skew.
	 */
	public const SKEW_ALLOWANCE = 120;

	/**
	 * Construct a freshness evaluator backed by the given clock.
	 *
	 * @param Clock $clock wall clock for age calculations
	 */
	public function __construct(private readonly Clock $clock) {
	}

	/**
	 * The state of a cached datapoint as the health page counts it and the
	 * script server serves it. Without catalog timing, the collection
	 * interval stands in for the period with no extra publication delay.
	 *
	 * @return string a Freshness value, 'unknown', or the cache status
	 */
	public function state(Observation $observation, string $status, int $collectInterval): string {
		if ($observation->value === null) {
			return 'unknown';
		}

		if ($status !== 'ok') {
			return $status;
		}

		$timing = GcpDriver::metricTiming($observation->metric);

		return $this->evaluate($observation, $timing['period'] ?? $collectInterval, $timing['delay'] ?? 0, $collectInterval)->value;
	}

	/**
	 * Classify a datapoint's freshness against metric period, delay, and interval.
	 *
	 * @param Observation|null $observation     cached datapoint, or null if none
	 * @param int              $period          metric sampling period in seconds
	 * @param int              $delay           provider publication delay in seconds
	 * @param int              $collectInterval account collection interval in seconds
	 * @return Freshness evaluated freshness state
	 */
	public function evaluate(?Observation $observation, int $period, int $delay, int $collectInterval): Freshness {
		if ($observation === null || $observation->observedAt <= 0) {
			return Freshness::Never;
		}

		$age = $this->clock->now() - $observation->observedAt;

		if ($age < -self::SKEW_ALLOWANCE) {
			return Freshness::ClockSkew;
		}

		$window = max(1, $period) + max(0, $delay) + max(1, $collectInterval);

		return match (true) {
			$age <= $window     => Freshness::Current,
			$age <= 2 * $window => Freshness::Delayed,
			default             => Freshness::Stale,
		};
	}
}
