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
 * Microsoft Azure read-only driver: ARM Resource Graph VM discovery (free,
 * paginated with $skipToken, deduplicated for eventual consistency) and
 * Azure Monitor metrics:getBatch collection (up to 50 resources per call,
 * handling 429 and 529 throttling responses).
 */
final class AzureDriver implements ProviderDriver {
	/**
	 * Resource type identifier for Azure Virtual Machines.
	 */
	public const TYPE_VM    = 'azure_vm';

	/**
	 * Resource type identifier for Azure SQL databases.
	 */
	public const TYPE_SQL   = 'azure_sql';

	/**
	 * Resource type identifier for Azure Application Gateways and Load Balancers.
	 */
	public const TYPE_APPGW = 'azure_appgw';

	/**
	 * Azure Resource Manager API host.
	 */
	public const ARM_HOST  = 'management.azure.com';

	/**
	 * Maximum resource IDs per Azure Monitor metrics:getBatch request.
	 */
	public const MAX_BATCH = 50;

	/**
	 * Upper bound on Resource Graph pagination requests per discovery run.
	 */
	private const MAX_PAGES        = 200;

	/**
	 * Nominal 30-day month in seconds for usage estimates.
	 */
	private const MONTH            = 2592000;

	/**
	 * List price in USD per Azure Monitor metrics API call.
	 */
	private const PRICE_PER_CALL   = 0.00001;

	/**
	 * Public Azure Monitor pricing reference URL.
	 */
	private const PRICE_SOURCE     = 'https://azure.microsoft.com/en-us/pricing/details/monitor/';

	/**
	 * Date the referenced Azure list pricing was last checked.
	 */
	private const PRICE_CHECKED    = '2026-11-14';

	/**
	 * Lowercase UUID regular expression fragment for tenant and subscription IDs.
	 */
	private const UUID_RE          = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

	/**
	 * Lowercase Azure region regular expression fragment.
	 */
	private const REGION_RE        = '[a-z][a-z0-9]{1,30}';

	/**
	 * Strict ARM Virtual Machine resource ID pattern.
	 */
	private const RESOURCE_ID_RE   = '#^/subscriptions/[0-9a-f-]{36}/resourceGroups/[^/]+/providers/Microsoft\.Compute/virtualMachines/[^/]+$#i';

	/**
	 * Strict ARM resource ID patterns indexed by plugin resource type.
	 *
	 * @var array<string, string>
	 */
	private const ID_PATTERNS = [
		self::TYPE_VM    => self::RESOURCE_ID_RE,
		self::TYPE_SQL   => '#^/subscriptions/[0-9a-f-]{36}/resourceGroups/[^/]+/providers/Microsoft\.Sql/servers/[^/]+/databases/[^/]+$#i',
		self::TYPE_APPGW => '#^/subscriptions/[0-9a-f-]{36}/resourceGroups/[^/]+/providers/Microsoft\.Network/(?:applicationGateways|loadBalancers)/[^/]+$#i',
	];

	/**
	 * Azure Monitor metric namespace for Virtual Machines.
	 */
	private const METRIC_NAMESPACE = 'Microsoft.Compute/virtualMachines';

