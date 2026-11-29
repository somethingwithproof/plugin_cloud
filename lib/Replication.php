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
 * Remote data collector replication and read-only remote agent health
 * visibility. Replicates only poller-owned metadata and poller-owned
 * encrypted vault entries (never raw vault key files or other pollers' data).
 */
final class Replication {
	/**
	 * Action name handled by the remote_agent hook for read-only health queries.
	 */
	public const REMOTE_AGENT_ACTION = 'cloud_health';

	/**
	 * Construct the remote poller replication and remote-agent health service.
	 *
	 * @param ReplicationRepository     $replication     poller-scoped replication query repository
	 * @param AccountRepository         $accounts        account repository
	 * @param HealthRepository          $health          collector health repository
	 * @param ResourceRepository        $resources       discovered resource repository
	 * @param Clock                     $clock           wall clock for payload timestamps
	 * @param (\Closure(): ?string)|null $localVaultKeyId optional resolver returning this poller's non-secret VaultKey::id()
	 */
	public function __construct(
		private readonly ReplicationRepository $replication,
		private readonly AccountRepository $accounts,
		private readonly HealthRepository $health,
		private readonly ResourceRepository $resources,
		private readonly Clock $clock,
		private readonly ?\Closure $localVaultKeyId = null,
	) {
	}

	/**
	 * Record this poller's non-secret vault key fingerprint in its local settings table
	 * so the main poller can verify key parity before replicating encrypted secrets.
	 *
	 * @return string|null recorded non-secret key ID, or null when no valid key is present
	 */
	public function recordLocalVaultKeyId(): ?string {
		$keyId = $this->resolveLocalVaultKeyId();
		$this->replication->recordVaultKeyId($keyId);

		return $keyId !== '' ? $keyId : null;
	}

	/**
	 * Replicate poller-scoped cloud tables to a remote data collector.
	 *
	 * Encrypted vault rows (plugin_cloud_secret) are replicated only when either
	 * no vault secrets exist for the target poller (clearing stale rows) or the
	 * remote collector's advertised non-secret vault key fingerprint matches every
	 * secret row's key_id. Raw vault key files are never transmitted; remote
	 * collectors running vault-backed accounts must hold a copy of the main
	 * poller's vault key file provisioned out-of-band, or use file/instance
	 * credentials instead.
	 *
	 * @param int                                                        $pollerId                target remote poller ID
	 * @param \Closure(list<array<array-key, mixed>>, string, int): void $replicateTable          Cacti table replication callback
	 * @param bool                                                       $includeEncryptedSecrets whether to replicate plugin_cloud_secret
	 * @param string|null                                                $remoteVaultKeyId        non-secret VaultKey::id() reported by the target poller
	 * @return array<string, int> table => replicated row count
	 */
	public function replicateOut(
		int $pollerId,
		\Closure $replicateTable,
		bool $includeEncryptedSecrets = true,
		?string $remoteVaultKeyId = null,
	): array {
		if ($pollerId <= Account::MAIN_POLLER) {
			return [];
		}

		$accounts = $this->replication->accountsForPoller($pollerId);
		$devices  = $this->replication->devicesForPoller($pollerId);
		$series   = $this->replication->seriesForPoller($pollerId);
		$secrets  = $includeEncryptedSecrets ? $this->replication->encryptedSecretsForPoller($pollerId) : [];

		if ($accounts === null || $devices === null || $series === null || $secrets === null) {
			Log::warning(sprintf('Aborted cloud metadata replication to poller %d because a source query failed', $pollerId));

			return [];
		}

		$tables = [
			'plugin_cloud_account' => $accounts,
			'plugin_cloud_device'  => $devices,
			'plugin_cloud_series'  => $series,
		];

		if ($includeEncryptedSecrets) {
			if ($secrets === []) {
				$tables['plugin_cloud_secret'] = [];
			} elseif (self::secretsMatchVaultKey($secrets, $remoteVaultKeyId)) {
				$tables['plugin_cloud_secret'] = $secrets;
			} else {
				Log::warning(sprintf(
					'Skipped plugin_cloud_secret replication to poller %d: remote vault key ID (%s) does not match encrypted secret key_id(s); provision the main poller vault key file out-of-band on the remote collector or use file/instance credentials',
					$pollerId,
					$remoteVaultKeyId !== null && $remoteVaultKeyId !== '' ? $remoteVaultKeyId : 'unverified'
				));
			}
		}

		$counts = [];

		foreach ($tables as $table => $rows) {
			$replicateTable($rows, $table, $pollerId);
			$counts[$table] = count($rows);
		}

		Log::info(sprintf(
			'Replicated cloud metadata to poller %d (accounts=%d, devices=%d, series=%d, encrypted_secrets=%d)',
			$pollerId,
			$counts['plugin_cloud_account'],
			$counts['plugin_cloud_device'],
			$counts['plugin_cloud_series'],
			$counts['plugin_cloud_secret'] ?? 0
		));

		return $counts;
	}

	/**
	 * Build a strictly read-only health summary payload for the remote_agent
	 * hook. Accepts integer identifiers only and emits zero credentials, file
	 * paths, or secrets.
	 *
	 * @return array{
	 *     generated_at: int,
	 *     poller_id: ?int,
	 *     vault_key_id: string,
	 *     accounts: list<array{
	 *         id: int,
	 *         name: string,
	 *         provider: string,
	 *         poller_id: int,
	 *         enabled: bool,
	 *         credential_source: string,
	 *         verify_status: string,
	 *         collection: string,
	 *         discovery: string,
	 *         error_class: string,
	 *         run_started: int,
	 *         run_finished: int,
	 *         discovered_at: int,
	 *         retry_at: int,
	 *         requests: int,
	 *         series_read: int,
	 *         series_total: int,
	 *         resources: array<string, int>
	 *     }>
	 * }
	 */
	public function remoteHealth(?int $pollerId = null, ?int $accountId = null): array {
		if ($accountId !== null && $accountId > 0) {
			$found    = $this->accounts->find($accountId);
			$accounts = $found !== null && ($pollerId === null || $found->pollerId === $pollerId) ? [$found] : [];
		} elseif ($pollerId !== null && $pollerId > 0) {
			$accounts = $this->accounts->forPoller($pollerId);
		} else {
			$accounts = $this->accounts->all();
		}

		$rows = [];

		foreach ($accounts as $account) {
			$h      = $this->health->find($account->id);
			$counts = $this->resources->counts($account->id);

			$rows[] = [
				'id'                => $account->id,
				'name'              => $account->name,
				'provider'          => $account->provider->value,
				'poller_id'         => $account->pollerId,
				'enabled'           => $account->enabled(),
				'credential_source' => $account->credentialSource->value,
				'verify_status'     => $account->verifyStatus->value,
				'collection'        => $h->collection->value,
				'discovery'         => $h->discovery->value,
				'error_class'       => $h->error->value ?? '',
				'run_started'       => $h->runStarted,
				'run_finished'      => $h->runFinished,
				'discovered_at'     => $h->discoveredAt,
				'retry_at'          => $h->retryAt,
				'requests'          => $h->requests,
				'series_read'       => $h->seriesRead,
				'series_total'      => $h->seriesTotal,
				'resources'         => $counts,
			];
		}

		return [
			'generated_at' => $this->clock->now(),
			'poller_id'    => $pollerId,
			'vault_key_id' => $this->resolveLocalVaultKeyId(),
			'accounts'     => $rows,
		];
	}

	/**
	 * Verify that every encrypted secret row uses the same key_id as the target poller.
	 *
	 * @param list<array<array-key, mixed>> $secrets          encrypted secret rows
	 * @param string|null                   $remoteVaultKeyId target poller's non-secret VaultKey::id()
	 * @return bool true when the remote poller's key ID is present and matches every row
	 */
	private static function secretsMatchVaultKey(array $secrets, ?string $remoteVaultKeyId): bool {
		if ($remoteVaultKeyId === null || trim($remoteVaultKeyId) === '') {
			return false;
		}

		$expected = trim($remoteVaultKeyId);

		foreach ($secrets as $row) {
			$keyId = Row::string($row, 'key_id');

			if ($keyId === '' || !hash_equals($expected, $keyId)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Resolve this poller's non-secret vault key fingerprint or return an empty string.
	 *
	 * @return string 16-hex-char VaultKey::id() or empty string when unavailable
	 */
	private function resolveLocalVaultKeyId(): string {
		if ($this->localVaultKeyId === null) {
			return '';
		}

		$id = ($this->localVaultKeyId)();

		return is_string($id) ? trim($id) : '';
	}
}
