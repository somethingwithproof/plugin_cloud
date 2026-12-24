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
 * Configuration-as-Code (CasC) provider for Cloud accounts.
 *
 * Exports deterministic YAML or XML with credentials redacted to vault
 * references (vault:account:<name>), validates declarative manifests against
 * provider constraints while refusing raw secret fields, computes a
 * deterministic SHA-256 plan hash, and requires exact plan-hash confirmation
 * before applying mutations.
 */
final class CascProvider {
	/**
	 * Declarative CasC manifest schema version supported by this provider.
	 */
	public const SCHEMA_VERSION = 1;

	/** Field names that must never appear in a declarative CasC document. */
	private const FORBIDDEN_SECRET_FIELDS = [
		'secret',
		'secrets',
		'token',
		'access_token',
		'refresh_token',
		'password',
		'private_key',
		'access_key_id',
		'secret_access_key',
		'session_token',
		'client_secret',
		'credential',
		'credentials',
		'vault_key',
	];

	/**
	 * Construct the Cloud CasC provider backed by account, replication, and credential services.
	 *
	 * @param AccountRepository    $accounts    account repository
	 * @param Replication          $replication replication and health summary service
	 * @param CredentialStore|null $credentials optional credential store for cleaning up switched vault accounts
	 */
	public function __construct(
		private readonly AccountRepository $accounts,
		private readonly Replication $replication,
		private readonly ?CredentialStore $credentials = null,
	) {
	}

	/**
	 * Build the canonical provider descriptor for the casc_register_providers hook.
	 *
	 * @return array<string, mixed>
	 */
	public function descriptor(): array {
		return [
			'slug'          => 'cloud',
			'schemaVersion' => '1.0',
			'export'        => fn (array $options = []): array => $this->exportArray($options),
			'validate'      => fn (array $desired): array => $this->validateArray($desired),
			'plan'          => fn (array $desired, array $options = []): array => $this->planArray($desired, $options),
			'apply'         => fn (array $desired, string $confirm, array $options = []): array => $this->applyArray($desired, $confirm, $options),
		];
	}

	/**
	 * Export current accounts as a plain structured array for plugin_casc.
	 *
	 * @param array<string, mixed> $options optional export options
	 * @return array{schema_version: int, accounts: list<array<string, mixed>>}
	 */
	public function exportArray(array $options = []): array {
		return [
			'schema_version' => self::SCHEMA_VERSION,
			'accounts'       => $this->exportItems(),
		];
	}

	/**
	 * Validate a structured desired configuration array and return a list of errors.
	 *
	 * @param array<string, mixed> $desired desired plugin configuration map
	 * @return list<string>
	 */
	public function validateArray(array $desired): array {
		$items = $this->extractDesiredItems($desired);

		if ($items['errors'] !== []) {
			return $items['errors'];
		}

		return $this->validateItems($items['items'])['errors'];
	}

	/**
	 * Compute a deterministic plan from a structured desired configuration array.
	 *
	 * @param array<string, mixed> $desired desired plugin configuration map
	 * @param array<string, mixed> $options planner options
	 * @return array{
	 *     valid: bool,
	 *     errors: list<string>,
	 *     plan_hash: string,
	 *     actions: list<array{action: string, name: string, provider: string, changes: list<string>}>
	 * }
	 */
	public function planArray(array $desired, array $options = []): array {
		$items = $this->extractDesiredItems($desired);

		if ($items['errors'] !== []) {
			return [
				'valid'     => false,
				'errors'    => $items['errors'],
				'plan_hash' => '',
				'actions'   => [],
			];
		}

		return $this->planValidated($this->validateItems($items['items']));
	}

	/**
	 * Apply a structured desired configuration array after verifying the plan hash.
	 *
	 * @param array<string, mixed> $desired desired plugin configuration map
	 * @param string               $confirm confirmed SHA-256 plan hash
	 * @param array<string, mixed> $options apply options (optional user_id)
	 * @return array{applied: bool, plan_hash: string, created: int, updated: int, deleted: int, errors: list<string>}
	 */
	public function applyArray(array $desired, string $confirm, array $options = []): array {
		$items = $this->extractDesiredItems($desired);

		if ($items['errors'] !== []) {
			return [
				'applied'   => false,
				'plan_hash' => '',
				'created'   => 0,
				'updated'   => 0,
				'deleted'   => 0,
				'errors'    => $items['errors'],
			];
		}

		$validated = $this->validateItems($items['items']);
		$userId    = Row::int($options, 'user_id', 0, 0);

		return $this->applyValidated($validated, $confirm, $userId);
	}

