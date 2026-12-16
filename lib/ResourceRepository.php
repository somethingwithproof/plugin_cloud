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
 * Resources found by discovery, with their lifecycle (REQ-STATE-003): active
 * when the last discovery listed them, missing after a discovery without
 * them, deleted after DELETE_AFTER such discoveries. Each write names the
 * caller's lease in the statement itself, so a run that lost its lease
 * between checks cannot overwrite the newer holder's inventory.
 */
final class ResourceRepository {
	/**
	 * Consecutive missed discoveries before a resource transitions to deleted.
	 */
	public const DELETE_AFTER = 3;

	/**
	 * Construct a resource repository bound to a database connection and clock.
	 *
	 * @param \PDO|false $connection Cacti PDO handle or false for the default connection
	 * @param Clock      $clock      wall clock for discovery timestamps
	 */
	public function __construct(private readonly \PDO|false $connection, private readonly Clock $clock) {
	}

	/**
	 * Synchronize discovered resources while verifying the caller's lease on each step.
	 *
	 * @param int             $accountId cloud account ID
	 * @param Inventory       $inventory discovered resources from the provider driver
	 * @param LeaseRepository $leases    lease store for ownership checks
	 * @param string          $holder    active lease holder identifier
	 * @return bool true when all inventory updates completed under the lease
	 */
	public function sync(int $accountId, Inventory $inventory, LeaseRepository $leases, string $holder): bool {
		$started   = false;
		$committed = false;

		try {
			$started = db_begin_transaction($this->connection);
			if (!$started || !$leases->holdsForUpdate($accountId, $holder)) {
				return false;
			}

			if (!$this->writeInventory($accountId, $inventory, $holder)
				|| !$leases->holdsForUpdate($accountId, $holder)
				|| !$this->inTransaction()) {
				return false;
			}

			// Cacti 1.2.31 checks the default connection when committing.
			$committed = $this->connection === false
				? db_commit_transaction(false) === true
				: $this->connection->commit();

			return $committed;
		} catch (\PDOException) {
			return false;
		} finally {
			if ($started && !$committed && $this->inTransaction()) {
				db_rollback_transaction($this->connection);
			}
		}
	}

	/** @phpstan-impure */
	private function inTransaction(): bool {
		return (int) db_fetch_cell_prepared('SELECT @@in_transaction', [], '', false, $this->connection) === 1;
	}

	/**
	 * Count absences only in a complete inventory. Like series sync, disable
	 * core retries so a deadlock cannot replay a write outside the transaction.
	 */
	private function writeInventory(int $accountId, Inventory $inventory, string $holder): bool {
		$now  = $this->clock->now();
		$seen = [];

		foreach ($inventory->resources as $resource) {
			if (!$this->inTransaction()) {
				return false;
			}

			$written = db_execute_prepared('INSERT INTO plugin_cloud_resource
					(account_id, type, provider_id, name, region, lifecycle, missing_count, first_seen, last_seen)
				SELECT ?, ?, ?, ?, ?, ?, 0, ?, ? FROM plugin_cloud_lease l
					WHERE l.account_id = ? AND l.holder = ? AND l.expires_at >= ?
				ON DUPLICATE KEY UPDATE name = VALUES(name), region = VALUES(region), lifecycle = VALUES(lifecycle),
					missing_count = 0, last_seen = VALUES(last_seen)', [
				$accountId, $resource->type, $resource->providerId, $resource->name, $resource->region,
				Lifecycle::Active->value, $now, $now, $accountId, $holder, $now,
			], false, $this->connection);
			if ($written === false) {
				return false;
			}

			$seen[$resource->type . "\0" . $resource->providerId] = true;
		}

		if (!$this->inTransaction()) {
			return false;
		}

		$rows = db_fetch_assoc_prepared(
			'SELECT id, type, provider_id, missing_count FROM plugin_cloud_resource WHERE account_id = ? AND lifecycle != ?',
			[$accountId, Lifecycle::Deleted->value],
			false,
			$this->connection
		);
		if (!is_array($rows)) {
			return false;
		}