	/**
	 * Metric catalog from docs/research/metric-catalogs.md.
	 * Row format: [resourceType, metricNamespace, metricName, aggregation, convert].
	 *
	 * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
	 */
	private const METRICS = [
		'azvm_cpu_pct'           => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Percentage CPU', 'Average', 'value'],
		'azvm_net_in_Bps'        => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Network In Total', 'Total', 'rate60'],
		'azvm_net_out_Bps'       => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Network Out Total', 'Total', 'rate60'],
		'azvm_dsk_rd_Bps'        => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Disk Read Bytes', 'Total', 'rate60'],
		'azvm_dsk_wr_Bps'        => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Disk Write Bytes', 'Total', 'rate60'],
		'azvm_dsk_rd_ops'        => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Disk Read Operations/Sec', 'Average', 'value'],
		'azvm_dsk_wr_ops'        => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Disk Write Operations/Sec', 'Average', 'value'],
		'azvm_os_dsk_qdepth'     => [self::TYPE_VM, self::METRIC_NAMESPACE, 'OS Disk Queue Depth', 'Average', 'value'],
		'azvm_data_dsk_iops_pct' => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Data Disk IOPS Consumed Percentage', 'Average', 'value'],
		'azvm_avail'             => [self::TYPE_VM, self::METRIC_NAMESPACE, 'VmAvailabilityMetric', 'Minimum', 'value'],
		'azvm_mem_avail'         => [self::TYPE_VM, self::METRIC_NAMESPACE, 'Available Memory Bytes', 'Average', 'value'],
		'azsql_cpu_pct'          => [self::TYPE_SQL, 'Microsoft.Sql/servers/databases', 'cpu_percent', 'Average', 'value'],
		'azsql_dtu_pct'          => [self::TYPE_SQL, 'Microsoft.Sql/servers/databases', 'dtu_consumption_percent', 'Average', 'value'],
		'azsql_storage_pct'      => [self::TYPE_SQL, 'Microsoft.Sql/servers/databases', 'storage_percent', 'Average', 'value'],
		'azgw_healthy_hosts'     => [self::TYPE_APPGW, 'Microsoft.Network/applicationGateways', 'HealthyHostCount', 'Average', 'value'],
		'azgw_failed_reqs'       => [self::TYPE_APPGW, 'Microsoft.Network/applicationGateways', 'FailedRequests', 'Total', 'value'],
		'azgw_total_reqs'        => [self::TYPE_APPGW, 'Microsoft.Network/applicationGateways', 'TotalRequests', 'Total', 'value'],
	];

	/**
	 * Return the read-only Azure Monitor metric catalog.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
	 */
	public static function metricCatalog(): array {
		return self::METRICS;
	}

	/** @var array<string, array{token: Secret, expiresAt: int}> */
	private array $tokens = [];

	/**
	 * Construct an Azure driver bound to a guarded HTTP transport and clock.
	 *
	 * @param HttpTransport $http  guarded outbound transport
	 * @param Clock         $clock wall clock for token expiry and metric windows
	 */
	public function __construct(private readonly HttpTransport $http, private readonly Clock $clock) {
	}

	/**
	 * Return Provider::Azure.
	 *
	 * @return Provider
	 */
	public function provider(): Provider {
		return Provider::Azure;
	}

	/**
	 * Build the outbound host allowlist for an Azure account's configured regions.
	 *
	 * @param Account $account target Azure account
	 * @return OutboundPolicy
	 */
	public function endpoints(Account $account): OutboundPolicy {
		$hosts = [AzureAuth::LOGIN_HOST, self::ARM_HOST];

		foreach ($this->regions($account) as $region) {
			$hosts[] = $region . '.metrics.monitor.azure.com';
		}

		$plain = $account->credentialSource === CredentialSource::Instance ? [AzureAuth::IMDS_HOST] : [];

		return new OutboundPolicy(array_values(array_unique($hosts)), [443], $plain);
	}

	/**
	 * Return the fixed read-only Azure operations allowed through GuardedTransport.
	 *
	 * @return list<Operation>
	 */
	public function operations(): array {
		$uuid   = self::UUID_RE;
		$region = self::REGION_RE;

		return [
			new Operation(
				'Entra ID Token Request',
				'POST',
				AzureAuth::LOGIN_HOST,
				"#^/$uuid/oauth2/v2\\.0/token$#",
				'/^client_id=[^&]+&scope=[^&]+&client_secret=[^&]+&grant_type=client_credentials$/'
			),
			new Operation(
				'Azure IMDS Managed Identity Token',
				'GET',
				AzureAuth::IMDS_HOST,
				'#^/metadata/identity/oauth2/token$#',
				null,
				'/^api-version=2018-02-01&resource=https%3A%2F%2F(management\.azure\.com|metrics\.monitor\.azure\.com)%2F(&client_id=' . $uuid . ')?$/'
			),
			new Operation(
				'ARM Resource Graph VM Query',
				'POST',
				self::ARM_HOST,
				'#^/providers/Microsoft\.ResourceGraph/resources$#',
				'#^\{"subscriptions":\["' . $uuid . '"\],"query":"Resources \| where type =~ \'microsoft\.compute\\\\/virtualmachines\'#',
				'/^api-version=2022-10-01$/'
			),
			new Operation(
				'ARM List Virtual Machines',
				'GET',
				self::ARM_HOST,
				"#^/subscriptions/$uuid/providers/Microsoft\\.Compute/virtualMachines$#",
				null,
				'/^api-version=2024-07-01(&\$skiptoken=[A-Za-z0-9._~%+=\\/-]+)?$/'
			),
			new Operation(
				'Azure Monitor Metrics GetBatch',
				'POST',
				"#^$region\\.metrics\\.monitor\\.azure\\.com$#",
				"#^/subscriptions/$uuid/metrics:getBatch$#",
				'/^\{"resourceids":\[[^\]]+\]\}$/',
				'/^metricnamespace=(Microsoft\.Compute%2FvirtualMachines|Microsoft\.Sql%2Fservers%2Fdatabases|Microsoft\.Network%2FapplicationGateways|Microsoft\.Network%2FloadBalancers)&metricnames=[^&]+&aggregation=(Average|Total|Minimum|Maximum)&interval=PT1M&starttime=[^&]+&endtime=[^&]+&api-version=2023-10-01$/'
			),
		];
	}