	/**
	 * Export current accounts in deterministic order with credentials redacted
	 * into vault references.
	 */
	public function export(string $format = 'yaml'): string {
		$items = $this->exportItems();
		$fmt   = strtolower(trim($format));

		if ($fmt === 'xml') {
			return self::renderXml($items);
		}

		if ($fmt !== 'yaml' && $fmt !== 'yml') {
			throw new \InvalidArgumentException('Unsupported export format: ' . $format);
		}

		return self::renderYaml($items);
	}

	/**
	 * Build deterministic redacted account item arrays for YAML, XML, and array export.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function exportItems(): array {
		$accounts = $this->accounts->all();
		usort($accounts, static fn (Account $a, Account $b): int => strcmp($a->name, $b->name));

		$items = [];

		foreach ($accounts as $account) {
			$scope = $account->scope;
			ksort($scope);

			$entry = [
				'name'              => $account->name,
				'provider'          => $account->provider->value,
				'poller_id'         => $account->pollerId,
				'credential_source' => $account->credentialSource->value,
				'credential_ref'    => self::credentialRef($account),
				'collect_interval'  => $account->collectInterval,
				'discover_interval' => $account->discoverInterval,
				'request_share'     => $account->requestShare,
				'monthly_ceiling'   => $account->monthlyCeiling,
				'enabled'           => $account->enabled(),
				'scope'             => $scope,
			];

			if ($account->credentialSource === CredentialSource::File) {
				$entry['credential_file'] = $account->credentialFile;
			}

			$items[] = $entry;
		}

		return $items;
	}

	/**
	 * Extract account item maps from a structured desired CasC array.
	 *
	 * @param array<string, mixed> $desired desired plugin configuration map
	 * @return array{items: list<array<string, mixed>>, errors: list<string>}
	 */
	private function extractDesiredItems(array $desired): array {
		$errors = [];

		if (array_key_exists('schema_version', $desired)) {
			$version = $desired['schema_version'];

			if ((!is_int($version) && !(is_string($version) && ctype_digit($version))) || (int) $version !== self::SCHEMA_VERSION) {
				$errors[] = 'Unsupported schema_version: ' . (is_scalar($version) ? (string) $version : 'invalid');
			}
		}

		$rawAccounts = $desired['accounts'] ?? [];

		if (!is_array($rawAccounts)) {
			$errors[] = 'accounts must be a list of account definitions';

			return ['items' => [], 'errors' => $errors];
		}

		$items = [];

		foreach ($rawAccounts as $idx => $entry) {
			if (!is_array($entry)) {
				$errors[] = 'accounts[' . (string) $idx . ']: must be an object';

				continue;
			}

			$clean = [];

			foreach ($entry as $k => $v) {
				$clean[(string) $k] = $v;
			}

			$items[] = $clean;
		}

		return ['items' => $items, 'errors' => $errors];
	}

	/**
	 * Validate a YAML or XML manifest against Cloud account rules.
	 *
	 * @return array{valid: bool, errors: list<string>, accounts: list<Account>}
	 */
	public function validate(string $content, string $format = 'yaml'): array {
		$parsed = $this->parseManifest($content, $format);

		if ($parsed['errors'] !== []) {
			return ['valid' => false, 'errors' => $parsed['errors'], 'accounts' => []];
		}

		return $this->validateItems($parsed['items']);
	}

