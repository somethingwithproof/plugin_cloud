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
 * The Cloud Health page. It shows what the collectors last recorded and
 * never calls a provider. Ages come from datapoint and run times, so a recent
 * page load never looks like a recent measurement.
 *
 * Until the metric catalogs arrive with each driver, freshness uses the
 * account's collection interval as the metric period and no publication
 * delay.
 */
final class HealthPage {
	/**
	 * Entry-point filename for the Cloud Health page.
	 */
	public const FILE = 'cloud_health.php';

	/**
	 * Construct the Cloud Health page presenter.
	 *
	 * @param HealthRepository      $health       account health store
	 * @param ResourceRepository    $resources    discovered resource store
	 * @param ObservationRepository $observations cached observation store
	 * @param FreshnessEvaluator    $freshness    datapoint freshness evaluator
	 * @param HealthWarnings        $warnings     health warning evaluator
	 * @param Clock                 $clock        wall clock for age display
	 */
	public function __construct(
		private readonly HealthRepository $health,
		private readonly ResourceRepository $resources,
		private readonly ObservationRepository $observations,
		private readonly FreshnessEvaluator $freshness,
		private readonly HealthWarnings $warnings,
		private readonly Clock $clock,
	) {
	}

	/**
	 * @param bool          $admin    whether the viewer has Cloud Admin, which alone sees
	 *                                credential state and credential warnings
	 * @param list<Account> $accounts the accounts the viewer may see; the caller
	 *                                applies Cacti's device permissions
	 */
	public function render(Settings $settings, bool $admin, int $pollerInterval, array $accounts): void {
		html_start_box(__('Cloud Warnings', 'cloud'), '100%', '', '3', 'center', '');

		$shown = 0;

		foreach ($this->warnings->for($settings, $accounts, $pollerInterval) as $warning) {
			if ($warning['admin'] && !$admin) {
				continue;
			}

			print '<tr><td class="textError">' . html_escape($warning['message']) . '</td></tr>';
			$shown++;
		}

		if ($shown === 0) {
			print '<tr><td>' . html_escape(__('No warnings.', 'cloud')) . '</td></tr>';
		}

		html_end_box();

		html_start_box(__('Cloud Collection', 'cloud'), '100%', '', '3', 'center', '');

		$headers = [
			__('Account', 'cloud'),
			__('Collection', 'cloud'),
			__('Last Run', 'cloud'),
			__('Series Read', 'cloud'),
			__('Requests', 'cloud'),
			__('Discovery', 'cloud'),
			__('Resources', 'cloud'),
			__('Data', 'cloud')
		];

		if ($admin) {
			array_splice($headers, 1, 0, [__('Credential', 'cloud')]);
		}

		print '<tr class="tableHeader"><th>' . implode('</th><th>', array_map('html_escape', $headers)) . '</th></tr>';

		if ($accounts === []) {
			print '<tr><td colspan="' . count($headers) . '"><em>'
				. html_escape(__('No cloud accounts yet.', 'cloud')) . '</em></td></tr>';
		}

		foreach ($accounts as $account) {
			$row = $this->row($account);

			if ($admin) {
				array_splice($row, 1, 0, [$account->verifyStatus->message()]);
			}

			print '<tr class="tableRow"><td>' . implode('</td><td>', array_map('html_escape', $row)) . '</td></tr>';
		}

		html_end_box();
	}

	/**
	 * The cells of one account's row, as plain text.
	 *
	 * @return list<string>
	 */
	public function row(Account $account): array {
		$health = $this->health->find($account->id);

		$collection = $account->enabled() ? $this->collectionLabel($health, $account->collectInterval) : __('Disabled', 'cloud');
		$counts     = $this->resources->counts($account->id);
		$freshness  = [];

		foreach ($this->observations->forAccount($account->id) as $entry) {
			$state = $this->freshness->state($entry['observation'], $entry['status'], $account->collectInterval);

			$freshness[$state] = ($freshness[$state] ?? 0) + 1;
		}

		ksort($freshness);

		return [
			$account->name,
			$collection,
			$health->runStarted > 0 ? $this->age($health->runStarted) : __('Never', 'cloud'),
			$health->seriesTotal > 0 ? $health->seriesRead . ' / ' . $health->seriesTotal : '-',
			(string) $health->requests,
			$health->discoveredAt > 0
				? $health->discovery->value . ', ' . $this->age($health->discoveredAt)
				: __('Never', 'cloud'),
			$counts === [] ? '-' : implode(
				', ',
				array_map(static fn (string $state, int $n): string => "$state $n", array_keys($counts), $counts)
			),
			$freshness === [] ? '-' : implode(
				', ',
				array_map(static fn (string $state, int $n): string => "$state $n", array_keys($freshness), $freshness)
			),
		];
	}

	/**
	 * Format collection state, error class, and active Retry-After wait.
	 *
	 * @param AccountHealth $health          account health snapshot
	 * @param int           $collectInterval polling interval in seconds
	 * @return string formatted collection status text
	 */
	private function collectionLabel(AccountHealth $health, int $collectInterval): string {
		$now   = $this->clock->now();
		$label = $health->collection->value;

		if ($health->isStale($now, $collectInterval)
			&& in_array($health->collection, [CollectionState::Ok, CollectionState::Never], true)) {
			$label = __('Unknown or stale', 'cloud');
		}

		if ($health->error !== null) {
			$label .= ' (' . $health->error->value . ')';
		}

		$wait = $health->retryAt - $now;

		// The provider asked for a pause; the collector skips the account until then.
		return $wait > 0 ? $label . ', ' . __('retry in %d s', $wait, 'cloud') : $label;
	}

	/**
	 * Format elapsed time since a Unix timestamp into a human-readable age label.
	 *
	 * @param int $time Unix timestamp in seconds
	 * @return string translated relative age string
	 */
	private function age(int $time): string {
		$seconds = max(0, $this->clock->now() - $time);

		return match (true) {
			$seconds < 120   => __('%d seconds ago', $seconds, 'cloud'),
			$seconds < 7200  => __('%d minutes ago', intdiv($seconds, 60), 'cloud'),
			$seconds < 172800 => __('%d hours ago', intdiv($seconds, 3600), 'cloud'),
			default          => __('%d days ago', intdiv($seconds, 86400), 'cloud'),
		};
	}
}