		foreach (Row::rows($rows) as $row) {
			if (isset($seen[Row::string($row, 'type') . "\0" . Row::string($row, 'provider_id')])) {
				continue;
			}

			if (!$this->inTransaction()) {
				return false;
			}

			$missing = Row::int($row, 'missing_count', 0, 0) + 1;

			$written = db_execute_prepared('UPDATE plugin_cloud_resource r INNER JOIN plugin_cloud_lease l
					ON l.account_id = r.account_id AND l.holder = ? AND l.expires_at >= ?
				SET r.missing_count = ?, r.lifecycle = ? WHERE r.id = ?', [
				$holder, $now, $missing,
				($missing >= self::DELETE_AFTER ? Lifecycle::Deleted : Lifecycle::Missing)->value,
				Row::int($row, 'id'),
			], false, $this->connection);
			if ($written === false) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Resources a scope device serves: every one discovery has not retired,
	 * so a missing resource keeps its index and reads as unknown.
	 *
	 * @return list<array{id: int, providerId: string, name: string, firstSeen: int, lifecycle: string}>
	 */
	public function served(int $accountId, string $type): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared(
			'SELECT id, provider_id, name, first_seen, lifecycle FROM plugin_cloud_resource
				WHERE account_id = ? AND type = ? AND lifecycle != ? ORDER BY provider_id',
			[$accountId, $type, Lifecycle::Deleted->value],
			true,
			$this->connection
		)) as $row) {
			$out[] = [
				'id'         => Row::int($row, 'id'),
				'providerId' => Row::string($row, 'provider_id'),
				'name'       => Row::string($row, 'name'),
				'firstSeen'  => Row::int($row, 'first_seen'),
				'lifecycle'  => Row::string($row, 'lifecycle'),
			];
		}

		return $out;
	}

	/**
	 * What the account's scope device should list: each served resource's
	 * id and name as ss_cloud() reports them, by type. Every catalog type is
	 * present, so an empty list means confirmed empty, not unread.
	 *
	 * @return array<string, array<string, string>>|null type => provider id
	 *         => name; null when the resources could not be read
	 */
	public function servedIndex(int $accountId): ?array {
		$rows = db_fetch_assoc_prepared(
			'SELECT type, provider_id, name FROM plugin_cloud_resource WHERE account_id = ? AND lifecycle != ?',
			[$accountId, Lifecycle::Deleted->value],
			true,
			$this->connection
		);

		if (!is_array($rows)) {
			return null;
		}

		$index = [DigitalOceanCatalog::DROPLET => [], DigitalOceanCatalog::LOAD_BALANCER => []];

		foreach (Row::rows($rows) as $row) {
			$index[Row::string($row, 'type')][Row::string($row, 'provider_id')] = ScriptServer::label(Row::string($row, 'name'));
		}

		return $index;
	}

	/**
	 * @return array<string, int> lifecycle => count
	 */
	public function counts(int $accountId): array {
		$counts = [];

		foreach (Row::rows(db_fetch_assoc_prepared(
			'SELECT lifecycle, COUNT(*) AS n FROM plugin_cloud_resource WHERE account_id = ? GROUP BY lifecycle',
			[$accountId],
			true,
			$this->connection
		)) as $row) {
			$counts[Row::string($row, 'lifecycle')] = Row::int($row, 'n');
		}

		return $counts;
	}

	/**
	 * List non-deleted (or lifecycle-filtered) resources for an account.
	 *
	 * @return list<array{id: int, account_id: int, type: string, provider_id: string, name: string, region: string, lifecycle: string, first_seen: int, last_seen: int}>
	 */
	public function forAccount(int $accountId, ?string $type = null, ?string $lifecycle = null): array {
		$sql    = 'SELECT id, account_id, type, provider_id, name, region, lifecycle, first_seen, last_seen FROM plugin_cloud_resource WHERE account_id = ?';
		$params = [$accountId];

		if ($type !== null && $type !== '') {
			$sql     .= ' AND type = ?';
			$params[] = $type;
		}

		if ($lifecycle !== null && $lifecycle !== '') {
			$sql     .= ' AND lifecycle = ?';
			$params[] = $lifecycle;
		} else {
			$sql     .= ' AND lifecycle != ?';
			$params[] = Lifecycle::Deleted->value;
		}

		$sql .= ' ORDER BY type, provider_id';
		$out  = [];

		foreach (Row::rows(db_fetch_assoc_prepared($sql, $params, true, $this->connection)) as $row) {
			$out[] = [
				'id'          => Row::int($row, 'id'),
				'account_id'  => Row::int($row, 'account_id'),
				'type'        => Row::string($row, 'type'),
				'provider_id' => Row::string($row, 'provider_id'),
				'name'        => Row::string($row, 'name'),
				'region'      => Row::string($row, 'region'),
				'lifecycle'   => Row::string($row, 'lifecycle'),
				'first_seen'  => Row::int($row, 'first_seen'),
				'last_seen'   => Row::int($row, 'last_seen'),
			];
		}

		return $out;
	}
}