	/**
	 * Validate parsed account item maps against Cloud account rules.
	 *
	 * @param list<array<string, mixed>> $items parsed account item maps
	 * @return array{valid: bool, errors: list<string>, accounts: list<Account>}
	 */
	private function validateItems(array $items): array {
		$errors   = [];
		$accounts = [];
		/** @var array<string, string> $seen normalized name key => first seen spelling */
		$seen     = [];
		$pollers  = $this->accounts->enabledPollerIds();

		if ($pollers === null) {
			return [
				'valid'    => false,
				'errors'   => ['Unable to load enabled pollers from Cacti; retry after checking database connectivity.'],
				'accounts' => [],
			];
		}

		// An account keeps its provider, as on the account form, so an export
		// still validates when it holds one that new accounts cannot use.
		$stored = [];

		foreach ($this->accounts->all() as $account) {
			$stored[self::nameKey($account->name)] = $account->provider;
		}

		foreach ($items as $idx => $item) {
			$label = 'accounts[' . $idx . ']';

			foreach ($item as $key => $val) {
				if (in_array(strtolower((string) $key), self::FORBIDDEN_SECRET_FIELDS, true)) {
					$errors[] = $label . ': raw secret field "' . (string) $key . '" is forbidden; use vault:account:<name>';
				}
			}

			$name = is_string($item['name'] ?? null) ? trim($item['name']) : '';

			if ($name !== '') {
				$nameKey = self::nameKey($name);

				if (isset($seen[$nameKey])) {
					$errors[] = $label . ': duplicate account name "' . $name . '" (collides with "' . $seen[$nameKey] . '")';

					continue;
				}

				$seen[$nameKey] = $name;
			}

			$source = is_string($item['credential_source'] ?? null) ? trim($item['credential_source']) : '';
			$ref    = is_string($item['credential_ref'] ?? null) ? trim($item['credential_ref']) : '';

			if ($source === CredentialSource::Vault->value && $ref !== '' && !str_starts_with($ref, 'vault:account:')) {
				$errors[] = $label . ': credential_ref for vault accounts must use vault:account:<name>';
			}

			$enabledVal = array_key_exists('enabled', $item)
				? self::parseEnabled($item['enabled'])
				: true;

			if ($enabledVal === null) {
				$errors[] = $label . ' (enabled): must be a boolean (true or false)';

				continue;
			}

			$input = [
				'provider'          => $item['provider'] ?? '',
				'name'              => $name,
				'poller_id'         => self::scalarString($item['poller_id'] ?? null, (string) Account::MAIN_POLLER),
				'credential_source' => $source,
				'credential_file'   => is_string($item['credential_file'] ?? null) ? $item['credential_file'] : '',
				'collect_interval'  => self::scalarString($item['collect_interval'] ?? null, (string) AccountInput::DEFAULT_COLLECT),
				'discover_interval' => self::scalarString($item['discover_interval'] ?? null, (string) AccountInput::DEFAULT_DISCOVER),
				'request_share'     => self::scalarString($item['request_share'] ?? null, (string) AccountInput::DEFAULT_SHARE),
				'monthly_ceiling'   => self::scalarString($item['monthly_ceiling'] ?? null, ''),
				'enabled'           => $enabledVal ? 'on' : '',
			];

			$scope = is_array($item['scope'] ?? null) ? $item['scope'] : [];

			foreach ($scope as $sKey => $sVal) {
				if (in_array(strtolower((string) $sKey), self::FORBIDDEN_SECRET_FIELDS, true)) {
					$errors[] = $label . ': raw secret field "' . (string) $sKey . '" is forbidden in scope';

					continue;
				}

				$input['scope_' . (string) $sKey] = is_scalar($sVal) ? (string) $sVal : '';
			}

			$offered = Provider::released();
			$own     = $stored[self::nameKey($name)] ?? null;

			if ($own !== null) {
				$offered[] = $own;
			}

			$result = AccountInput::parse($input, 0, $offered, $pollers);

			if ($result->errors !== [] || $result->account === null) {
				foreach ($result->errors as $field => $msg) {
					$errors[] = $label . ' (' . $field . '): ' . $msg;
				}

				continue;
			}

			$accounts[] = $result->account;
		}

		if ($errors !== []) {
			return ['valid' => false, 'errors' => $errors, 'accounts' => []];
		}

		usort($accounts, static fn (Account $a, Account $b): int => strcmp($a->name, $b->name));

		return ['valid' => true, 'errors' => [], 'accounts' => $accounts];
	}

	/**
	 * Compute a deterministic diff and SHA-256 plan hash against current state.
	 *
	 * @return array{
	 *     valid: bool,
	 *     errors: list<string>,
	 *     plan_hash: string,
	 *     actions: list<array{action: string, name: string, provider: string, changes: list<string>}>
	 * }
	 */
	public function plan(string $content, string $format = 'yaml'): array {
		return $this->planValidated($this->validate($content, $format));
	}

	/**
	 * Compute a deterministic diff and SHA-256 plan hash from validated accounts.
	 *
	 * @param array{valid: bool, errors: list<string>, accounts: list<Account>} $validated
	 * @return array{
	 *     valid: bool,
	 *     errors: list<string>,
	 *     plan_hash: string,
	 *     actions: list<array{action: string, name: string, provider: string, changes: list<string>}>
	 * }
	 */
	private function planValidated(array $validated): array {
		$snapshot = $this->planSnapshot($validated);

		return [
			'valid'     => $snapshot['valid'],
			'errors'    => $snapshot['errors'],
			'plan_hash' => $snapshot['plan_hash'],
			'actions'   => $snapshot['actions'],
		];
	}