	/**
	 * Verify ARM and Azure Monitor token acquisition and read permission.
	 *
	 * Lists VMs via ARM and, when a VM is available in an allowed region, runs a
	 * regional Azure Monitor metrics:getBatch probe to confirm Monitoring Reader
	 * access. Returns VerifyStatus::Partial when ARM succeeds and tokens were
	 * acquired but no VM is available to test metrics access.
	 *
	 * @param Account $account    target Azure account
	 * @param Secret  $credential service principal JSON or empty for Instance
	 * @return VerifyStatus
	 */
	public function verify(Account $account, Secret $credential): VerifyStatus {
		try {
			$subscription = $this->subscription($account);
			$regions      = $this->regions($account);
			$regionSet    = array_flip($regions);
			$armToken     = $this->tokenFor($account, $credential, 'arm');
			$metricsToken = $this->tokenFor($account, $credential, 'metrics');

			$vmList = $this->sendJson(
				'GET',
				'https://' . self::ARM_HOST . '/subscriptions/' . $subscription
					. '/providers/Microsoft.Compute/virtualMachines?api-version=2024-07-01',
				$armToken
			);

			$probe = $this->selectProbeVm($vmList, $regionSet);

			if ($probe === null) {
				return VerifyStatus::Partial;
			}

			[$probeRegion, $probeId] = $probe;
			$now                     = $this->clock->now();
			$query                   = http_build_query([
				'metricnamespace' => self::METRIC_NAMESPACE,
				'metricnames'     => 'Percentage CPU',
				'aggregation'     => 'Average',
				'interval'        => 'PT1M',
				'starttime'       => gmdate('Y-m-d\TH:i:s\Z', $now - 600),
				'endtime'         => gmdate('Y-m-d\TH:i:s\Z', $now),
				'api-version'     => '2023-10-01',
			], '', '&', PHP_QUERY_RFC3986);

			try {
				$jsonBody = json_encode(['resourceids' => [$probeId]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
			} catch (\JsonException) {
				return VerifyStatus::Config;
			}

			$this->sendJson(
				'POST',
				'https://' . $probeRegion . '.metrics.monitor.azure.com/subscriptions/'
					. $subscription . '/metrics:getBatch?' . $query,
				$metricsToken,
				$jsonBody
			);

			return VerifyStatus::Ok;
		} catch (DriverError $error) {
			return VerifyStatus::fromError($error->errorClass);
		}
	}

	/**
	 * Pick the first valid VM in an allowlisted region from an ARM VM list response.
	 *
	 * @param array<array-key, mixed> $vmList    decoded ARM virtualMachines list response
	 * @param array<string, int>      $regionSet flipped allowlisted region map
	 * @return array{string, string}|null [region, armId] pair, or null when no probe VM is available
	 */
	private function selectProbeVm(array $vmList, array $regionSet): ?array {
		$items = is_array($vmList['value'] ?? null) ? $vmList['value'] : [];

		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}

			$id       = is_string($item['id'] ?? null) ? trim($item['id']) : '';
			$location = is_string($item['location'] ?? null) ? strtolower(trim($item['location'])) : '';

			if (preg_match(self::RESOURCE_ID_RE, $id) !== 1) {
				continue;
			}

			if (
				($regionSet !== [] && isset($regionSet[$location]))
				|| ($regionSet === [] && preg_match('/^' . self::REGION_RE . '$/', $location) === 1)
			) {
				return [$location, $id];
			}
		}

		return null;
	}