	/**
	 * Build a single-read plan snapshot binding every update and delete step to
	 * its reviewed account ID and prior row state.
	 *
	 * @param array{valid: bool, errors: list<string>, accounts: list<Account>} $validated
	 * @return array{
	 *     valid: bool,
	 *     errors: list<string>,
	 *     plan_hash: string,
	 *     actions: list<array{action: string, name: string, provider: string, changes: list<string>}>,
	 *     steps: list<array{action: string, key: string, name: string, before: ?Account, after: ?Account}>
	 * }
	 */
	private function planSnapshot(array $validated): array {
		if (!$validated['valid']) {
			return [
				'valid'     => false,
				'errors'    => $validated['errors'],
				'plan_hash' => '',
				'actions'   => [],
				'steps'     => [],
			];
		}

		/** @var array<string, Account> $existingByKey */
		$existingByKey = [];

		foreach ($this->accounts->all() as $existing) {
			$existingByKey[self::nameKey($existing->name)] = $existing;
		}

		/** @var array<string, Account> $desiredByKey */
		$desiredByKey = [];

		foreach ($validated['accounts'] as $desired) {
			$key = self::nameKey($desired->name);

			if (isset($desiredByKey[$key])) {
				return [
					'valid'     => false,
					'errors'    => ['duplicate account name "' . $desired->name . '" (collides with "' . $desiredByKey[$key]->name . '")'],
					'plan_hash' => '',
					'actions'   => [],
					'steps'     => [],
				];
			}

			$desiredByKey[$key] = $desired;
		}

		$allKeys = array_values(array_unique(array_merge(array_keys($existingByKey), array_keys($desiredByKey))));
		usort(
			$allKeys,
			static function (string $a, string $b) use ($existingByKey, $desiredByKey): int {
				$nameA = mb_strtolower(($desiredByKey[$a] ?? $existingByKey[$a])->name, 'UTF-8');
				$nameB = mb_strtolower(($desiredByKey[$b] ?? $existingByKey[$b])->name, 'UTF-8');
				$cmp   = strcmp($nameA, $nameB);

				return $cmp !== 0 ? $cmp : strcmp($a, $b);
			}
		);

		$actions   = [];
		$canonical = [];
		$steps     = [];

		foreach ($allKeys as $key) {
			$before = $existingByKey[$key] ?? null;
			$after  = $desiredByKey[$key] ?? null;

			if ($before === null && $after !== null) {
				$changes   = array_keys($after->toRow());
				sort($changes, SORT_STRING);
				$actions[] = [
					'action'   => 'create',
					'name'     => $after->name,
					'provider' => $after->provider->value,
					'changes'  => $changes,
				];
				$canonical[] = ['action' => 'create', 'name' => $after->name, 'row' => $after->toRow()];
				$steps[]     = ['action' => 'create', 'key' => $key, 'name' => $after->name, 'before' => null, 'after' => $after];
			} elseif ($before !== null && $after === null) {
				$actions[] = [
					'action'   => 'delete',
					'name'     => $before->name,
					'provider' => $before->provider->value,
					'changes'  => [],
				];
				$canonical[] = ['action' => 'delete', 'name' => $before->name, 'id' => $before->id, 'before' => $before->toRow()];
				$steps[]     = ['action' => 'delete', 'key' => $key, 'name' => $before->name, 'before' => $before, 'after' => null];
			} elseif ($before !== null && $after !== null) {
				if ($before->provider !== $after->provider) {
					return [
						'valid'     => false,
						'errors'    => ['account "' . $after->name . '": cannot change provider from ' . $before->provider->value . ' to ' . $after->provider->value],
						'plan_hash' => '',
						'actions'   => [],
						'steps'     => [],
					];
				}

				$changed = $after->changedFields($before);

				if ($changed !== []) {
					sort($changed, SORT_STRING);
					$actions[] = [
						'action'   => 'update',
						'name'     => $after->name,
						'provider' => $after->provider->value,
						'changes'  => $changed,
					];
					$canonical[] = [
						'action'  => 'update',
						'name'    => $after->name,
						'id'      => $before->id,
						'before'  => $before->toRow(),
						'row'     => $after->toRow(),
						'changes' => $changed,
					];
					$steps[] = ['action' => 'update', 'key' => $key, 'name' => $after->name, 'before' => $before, 'after' => $after];
				}
			}
		}

		try {
			$planHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
		} catch (\JsonException) {
			$planHash = hash('sha256', serialize($canonical));
		}

		return [
			'valid'     => true,
			'errors'    => [],
			'plan_hash' => $planHash,
			'actions'   => $actions,
			'steps'     => $steps,
		];
	}

	/**
	 * Apply validated manifest changes only when $confirmHash matches the exact
	 * SHA-256 plan hash computed from live state.
	 *
	 * @return array{applied: bool, plan_hash: string, created: int, updated: int, deleted: int, errors: list<string>}
	 */
	public function apply(string $content, string $confirmHash, int $userId = 0, string $format = 'yaml'): array {
		return $this->applyValidated($this->validate($content, $format), $confirmHash, $userId);
	}

	/**
	 * Apply validated accounts after confirming the SHA-256 plan hash.
	 *
	 * @param array{valid: bool, errors: list<string>, accounts: list<Account>} $validated
	 * @param string                                                            $confirmHash
	 * @param int                                                               $userId
	 * @return array{applied: bool, plan_hash: string, created: int, updated: int, deleted: int, errors: list<string>}
	 */
	private function applyValidated(array $validated, string $confirmHash, int $userId): array {
		$snapshot = $this->planSnapshot($validated);

		if (!$snapshot['valid']) {
			return [
				'applied'   => false,
				'plan_hash' => '',
				'created'   => 0,
				'updated'   => 0,
				'deleted'   => 0,
				'errors'    => $snapshot['errors'],
			];
		}

		$expected = $snapshot['plan_hash'];

		if ($confirmHash === '' || !hash_equals($expected, trim($confirmHash))) {
			return [
				'applied'   => false,
				'plan_hash' => $expected,
				'created'   => 0,
				'updated'   => 0,
				'deleted'   => 0,
				'errors'    => ['Confirmation hash mismatch; run plan and pass --confirm=' . $expected],
			];
		}

		$created = 0;
		$updated = 0;
		$deleted = 0;
		$errors  = [];

		foreach ($snapshot['steps'] as $step) {
			$name   = $step['name'];
			$before = $step['before'];
			$after  = $step['after'];

			if ($step['action'] === 'create' && $after !== null) {
				if ($this->accounts->save($after, $userId) > 0) {
					$created++;
				} else {
					$errors[] = 'Failed to create account "' . $name . '"';
				}
			} elseif ($step['action'] === 'update' && $before !== null && $after !== null) {
				$live = $this->accounts->find($before->id);

				if ($live === null || $live->id !== $before->id || self::nameKey($live->name) !== $step['key']) {
					$errors[] = 'Planned account "' . $name . '" (id ' . $before->id . ') changed or no longer exists; generate a new plan';

					continue;
				}

				$merged = new Account(
					id: $before->id,
					provider: $after->provider,
					name: $after->name,
					pollerId: $after->pollerId,
					scope: $after->scope,
					credentialSource: $after->credentialSource,
					credentialFile: $after->credentialFile,
					collectInterval: $after->collectInterval,
					discoverInterval: $after->discoverInterval,
					requestShare: $after->requestShare,
					monthlyCeiling: $after->monthlyCeiling,
					adminState: $after->adminState,
					verifyStatus: $live->verifyStatus,
					verifiedAt: $live->verifiedAt,
				);

				if ($this->accounts->save($merged, $userId) > 0) {
					$movedOffVault = $before->credentialSource === CredentialSource::Vault
						&& $merged->credentialSource !== CredentialSource::Vault;

					if ($movedOffVault) {
						if ($this->credentials === null) {
							$errors[] = 'Updated account "' . $name . '", but vault credential cleanup could not run without a credential store';
							$updated++;

							continue;
						}

						if (!$this->credentials->forgetUnlessVault($merged->id)) {
							$errors[] = 'Failed to remove stored vault credential after updating account "' . $name . '"';
							$updated++;

							continue;
						}

						if (!$this->credentials->hasVaultCredential($merged->id)) {
							$this->accounts->recordCredentialChange($merged->id, $userId);
						}
					}

					$updated++;
				} else {
					$errors[] = 'Failed to update account "' . $name . '"';
				}
			} elseif ($step['action'] === 'delete' && $before !== null) {
				$live = $this->accounts->find($before->id);

				if ($live === null || $live->id !== $before->id || self::nameKey($live->name) !== $step['key']) {
					$errors[] = 'Planned account "' . $name . '" (id ' . $before->id . ') changed or no longer exists; generate a new plan';

					continue;
				}

				if ($this->accounts->delete($before->id, $userId)) {
					$deleted++;
				} else {
					$errors[] = 'Failed to delete account "' . $name . '"';
				}
			}
		}

		return [
			'applied'   => $errors === [],
			'plan_hash' => $expected,
			'created'   => $created,
			'updated'   => $updated,
			'deleted'   => $deleted,
			'errors'    => $errors,
		];
	}

	/**
	 * Normalize an account name to match the database utf8mb4_unicode_ci unique key.
	 *
	 * @param string $name account name
	 * @return string normalized comparison key
	 */
	private static function nameKey(string $name): string {
		$trimmed = rtrim($name, ' ');

		if (class_exists(\Collator::class)) {
			static $collator = null;

			if ($collator === null) {
				$collator = new \Collator('root');
				$collator->setStrength(\Collator::PRIMARY);
			}

			$key = $collator->getSortKey($trimmed);

			if (is_string($key) && $key !== '') {
				return bin2hex($key);
			}
		}

		return mb_strtolower($trimmed, 'UTF-8');
	}