	/**
	 * Discover Azure Virtual Machines across the subscription via ARM Resource Graph.
	 *
	 * @param Account $account    target Azure account
	 * @param Secret  $credential service principal JSON or empty for Instance
	 * @return Inventory
	 * @throws DriverError
	 */
	public function discover(Account $account, Secret $credential): Inventory {
		$subscription = $this->subscription($account);
		$regions      = $this->regions($account);
		$regionSet    = array_flip($regions);
		$armToken     = $this->tokenFor($account, $credential, 'arm');

		// Eventual-consistency safe: deduplicate across pages by lower-cased resource id.
		/** @var array<string, CloudResource> $seen */
		$seen      = [];
		$requests  = 0;
		$skipToken = null;

		$kql = "Resources | where type =~ 'microsoft.compute/virtualmachines'"
			. ' | project id, name, location | order by id asc';

		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$payload = [
				'subscriptions' => [$subscription],
				'query'         => $kql,
				'options'       => ['$top' => 1000, 'resultFormat' => 'objectArray'],
			];

			if ($skipToken !== null) {
				$payload['options']['$skipToken'] = $skipToken;
			}

			try {
				$jsonBody = json_encode($payload, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				throw new DriverError(ErrorClass::Config, 'failed to encode Resource Graph query');
			}

			$body = $this->sendJson(
				'POST',
				'https://' . self::ARM_HOST . '/providers/Microsoft.ResourceGraph/resources?api-version=2022-10-01',
				$armToken,
				$jsonBody,
				preserveObjects: true
			);
			$requests++;

			// Only complete inventories can safely advance missing-resource counters.
			$rows = $body['data'] ?? null;

			if (!is_array($rows)) {
				throw new DriverError(ErrorClass::Malformed, 'Azure Resource Graph data list missing');
			}

			$next = self::nextInventoryPage($body, $page, count($rows));

			foreach ($rows as $row) {
				if (!$row instanceof \stdClass) {
					throw new DriverError(ErrorClass::Malformed, 'invalid Azure Resource Graph row');
				}

				$id       = is_string($row->id ?? null) ? trim($row->id) : '';
				$name     = is_string($row->name ?? null) ? trim($row->name) : '';
				$location = is_string($row->location ?? null) ? strtolower(trim($row->location)) : '';

				if ($location === '' || preg_match(self::RESOURCE_ID_RE, $id) !== 1) {
					throw new DriverError(ErrorClass::Malformed, 'invalid Azure Resource Graph VM identity');
				}

				if ($regionSet !== [] && !isset($regionSet[$location])) {
					continue;
				}

				$key = strtolower($id);

				if (!isset($seen[$key])) {
					$seen[$key] = new CloudResource(
						self::TYPE_VM,
						$location . '|' . $id,
						$name !== '' ? $name : basename($id),
						$location
					);
				}
			}

			if ($next === '') {
				return new Inventory(array_values($seen), $requests);
			}

			$skipToken = $next;
		}

		throw new DriverError(ErrorClass::Malformed, 'Azure Resource Graph query exceeded max pages');
	}

	/**
	 * A truncated Resource Graph response can omit the continuation token.
	 *
	 * @param array<array-key, mixed> $body Resource Graph response
	 * @param int $page one-based page number
	 * @param int $rowCount raw page size before region filtering or deduplication
	 * @throws DriverError
	 */
	private static function nextInventoryPage(array $body, int $page, int $rowCount): string {
		$token     = $body['$skipToken'] ?? '';
		$truncated = $body['resultTruncated'] ?? false;

		if (!is_string($token) || !in_array($truncated, [true, false, 'true', 'false'], true)) {
			throw new DriverError(ErrorClass::Malformed, 'invalid Azure Resource Graph pagination');
		}

		$token = trim($token);

		if ($token === '' && ($truncated === true || $truncated === 'true')) {
			throw new DriverError(ErrorClass::Transient, 'Azure Resource Graph returned a truncated inventory');
		}

		// The total can change between pages as Resource Graph catches up.
		if (array_key_exists('count', $body) && $body['count'] !== $rowCount) {
			throw new DriverError(ErrorClass::Malformed, 'Azure Resource Graph page count mismatch');
		}

		if ($page === 1 && $token === '' && array_key_exists('totalRecords', $body) && $body['totalRecords'] !== $rowCount) {
			throw new DriverError(ErrorClass::Malformed, 'Azure Resource Graph inventory count mismatch');
		}

		return $token;
	}