	/**
	 * Read-only health summary across accounts, safe for CLI output.
	 *
	 * @return array<string, mixed>
	 */
	public function healthSummary(?int $pollerId = null): array {
		return $this->replication->remoteHealth($pollerId, null);
	}

	/**
	 * Parse a strict boolean or YAML/XML boolean string for the enabled field.
	 *
	 * @param mixed $value raw manifest value
	 * @return bool|null parsed boolean, or null when invalid
	 */
	private static function parseEnabled(mixed $value): ?bool {
		if (is_bool($value)) {
			return $value;
		}

		if (is_string($value)) {
			$lower = strtolower(trim($value));

			if (in_array($lower, ['true', '1', 'on', 'yes'], true)) {
				return true;
			}

			if (in_array($lower, ['false', '0', 'off', 'no'], true)) {
				return false;
			}
		}

		return null;
	}

	/**
	 * Convert a scalar manifest field to a non-empty string or return a default.
	 *
	 * @param mixed  $value   raw manifest value
	 * @param string $default fallback value when absent or non-scalar
	 * @return string
	 */
	private static function scalarString(mixed $value, string $default): string {
		if (!is_scalar($value)) {
			return $default;
		}

		$str = (string) $value;

		return $str === '' ? $default : $str;
	}

	/**
	 * Build the redacted non-secret credential reference exported for an account.
	 *
	 * @param Account $account cloud account
	 * @return string opaque reference string
	 */
	private static function credentialRef(Account $account): string {
		return match ($account->credentialSource) {
			CredentialSource::Vault    => 'vault:account:' . $account->name,
			CredentialSource::File     => 'file:account:' . $account->name,
			CredentialSource::Instance => 'instance:poller:' . $account->pollerId,
		};
	}

	/**
	 * @param list<array<string, mixed>> $items
	 */
	private static function renderYaml(array $items): string {
		$lines = [
			'schema_version: ' . self::SCHEMA_VERSION,
			'accounts:' . ($items === [] ? ' []' : ''),
		];

		foreach ($items as $item) {
			$lines[] = '  - name: ' . self::yamlScalar($item['name']);
			$lines[] = '    provider: ' . self::yamlScalar($item['provider']);
			$lines[] = '    poller_id: ' . (int) (is_numeric($item['poller_id']) ? $item['poller_id'] : 1);
			$lines[] = '    credential_source: ' . self::yamlScalar($item['credential_source']);
			$lines[] = '    credential_ref: ' . self::yamlScalar($item['credential_ref']);

			if (isset($item['credential_file']) && is_string($item['credential_file']) && $item['credential_file'] !== '') {
				$lines[] = '    credential_file: ' . self::yamlScalar($item['credential_file']);
			}

			$lines[] = '    collect_interval: ' . (int) (is_numeric($item['collect_interval']) ? $item['collect_interval'] : 300);
			$lines[] = '    discover_interval: ' . (int) (is_numeric($item['discover_interval']) ? $item['discover_interval'] : 3600);
			$lines[] = '    request_share: ' . (int) (is_numeric($item['request_share']) ? $item['request_share'] : 50);
			$lines[] = '    monthly_ceiling: ' . ($item['monthly_ceiling'] === null ? 'null' : (string) (is_numeric($item['monthly_ceiling']) ? $item['monthly_ceiling'] : 0));
			$lines[] = '    enabled: ' . ($item['enabled'] ? 'true' : 'false');

			$scope = is_array($item['scope'] ?? null) ? $item['scope'] : [];

			if ($scope === []) {
				$lines[] = '    scope: {}';
			} else {
				$lines[] = '    scope:';

				foreach ($scope as $k => $v) {
					$lines[] = '      ' . (string) $k . ': ' . self::yamlScalar($v);
				}
			}
		}

		return implode("\n", $lines) . "\n";
	}

	/**
	 * Render a scalar value safely for deterministic YAML output.
	 *
	 * @param mixed $value value to serialize
	 * @return string YAML scalar representation
	 */
	private static function yamlScalar(mixed $value): string {
		if (is_bool($value)) {
			return $value ? 'true' : 'false';
		}

		if ($value === null) {
			return 'null';
		}

		$str = is_scalar($value) ? (string) $value : '';

		if ($str === '' || preg_match('/[^A-Za-z0-9._:@\/-]/', $str) === 1 || in_array(strtolower($str), ['true', 'false', 'null', 'yes', 'no'], true)) {
			return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $str) . '"';
		}

		return $str;
	}

	/**
	 * @param list<array<string, mixed>> $items
	 */
	private static function renderXml(array $items): string {
		$xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><cloud_config/>');
		$xml->addAttribute('schema_version', (string) self::SCHEMA_VERSION);
		$accountsEl = $xml->addChild('accounts');

		foreach ($items as $item) {
			$acc = $accountsEl->addChild('account');
			$acc->addChild('name', self::xmlEscape((string) (is_scalar($item['name']) ? $item['name'] : '')));
			$acc->addChild('provider', self::xmlEscape((string) (is_scalar($item['provider']) ? $item['provider'] : '')));
			$acc->addChild('poller_id', (string) (is_numeric($item['poller_id']) ? (int) $item['poller_id'] : 1));
			$acc->addChild('credential_source', self::xmlEscape((string) (is_scalar($item['credential_source']) ? $item['credential_source'] : '')));
			$acc->addChild('credential_ref', self::xmlEscape((string) (is_scalar($item['credential_ref']) ? $item['credential_ref'] : '')));

			if (isset($item['credential_file']) && is_string($item['credential_file']) && $item['credential_file'] !== '') {
				$acc->addChild('credential_file', self::xmlEscape($item['credential_file']));
			}

			$acc->addChild('collect_interval', (string) (is_numeric($item['collect_interval']) ? (int) $item['collect_interval'] : 300));
			$acc->addChild('discover_interval', (string) (is_numeric($item['discover_interval']) ? (int) $item['discover_interval'] : 3600));
			$acc->addChild('request_share', (string) (is_numeric($item['request_share']) ? (int) $item['request_share'] : 50));

			if ($item['monthly_ceiling'] !== null && is_numeric($item['monthly_ceiling'])) {
				$acc->addChild('monthly_ceiling', (string) $item['monthly_ceiling']);
			}

			$acc->addChild('enabled', $item['enabled'] ? 'true' : 'false');
			$scopeEl = $acc->addChild('scope');
			$scope   = is_array($item['scope'] ?? null) ? $item['scope'] : [];

			foreach ($scope as $k => $v) {
				$scopeEl->addChild((string) $k, self::xmlEscape(is_scalar($v) ? (string) $v : ''));
			}
		}

		$dom                     = new \DOMDocument('1.0', 'UTF-8');
		$dom->preserveWhiteSpace = false;
		$dom->formatOutput       = true;
		$raw                     = $xml->asXML();

		if (is_string($raw) && $dom->loadXML($raw, LIBXML_NONET)) {
			$formatted = $dom->saveXML();

			if (is_string($formatted)) {
				return $formatted;
			}
		}

		return is_string($raw) ? $raw : '';
	}

	/**
	 * Escape XML special characters for SimpleXMLElement child text.
	 *
	 * @param string $value raw text value
	 * @return string XML-escaped string
	 */
	private static function xmlEscape(string $value): string {
		return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}

	/**
	 * @return array{items: list<array<string, mixed>>, errors: list<string>}
	 */
	private function parseManifest(string $content, string $format): array {
		$fmt = strtolower(trim($format));

		if ($fmt === 'xml') {
			return self::parseXml($content);
		}

		if ($fmt === 'yaml' || $fmt === 'yml') {
			return self::parseYaml($content);
		}

		return ['items' => [], 'errors' => ['Unsupported format: ' . $format]];
	}

	/**
	 * @return array{items: list<array<string, mixed>>, errors: list<string>}
	 */
	private static function parseXml(string $content): array {
		if (trim($content) === '') {
			return ['items' => [], 'errors' => ['Empty XML manifest']];
		}

		$prev = libxml_use_internal_errors(true);

		try {
			$xml = simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET);

			if (!$xml instanceof \SimpleXMLElement || $xml->getName() !== 'cloud_config') {
				return ['items' => [], 'errors' => ['Invalid XML manifest: root element must be <cloud_config>']];
			}

			if (!isset($xml->accounts)) {
				return ['items' => [], 'errors' => ['Invalid XML manifest: missing required <accounts> element']];
			}

			$items = [];

			if (isset($xml->accounts->account)) {
				foreach ($xml->accounts->account as $acc) {
					$item = [];

					foreach ($acc->children() as $child) {
						$key = $child->getName();

						if ($key === 'scope') {
							$scope = [];

							foreach ($child->children() as $sChild) {
								$scope[$sChild->getName()] = trim((string) $sChild);
							}

							$item['scope'] = $scope;
						} else {
							$item[$key] = trim((string) $child);
						}
					}

					$items[] = $item;
				}
			}

			return ['items' => $items, 'errors' => []];
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($prev);
		}
	}

	/**
	 * Minimal deterministic YAML parser for Cloud CasC manifests.
	 *
	 * @return array{items: list<array<string, mixed>>, errors: list<string>}
	 */
	private static function parseYaml(string $content): array {
		if (trim($content) === '') {
			return ['items' => [], 'errors' => ['Empty YAML manifest']];
		}

		$lines         = preg_split('/\r?\n/', $content);
		$lines         = is_array($lines) ? $lines : [];
		$inAccounts    = false;
		$explicitEmpty = false;
		$inScope       = false;
		$items         = [];
		$current       = null;
		$errors        = [];

		foreach ($lines as $lineNo => $rawLine) {
			$trimmed = trim($rawLine);

			if ($trimmed === '' || str_starts_with($trimmed, '#')) {
				continue;
			}

			$indent = strlen($rawLine) - strlen(ltrim($rawLine, ' '));

			if (str_contains($rawLine, "\t")) {
				$errors[] = 'Line ' . ($lineNo + 1) . ': tabs are not allowed in YAML indentation';

				continue;
			}

			if ($indent === 0) {
				if ($current !== null) {
					$items[] = $current;
					$current = null;
				}

				$inScope = false;

				if ($trimmed === 'accounts: []') {
					$inAccounts    = true;
					$explicitEmpty = true;

					continue;
				}

				if ($trimmed === 'accounts:') {
					$inAccounts    = true;
					$explicitEmpty = false;

					continue;
				}

				if (preg_match('/^schema_version:\s*(\d+)$/', $trimmed, $m) === 1) {
					if ((int) $m[1] !== self::SCHEMA_VERSION) {
						$errors[] = 'Unsupported schema_version: ' . $m[1];
					}

					continue;
				}

				$inAccounts = false;
				$errors[]   = 'Line ' . ($lineNo + 1) . ': unexpected top-level entry "' . $trimmed . '"';

				continue;
			}

			if (!$inAccounts) {
				$errors[] = 'Line ' . ($lineNo + 1) . ': unexpected indented line outside accounts';

				continue;
			}

			if (preg_match('/^  -\s+([A-Za-z0-9_]+):\s*(.*)$/', $rawLine, $m) === 1) {
				if ($current !== null) {
					$items[] = $current;
				}

				$current          = ['scope' => []];
				$inScope          = false;
				$current[$m[1]]   = self::parseYamlValue($m[2]);

				continue;
			}

			if ($current === null) {
				$errors[] = 'Line ' . ($lineNo + 1) . ': account property before list item';

				continue;
			}

			if ($indent === 4 && preg_match('/^    ([A-Za-z0-9_]+):\s*(.*)$/', $rawLine, $m) === 1) {
				$key = $m[1];
				$val = trim($m[2]);

				if ($key === 'scope') {
					$current['scope'] = [];
					$inScope          = $val === '';

					if ($val !== '' && $val !== '{}') {
						$errors[] = 'Line ' . ($lineNo + 1) . ': scope must be a mapping or {}';
					}

					continue;
				}

				$inScope        = false;
				$current[$key]  = self::parseYamlValue($m[2]);

				continue;
			}

			if ($indent === 6 && $inScope && preg_match('/^      ([A-Za-z0-9_]+):\s*(.*)$/', $rawLine, $m) === 1) {
				if (!is_array($current['scope'])) {
					$current['scope'] = [];
				}

				$current['scope'][$m[1]] = self::parseYamlValue($m[2]);

				continue;
			}

			$errors[] = 'Line ' . ($lineNo + 1) . ': malformed YAML entry';
		}

		if ($current !== null) {
			$items[] = $current;
		}

		if (!$inAccounts && $items === [] && $errors === []) {
			$errors[] = 'Missing required top-level "accounts:" section';
		} elseif ($inAccounts && !$explicitEmpty && $items === [] && $errors === []) {
			$errors[] = 'Empty "accounts:" block must be written explicitly as "accounts: []"';
		}

		return ['items' => $items, 'errors' => $errors];
	}

	/**
	 * Decode a single YAML scalar token into null, bool, or string.
	 *
	 * @param string $raw raw YAML value substring
	 * @return mixed decoded scalar value
	 */
	private static function parseYamlValue(string $raw): mixed {
		$v = trim($raw);

		if ($v === 'null' || $v === '~') {
			return null;
		}

		if ($v === 'true') {
			return true;
		}

		if ($v === 'false') {
			return false;
		}

		if (
			strlen($v) >= 2
			&& (($v[0] === '"' && $v[strlen($v) - 1] === '"') || ($v[0] === "'" && $v[strlen($v) - 1] === "'"))
		) {
			$inner = substr($v, 1, -1);

			return $v[0] === '"' ? str_replace(['\\"', '\\\\'], ['"', '\\'], $inner) : $inner;
		}

		return $v;
	}
}