	/**
	 * Collect batched Azure Monitor VM metrics up to MAX_BATCH resources per call.
	 *
	 * @param Account             $account    target Azure account
	 * @param Secret              $credential service principal JSON or empty for Instance
	 * @param list<MetricRequest> $requests   metric series to collect
	 * @return CollectResult
	 */
	public function collect(Account $account, Secret $credential, array $requests): CollectResult {
		if ($requests === []) {
			return new CollectResult([], 0);
		}

		try {
			$subscription = $this->subscription($account);
			$regions      = $this->regions($account);
			$metricsToken = $this->tokenFor($account, $credential, 'metrics');
		} catch (DriverError $e) {
			return new CollectResult([], 0, $e->errorClass, $e->retryAfter);
		}

		$regionSet     = array_flip($regions);
		$defaultRegion = $regions[0] ?? null;

		/**
		 * Group by region, metric namespace, and aggregation, then by resource ARM ID.
		 *
		 * @var array<string, array<string, array<string, array<string, list<MetricRequest>>>>> $grouped
		 */
		$grouped = [];
		$error   = null;

		foreach ($requests as $request) {
			$target = self::batchTarget($request, $regionSet, $defaultRegion);

			if ($target === null) {
				$error ??= ErrorClass::Config;

				continue;
			}

			[$region, $namespace, $aggregation, $armId] = $target;
			$grouped[$region][$namespace][$aggregation][$armId][] = $request;
		}

		$now          = $this->clock->now();
		$endTime      = gmdate('Y-m-d\TH:i:s\Z', $now);
		$startTime    = gmdate('Y-m-d\TH:i:s\Z', $now - max($account->collectInterval * 2, 600));
		$observations = [];
		$sent         = 0;
		$retryAfter   = 0;
		/** @var array<string, int|false> $tsCache */
		$tsCache      = [];

		foreach ($grouped as $region => $byNamespace) {
			foreach ($byNamespace as $namespace => $byAggregation) {
				foreach ($byAggregation as $aggregation => $byResource) {
					$armIds = array_keys($byResource);

					foreach (array_chunk($armIds, self::MAX_BATCH) as $batchIds) {
						$metricNames = [];
						/** @var array<string, array<string, MetricRequest>> $lookup lowerArmId => (providerMetricName => MetricRequest) */
						$lookup = [];

						foreach ($batchIds as $armId) {
							$lowerArm = strtolower($armId);

							foreach ($byResource[$armId] as $req) {
								$providerMetric              = self::METRICS[$req->metric][2];
								$metricNames[$providerMetric] = true;
								$lookup[$lowerArm][$providerMetric] = $req;
							}
						}

						$query = http_build_query([
							'metricnamespace' => $namespace,
							'metricnames'     => implode(',', array_keys($metricNames)),
							'aggregation'     => $aggregation,
							'interval'        => 'PT1M',
							'starttime'       => $startTime,
							'endtime'         => $endTime,
							'api-version'     => '2023-10-01',
						], '', '&', PHP_QUERY_RFC3986);

						try {
							$jsonBody = json_encode(['resourceids' => $batchIds], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
						} catch (\JsonException) {
							$error ??= ErrorClass::Config;

							continue;
						}

						$url = 'https://' . $region . '.metrics.monitor.azure.com/subscriptions/'
							. $subscription . '/metrics:getBatch?' . $query;

						try {
							$sent++;
							$body = $this->sendJson('POST', $url, $metricsToken, $jsonBody);
						} catch (DriverError $e) {
							$stops      = in_array($e->errorClass, [ErrorClass::Auth, ErrorClass::Permission, ErrorClass::Throttled], true);
							$error      = $stops || $error === null ? $e->errorClass : $error;
							$retryAfter = $e->retryAfter;

							if ($stops) {
								return new CollectResult($observations, $sent, $error, $retryAfter);
							}

							continue;
						}

						$values    = is_array($body['values'] ?? null) ? $body['values'] : [];
						$fetchedAt = $this->clock->now();

						foreach ($values as $entry) {
							if (!is_array($entry)) {
								continue;
							}

							$resId = is_string($entry['resourceid'] ?? null) ? strtolower(trim($entry['resourceid'])) : '';

							if ($resId === '' || !isset($lookup[$resId])) {
								continue;
							}

							$metricsList = is_array($entry['value'] ?? null) ? $entry['value'] : [];

							foreach ($metricsList as $metricBlock) {
								if (!is_array($metricBlock)) {
									continue;
								}

								$nameObj = $metricBlock['name'] ?? null;
								$mName   = is_array($nameObj) && is_string($nameObj['value'] ?? null)
									? $nameObj['value']
									: (is_string($nameObj) ? $nameObj : '');

								// Azure applies the batch's metric list to every resource. Ignore errors
								// only for metrics known to be requested exclusively on other resources.
								if (isset($metricNames[$mName]) && !isset($lookup[$resId][$mName])) {
									continue;
								}

								$errCode = is_string($metricBlock['errorCode'] ?? null) ? trim($metricBlock['errorCode']) : '';

								if ($errCode !== '' && strcasecmp($errCode, 'Success') !== 0) {
									$error ??= ErrorClass::Transient;

									continue;
								}

								if ($mName === '' || !isset($lookup[$resId][$mName])) {
									continue;
								}

								$req   = $lookup[$resId][$mName];
								$point = self::latestPoint($metricBlock, $aggregation, $tsCache);

								if ($point === null) {
									continue;
								}

								$convert        = self::METRICS[$req->metric][4];
								$val            = $convert === 'rate60' ? $point[1] / 60.0 : $point[1];
								$observations[] = new Observation(
									$req->resourceId,
									$req->metric,
									$val,
									$point[0],
									$fetchedAt
								);
							}
						}
					}
				}
			}
		}

		return new CollectResult($observations, $sent, $error, $retryAfter);
	}

	/**
	 * Azure Monitor metrics:getBatch accepts up to 50 resources per call for
	 * one region, namespace, and aggregation, billed at $0.01 per 1,000 calls at list
	 * price (excluding shared subscription free tiers, per UsageEstimate).
	 */
	public function estimate(array $requests, int $intervalSeconds, ?Account $account = null): UsageEstimate {
		$perCollection = count($this->batchStarts($requests, $account));
		$perMonth      = self::monthlyRequests($perCollection, $intervalSeconds);
		$monthlyCost   = round($perMonth * self::PRICE_PER_CALL, 4);

		return new UsageEstimate($perCollection, $perMonth, $monthlyCost, self::PRICE_SOURCE, self::PRICE_CHECKED);
	}

	/**
	 * Keep the stored order up to the first series that opens an unaffordable batch.
	 *
	 * @param list<MetricRequest> $requests
	 */
	public function affordablePrefix(Account $account, array $requests): int {
		if ($account->monthlyCeiling === null) {
			return count($requests);
		}

		foreach ($this->batchStarts($requests, $account) as $batch => $index) {
			$perMonth = self::monthlyRequests($batch + 1, $account->collectInterval);

			// Retain the full five-decimal call price when comparing with the ceiling.
			if (round($perMonth * self::PRICE_PER_CALL, 5) > $account->monthlyCeiling) {
				return $index;
			}
		}

		return count($requests);
	}

	/**
	 * Project the number of batch calls over a 30-day month.
	 */
	private static function monthlyRequests(int $batches, int $intervalSeconds): int {
		return (int) ceil($batches * self::MONTH / max(1, $intervalSeconds));
	}

	/**
	 * Only the first metric for a distinct resource takes a slot in its group.
	 *
	 * @param list<MetricRequest> $requests
	 * @return list<int> series indexes that require another metrics:getBatch call
	 */
	private function batchStarts(array $requests, ?Account $account): array {
		$regions       = $account === null ? [] : $this->regions($account);
		$regionSet     = array_flip($regions);
		$defaultRegion = $account === null ? '' : ($regions[0] ?? null);
		$seen          = [];
		$starts        = [];

		foreach ($requests as $index => $request) {
			$target = self::batchTarget($request, $regionSet, $defaultRegion);

			if ($target === null) {
				continue;
			}

			[$region, $namespace, $aggregation, $armId] = $target;
			$group = $region . '|' . $namespace . '|' . $aggregation;

			if (isset($seen[$group][$armId])) {
				continue;
			}

			if (count($seen[$group] ?? []) % self::MAX_BATCH === 0) {
				$starts[] = $index;
			}

			$seen[$group][$armId] = true;
		}

		return $starts;
	}

	/**
	 * Resolve the same resource and grouping keys for collection and budgeting.
	 *
	 * @param array<string, int> $regionSet
	 * @return array{string, string, string, string}|null region, namespace, aggregation and ARM ID
	 */
	private static function batchTarget(MetricRequest $request, array $regionSet, ?string $defaultRegion): ?array {
		$spec = self::METRICS[$request->metric] ?? null;

		if ($spec === null || $request->resourceType !== $spec[0]) {
			return null;
		}

		[$region, $armId] = self::splitRegionAndArmId($request->providerId, $regionSet, $defaultRegion);

		if ($region === null || preg_match(self::ID_PATTERNS[$spec[0]], $armId) !== 1) {
			return null;
		}

		$namespace = $spec[1];

		if ($spec[0] === self::TYPE_APPGW && stripos($armId, '/providers/Microsoft.Network/loadBalancers/') !== false) {
			$namespace = 'Microsoft.Network/loadBalancers';
		}

		return [$region, $namespace, $spec[3], $armId];
	}

	/**
	 * Extract the newest finite datapoint for an Azure Monitor metric block.
	 *
	 * @param array<array-key, mixed>  $metricBlock decoded Azure metric block
	 * @param string                   $aggregation Azure aggregation field name
	 * @param array<string, int|false> $tsCache     memoized ISO-8601 timestamp map
	 * @return array{int, float}|null
	 */
	private static function latestPoint(array $metricBlock, string $aggregation, array &$tsCache): ?array {
		$field      = strtolower($aggregation);
		$timeseries = is_array($metricBlock['timeseries'] ?? null) ? $metricBlock['timeseries'] : [];
		$bestTs     = null;
		$bestVal    = null;

		foreach ($timeseries as $tsEntry) {
			if (!is_array($tsEntry) || !is_array($tsEntry['data'] ?? null)) {
				continue;
			}

			foreach ($tsEntry['data'] as $sample) {
				if (!is_array($sample)) {
					continue;
				}

				$timeStr = is_string($sample['timeStamp'] ?? null) ? $sample['timeStamp'] : '';

				if ($timeStr === '') {
					continue;
				}

				if (!array_key_exists($timeStr, $tsCache)) {
					$tsCache[$timeStr] = strtotime($timeStr);
				}

				$ts  = $tsCache[$timeStr];
				$raw = $sample[$field] ?? null;

				if ($ts === false || !is_numeric($raw) || !is_finite((float) $raw)) {
					continue;
				}

				if ($bestTs === null || $ts > $bestTs) {
					$bestTs  = $ts;
					$bestVal = (float) $raw;
				}
			}
		}

		return $bestTs !== null && $bestVal !== null ? [$bestTs, $bestVal] : null;
	}

	/**
	 * @throws DriverError
	 */
	private function subscription(Account $account): string {
		$sub = $account->scope['subscription'] ?? '';

		if ($sub === '' || preg_match('/^' . self::UUID_RE . '$/', $sub) !== 1) {
			throw new DriverError(ErrorClass::Config, 'valid Azure subscription is required');
		}

		return $sub;
	}

	/**
	 * @return list<string>
	 */
	private function regions(Account $account): array {
		$raw = $account->scope['regions'] ?? '';

		if ($raw === '') {
			return [];
		}

		return array_values(array_filter(explode(',', $raw), static fn (string $r): bool => $r !== ''));
	}

	/**
	 * Split a region-prefixed ARM resource ID using an O(1) region hash set.
	 *
	 * @param string             $providerId    stored provider resource identifier
	 * @param array<string, int> $regionSet     flipped allowlisted region map
	 * @param ?string            $defaultRegion fallback region when no prefix is present
	 * @return array{?string, string}
	 */
	private static function splitRegionAndArmId(string $providerId, array $regionSet, ?string $defaultRegion): array {
		$pipe = strpos($providerId, '|');

		if ($pipe !== false) {
			$region = strtolower(substr($providerId, 0, $pipe));
			$armId  = substr($providerId, $pipe + 1);

			if (
				($regionSet !== [] && isset($regionSet[$region]))
				|| ($regionSet === [] && preg_match('/^' . self::REGION_RE . '$/', $region) === 1)
			) {
				return [$region, $armId];
			}

			return [null, $armId];
		}

		return [$defaultRegion, $providerId];
	}

	/**
	 * @throws DriverError
	 */
	private function tokenFor(Account $account, Secret $credential, string $plane): Secret {
		$now = $this->clock->now();

		if (isset($this->tokens[$plane]) && $this->tokens[$plane]['expiresAt'] > $now + 60) {
			return $this->tokens[$plane]['token'];
		}

		if ($account->credentialSource === CredentialSource::Instance) {
			$resource = $plane === 'arm' ? AzureAuth::ARM_RESOURCE : AzureAuth::METRICS_RES;
			$clientId = null;

			if (!$credential->isEmpty()) {
				$decoded = json_decode($credential->reveal(), true, 8);

				if (is_array($decoded) && is_string($decoded['client_id'] ?? null)) {
					$clientId = trim($decoded['client_id']);
				}
			}

			$result = AzureAuth::acquireManagedIdentityToken($this->http, $resource, $now, $clientId, $this->clock);
		} else {
			$tenant = $account->scope['tenant'] ?? '';

			try {
				$doc = json_decode($credential->reveal(), true, 16, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				throw new DriverError(ErrorClass::Config, 'Azure credential must be JSON');
			}

			if (!is_array($doc)) {
				throw new DriverError(ErrorClass::Config, 'Azure credential must be a JSON object');
			}

			if (isset($doc['client_certificate']) || isset($doc['private_key'])) {
				throw new DriverError(ErrorClass::Config, 'Azure certificate assertions are not supported; use client_secret or managed identity');
			}

			$clientId     = is_string($doc['client_id'] ?? null) ? trim($doc['client_id']) : '';
			$clientSecret = is_string($doc['client_secret'] ?? null) ? $doc['client_secret'] : '';
			$scope        = $plane === 'arm' ? AzureAuth::ARM_SCOPE : AzureAuth::METRICS_SCOPE;

			$result = AzureAuth::acquireClientCredentialsToken($this->http, $tenant, $clientId, $clientSecret, $scope, $now, $this->clock);
		}

		$this->tokens[$plane] = $result;

		return $result['token'];
	}

	/**
	 * @return array<array-key, mixed>
	 * @throws DriverError
	 */
	private function sendJson(string $method, string $url, Secret $token, ?string $body = null, bool $preserveObjects = false): array {
		$headers = [
			'Authorization' => 'Bearer ' . $token->reveal(),
			'Accept'        => 'application/json',
		];

		if ($body !== null) {
			$headers['Content-Type'] = 'application/json';
		}

		try {
			$response = $this->http->send(new HttpRequest($method, $url, $headers, $body));
		} catch (TransportError $e) {
			throw DriverError::fromTransport($e);
		}

		DriverError::checkHttpStatus($response, $this->clock, [529 => ErrorClass::Throttled]);

		try {
			// Resource Graph must distinguish an empty data array from an empty object.
			$decoded = json_decode($response->body, !$preserveObjects, 64, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new DriverError(ErrorClass::Malformed, 'Azure response is not JSON');
		}

		if ($decoded instanceof \stdClass) {
			return get_object_vars($decoded);
		}

		if (!is_array($decoded)) {
			throw new DriverError(ErrorClass::Malformed, 'Azure response is not an object');
		}

		return $decoded;
	}
}
