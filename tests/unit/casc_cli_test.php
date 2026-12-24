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

use Somethingwithproof\Cloud\AccountRepository;
use Somethingwithproof\Cloud\CascProvider;
use Somethingwithproof\Cloud\Cli;
use Somethingwithproof\Cloud\CredentialStore;
use Somethingwithproof\Cloud\FixedClock;
use Somethingwithproof\Cloud\HealthRepository;
use Somethingwithproof\Cloud\Replication;
use Somethingwithproof\Cloud\ReplicationRepository;
use Somethingwithproof\Cloud\ResourceRepository;
use Somethingwithproof\Cloud\SecretRepository;

function cloud_casc_fixture(bool $withCredentials = true): array {
	$clock = new FixedClock(1731542400);
	$acc   = new AccountRepository(false, $clock);
	$rep   = new Replication(
		new ReplicationRepository(false),
		$acc,
		new HealthRepository(false),
		new ResourceRepository(false, $clock),
		$clock
	);
	$creds = $withCredentials
		? new CredentialStore(new SecretRepository(false, $clock), '/etc/cacti/vault.key', '/etc/cacti/creds')
		: null;
	$casc  = new CascProvider($acc, $rep, $creds);

	return [$casc, new Cli($casc)];
}

beforeEach(function () {
	$GLOBALS['__cloud_db_rows'] = [
		'FROM poller WHERE disabled' => [
			['id' => 1, 'name' => 'Main Poller'],
			['id' => 2, 'name' => 'Remote Poller'],
		],
	];
	$GLOBALS['__cloud_db_exec'] = [];
	$GLOBALS['__cloud_db_fail'] = [];
});

afterEach(function () {
	$GLOBALS['__cloud_db_rows'] = [];
	$GLOBALS['__cloud_db_exec'] = [];
	$GLOBALS['__cloud_db_fail'] = [];
});

it('exports YAML and XML deterministically with vault references and zero raw secrets', function () {
	$GLOBALS['__cloud_db_rows'] += [
		'FROM plugin_cloud_account ORDER BY name' => [
			[
				'id'                => 2,
				'provider'          => 'aws',
				'name'              => 'aws-prod',
				'poller_id'         => 2,
				'scope'             => json_encode(['account_id' => '123456789012', 'regions' => 'us-east-1']),
				'credential_source' => 'vault',
				'collect_interval'  => 300,
				'discover_interval' => 3600,
				'request_share'     => 50,
				'monthly_ceiling'   => 25.5,
				'admin_state'       => 'enabled',
			],
			[
				'id'                => 1,
				'provider'          => 'digitalocean',
				'name'              => 'do-main',
				'poller_id'         => 1,
				'scope'             => '{}',
				'credential_source' => 'vault',
				'collect_interval'  => 300,
				'discover_interval' => 3600,
				'request_share'     => 50,
				'monthly_ceiling'   => null,
				'admin_state'       => 'enabled',
			],
		],
	];

	[$casc, $cli] = cloud_casc_fixture();
	$yaml         = $casc->export('yaml');
	$xml          = $casc->export('xml');

	expect($yaml)->toContain('credential_ref: vault:account:aws-prod')
		->and($yaml)->toContain('credential_ref: vault:account:do-main')
		->and($yaml)->toContain('account_id: 123456789012')
		->and($xml)->toContain('<credential_ref>vault:account:aws-prod</credential_ref>')
		->and($xml)->toContain('<cloud_config schema_version="1">');

	// Both exported formats validate cleanly round-trip, and change nothing.
	expect($casc->plan($yaml, 'yaml')['actions'])->toBe([]);
	expect($casc->validate($yaml, 'yaml')['valid'])->toBeTrue()
		->and($casc->validate($xml, 'xml')['valid'])->toBeTrue();

	// CLI export matches.
	$res = $cli->run(['export', '--format=yaml'], static fn (): ?string => null);
	expect($res['exitCode'])->toBe(0)->and($res['stdout'])->toBe($yaml);
});

it('rejects raw secret fields in CasC manifests', function () {
	[$casc] = cloud_casc_fixture();
	$badYaml = <<<YAML
schema_version: 1
accounts:
  - name: leaky-aws
    provider: aws
    poller_id: 1
    credential_source: vault
    secret_access_key: super-secret-raw-key
    collect_interval: 300
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope:
      account_id: 123456789012
      regions: us-east-1
YAML;

	$check = $casc->validate($badYaml, 'yaml');

	expect($check['valid'])->toBeFalse()
		->and(implode("\n", $check['errors']))->toContain('raw secret field "secret_access_key" is forbidden');
});

it('plans deterministic diffs with SHA-256 PLAN_HASH and refuses apply without exact confirmation', function () {
	$GLOBALS['__cloud_db_rows'] += [
		'FROM plugin_cloud_account ORDER BY name' => [
			[
				'id'                => 1,
				'provider'          => 'digitalocean',
				'name'              => 'do-main',
				'poller_id'         => 1,
				'scope'             => '{}',
				'credential_source' => 'vault',
				'collect_interval'  => 300,
				'discover_interval' => 3600,
				'request_share'     => 50,
				'monthly_ceiling'   => null,
				'admin_state'       => 'enabled',
			],
		],
		'FROM plugin_cloud_account WHERE id' => [
			[
				'id'                => 1,
				'provider'          => 'digitalocean',
				'name'              => 'do-main',
				'poller_id'         => 1,
				'scope'             => '{}',
				'credential_source' => 'vault',
				'collect_interval'  => 300,
				'discover_interval' => 3600,
				'request_share'     => 50,
				'monthly_ceiling'   => null,
				'admin_state'       => 'enabled',
			],
		],
	];

	$desiredYaml = <<<YAML
schema_version: 1
accounts:
  - name: do-main
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    credential_ref: vault:account:do-main
    collect_interval: 600
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope: {}
  - name: do-new
    provider: digitalocean
    poller_id: 2
    credential_source: vault
    credential_ref: vault:account:do-new
    collect_interval: 300
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope: {}
YAML;

	[$casc, $cli] = cloud_casc_fixture();
	$plan1        = $casc->plan($desiredYaml, 'yaml');
	$plan2        = $casc->plan($desiredYaml, 'yaml');

	expect($plan1['valid'])->toBeTrue()
		->and($plan1['plan_hash'])->toMatch('/^[0-9a-f]{64}$/')
		->and($plan1['plan_hash'])->toBe($plan2['plan_hash'])
		->and(array_column($plan1['actions'], 'action'))->toBe(['update', 'create']);

	// Apply refuses missing or mismatched confirmation hash.
	$noConfirm  = $cli->run(['apply', '--file=cloud.yaml'], static fn (): string => $desiredYaml);
	$badConfirm = $cli->run(['apply', '--file=cloud.yaml', '--confirm=0000'], static fn (): string => $desiredYaml);

	expect($noConfirm['exitCode'])->toBe(2)
		->and($badConfirm['exitCode'])->toBe(1)
		->and($GLOBALS['__cloud_db_exec'])->toBe([]);

	// Apply succeeds with exact matching PLAN_HASH.
	$applied = $cli->run(
		['apply', '--file=cloud.yaml', '--confirm=' . $plan1['plan_hash']],
		static fn (): string => $desiredYaml
	);

	expect($applied['exitCode'])->toBe(0)
		->and($applied['stdout'])->toContain('APPLIED plan ' . $plan1['plan_hash'])
		->and($applied['stdout'])->toContain('created=1, updated=1, deleted=0');
});

it('accepts a provider that is not released only for the stored account that has it', function () {
	$row = [
		'id' => 2, 'provider' => 'aws', 'name' => 'aws-prod', 'poller_id' => 1,
		'scope' => json_encode(['account_id' => '123456789012', 'regions' => 'us-east-1']), 'credential_source' => 'vault',
		'collect_interval' => 300, 'discover_interval' => 3600, 'request_share' => 50, 'monthly_ceiling' => null, 'admin_state' => 'enabled',
	];
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account ORDER BY name'] = [$row];

	[$casc] = cloud_casc_fixture();
	$yaml   = $casc->export('yaml');

	expect($casc->validate($yaml, 'yaml')['valid'])->toBeTrue()
		->and($casc->validate(str_replace('aws-prod', 'aws-new', $yaml), 'yaml')['valid'])->toBeFalse();

	// The same name as another provider's account does not open it either.
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account ORDER BY name'] = [['provider' => 'digitalocean', 'scope' => '{}'] + $row];
	expect($casc->validate($yaml, 'yaml')['valid'])->toBeFalse();
});

it('renders read-only CLI health in text and json formats', function () {
	$GLOBALS['__cloud_db_rows'] = [
		'FROM plugin_cloud_account ORDER BY name' => [
			[
				'id'                => 1,
				'provider'          => 'digitalocean',
				'name'              => 'do-main',
				'poller_id'         => 1,
				'scope'             => '{}',
				'credential_source' => 'vault',
				'admin_state'       => 'enabled',
			],
		],
	];

	[, $cli] = cloud_casc_fixture();
	$text    = $cli->run(['health', '--format=text'], static fn (): ?string => null);
	$json    = $cli->run(['health', '--format=json'], static fn (): ?string => null);

	expect($text['exitCode'])->toBe(0)
		->and($text['stdout'])->toContain("do-main\tdigitalocean\t1\tenabled")
		->and($json['exitCode'])->toBe(0)
		->and(json_decode($json['stdout'], true)['accounts'][0]['name'] ?? null)->toBe('do-main');
});

it('rejects unrecognized enabled values, truncated YAML accounts, and missing XML accounts sections', function () {
	[$casc] = cloud_casc_fixture();

	$badEnabled = <<<YAML
schema_version: 1
accounts:
  - name: do-main
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    collect_interval: 300
    discover_interval: 3600
    request_share: 50
    enabled: maybe
    scope: {}
YAML;

	expect($casc->validate($badEnabled, 'yaml')['valid'])->toBeFalse()
		->and($casc->validate("schema_version: 1\naccounts:\n", 'yaml')['valid'])->toBeFalse()
		->and($casc->validate("schema_version: 1\naccounts: []\n", 'yaml')['valid'])->toBeTrue()
		->and($casc->validate('<?xml version="1.0"?><cloud_config/>', 'xml')['valid'])->toBeFalse()
		->and($casc->validate('<?xml version="1.0"?><cloud_config><accounts/></cloud_config>', 'xml')['valid'])->toBeTrue();
});

it('exercises canonical plugin_casc array descriptor callbacks for export, validate, plan, and apply', function () {
	[$casc] = cloud_casc_fixture();
	$desc   = $casc->descriptor();

	expect($desc['slug'])->toBe('cloud')
		->and($desc['schemaVersion'])->toBe('1.0');

	$exported = ($desc['export'])([]);
	expect($exported)->toBe(['schema_version' => 1, 'accounts' => []]);

	$desired = [
		'schema_version' => 1,
		'accounts'       => [
			[
				'name'              => 'do-array',
				'provider'          => 'digitalocean',
				'poller_id'         => 1,
				'credential_source' => 'vault',
				'credential_ref'    => 'vault:account:do-array',
				'collect_interval'  => 300,
				'discover_interval' => 3600,
				'request_share'     => 50,
				'enabled'           => true,
				'scope'             => [],
			],
		],
	];

	expect(($desc['validate'])($desired))->toBe([]);
	expect(($desc['validate'])(['schema_version' => 99, 'accounts' => []]))->not->toBeEmpty();

	$plan = ($desc['plan'])($desired, []);
	expect($plan['valid'])->toBeTrue()
		->and($plan['actions'])->toHaveCount(1)
		->and($plan['actions'][0]['action'])->toBe('create');

	$badApply = ($desc['apply'])($desired, '0000', ['user_id' => 1]);
	expect($badApply['applied'])->toBeFalse();

	$goodApply = ($desc['apply'])($desired, $plan['plan_hash'], ['user_id' => 1]);
	expect($goodApply['applied'])->toBeTrue()
		->and($goodApply['created'])->toBe(1);
});

it('keeps CasC poller validation closed when lookup is empty or fails', function () {
	[$casc] = cloud_casc_fixture();
	$yaml   = <<<YAML
schema_version: 1
accounts:
  - name: ghost-poller
    provider: digitalocean
    poller_id: 99
    credential_source: vault
    collect_interval: 300
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope: {}
YAML;

	// Empty poller allowlist stays closed and rejects arbitrary IDs.
	$GLOBALS['__cloud_db_rows']['FROM poller WHERE disabled'] = [];
	$emptyCheck = $casc->validate($yaml, 'yaml');
	expect($emptyCheck['valid'])->toBeFalse()
		->and(implode("\n", $emptyCheck['errors']))->toContain('poller_id');

	// Failed poller lookup reports the lookup error explicitly.
	$GLOBALS['__cloud_db_rows']['FROM poller WHERE disabled'] = false;
	$failCheck = $casc->validate($yaml, 'yaml');
	expect($failCheck['valid'])->toBeFalse()
		->and(implode("\n", $failCheck['errors']))->toContain('Unable to load enabled pollers');
});

it('rejects unrecognized enabled values in both YAML and XML while preserving defaults and explicit booleans', function () {
	[$casc] = cloud_casc_fixture();

	$badXml = '<?xml version="1.0"?><cloud_config schema_version="1"><accounts><account>'
		. '<name>do-xml</name><provider>digitalocean</provider><poller_id>1</poller_id>'
		. '<credential_source>vault</credential_source><enabled>flase</enabled><scope/>'
		. '</account></accounts></cloud_config>';
	$nullYaml = <<<YAML
schema_version: 1
accounts:
  - name: do-null
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    enabled: null
    scope: {}
YAML;
	$omittedYaml = <<<YAML
schema_version: 1
accounts:
  - name: do-default
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    scope: {}
YAML;
	$falseXml = '<?xml version="1.0"?><cloud_config schema_version="1"><accounts><account>'
		. '<name>do-off</name><provider>digitalocean</provider><poller_id>1</poller_id>'
		. '<credential_source>vault</credential_source><enabled>false</enabled><scope/>'
		. '</account></accounts></cloud_config>';

	expect($casc->validate($badXml, 'xml')['valid'])->toBeFalse()
		->and($casc->validate($nullYaml, 'yaml')['valid'])->toBeFalse();

	$defaultRes = $casc->validate($omittedYaml, 'yaml');
	$falseRes   = $casc->validate($falseXml, 'xml');
	expect($defaultRes['valid'])->toBeTrue()
		->and($defaultRes['accounts'][0]->enabled())->toBeTrue()
		->and($falseRes['valid'])->toBeTrue()
		->and($falseRes['accounts'][0]->enabled())->toBeFalse();
});

it('matches existing accounts case-insensitively to plan in-place updates and rejects colliding desired names', function () {
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account ORDER BY name'] = [
		[
			'id'                => 12,
			'provider'          => 'digitalocean',
			'name'              => 'Prod',
			'poller_id'         => 1,
			'scope'             => '{}',
			'credential_source' => 'vault',
			'collect_interval'  => 300,
			'discover_interval' => 3600,
			'request_share'     => 50,
			'admin_state'       => 'enabled',
		],
	];

	[$casc] = cloud_casc_fixture();
	$renameYaml = <<<YAML
schema_version: 1
accounts:
  - name: prod
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    collect_interval: 300
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope: {}
YAML;

	$plan = $casc->plan($renameYaml, 'yaml');
	expect($plan['valid'])->toBeTrue()
		->and($plan['actions'])->toHaveCount(1)
		->and($plan['actions'][0]['action'])->toBe('update')
		->and($plan['actions'][0]['changes'])->toBe(['name']);

	$collidingYaml = <<<YAML
schema_version: 1
accounts:
  - name: Prod
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    scope: {}
  - name: prod
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    scope: {}
YAML;

	$colliding = $casc->validate($collidingYaml, 'yaml');
	expect($colliding['valid'])->toBeFalse()
		->and(implode("\n", $colliding['errors']))->toContain('duplicate account name');
});

it('invalidates the plan confirmation hash when prior account state changes concurrently', function () {
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account ORDER BY name'] = [
		[
			'id'                => 1,
			'provider'          => 'digitalocean',
			'name'              => 'do-main',
			'poller_id'         => 1,
			'scope'             => '{}',
			'credential_source' => 'vault',
			'collect_interval'  => 300,
			'discover_interval' => 3600,
			'request_share'     => 50,
			'admin_state'       => 'enabled',
		],
	];

	$desiredYaml = <<<YAML
schema_version: 1
accounts:
  - name: do-main
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    collect_interval: 600
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope: {}
YAML;

	[$casc] = cloud_casc_fixture();
	$plan1  = $casc->plan($desiredYaml, 'yaml');
	$plan1b = $casc->plan($desiredYaml, 'yaml');
	expect($plan1['plan_hash'])->toBe($plan1b['plan_hash']);

	// Another admin changes request_share from 50 to 20 before apply starts.
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account ORDER BY name'][0]['request_share'] = 20;
	$plan2 = $casc->plan($desiredYaml, 'yaml');

	expect($plan2['plan_hash'])->not->toBe($plan1['plan_hash']);

	$staleApply = $casc->apply($desiredYaml, $plan1['plan_hash']);
	expect($staleApply['applied'])->toBeFalse()
		->and($GLOBALS['__cloud_db_exec'])->toBe([]);
});

it('binds update and delete steps to the reviewed plan account IDs and rejects replaced accounts', function () {
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account ORDER BY name'] = [
		[
			'id'                => 7,
			'provider'          => 'digitalocean',
			'name'              => 'do-ephemeral',
			'poller_id'         => 1,
			'scope'             => '{}',
			'credential_source' => 'vault',
			'collect_interval'  => 300,
			'discover_interval' => 3600,
			'request_share'     => 50,
			'admin_state'       => 'enabled',
		],
	];

	// Simulate account 7 deleted and recreated as account 99 by the time apply runs the step.
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account WHERE id'] = static function (): array {
		return [
			[
				'id'                => 99,
				'provider'          => 'digitalocean',
				'name'              => 'do-ephemeral',
				'poller_id'         => 1,
				'scope'             => '{}',
				'credential_source' => 'vault',
				'collect_interval'  => 300,
				'discover_interval' => 3600,
				'request_share'     => 50,
				'admin_state'       => 'enabled',
			],
		];
	};

	[$casc] = cloud_casc_fixture();
	$empty  = "schema_version: 1\naccounts: []\n";
	$plan   = $casc->plan($empty, 'yaml');
	$res    = $casc->apply($empty, $plan['plan_hash']);

	expect($res['applied'])->toBeFalse()
		->and($res['deleted'])->toBe(0)
		->and(implode("\n", $res['errors']))->toContain('id 7')
		->and($GLOBALS['__cloud_db_exec'])->toBe([]);
});

it('cleans up stored vault credentials when moving off Vault and reports failed cleanup as a failed update', function () {
	$existingRow = [
		'id'                => 5,
		'provider'          => 'digitalocean',
		'name'              => 'do-vault',
		'poller_id'         => 1,
		'scope'             => '{}',
		'credential_source' => 'vault',
		'collect_interval'  => 300,
		'discover_interval' => 3600,
		'request_share'     => 50,
		'admin_state'       => 'enabled',
	];
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account ORDER BY name'] = [$existingRow];
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account WHERE id']      = [$existingRow];

	$moveToFileYaml = <<<YAML
schema_version: 1
accounts:
  - name: do-vault
    provider: digitalocean
    poller_id: 1
    credential_source: file
    credential_file: /etc/cacti/creds/do.token
    collect_interval: 300
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope: {}
YAML;

	[$casc] = cloud_casc_fixture();
	$plan   = $casc->plan($moveToFileYaml, 'yaml');

	// Successful cleanup runs DELETE s FROM plugin_cloud_secret ... AND records credential audit.
	$ok = $casc->apply($moveToFileYaml, $plan['plan_hash']);
	expect($ok['applied'])->toBeTrue()
		->and($ok['updated'])->toBe(1);
	$sqls = array_column($GLOBALS['__cloud_db_exec'], 'sql');
	expect(implode("\n", $sqls))->toContain('DELETE s FROM plugin_cloud_secret s');

	// Failed cleanup (forgetUnlessVault returns false) reports applied=false with an error.
	$GLOBALS['__cloud_db_exec'] = [];
	$GLOBALS['__cloud_db_fail'] = ['DELETE s FROM plugin_cloud_secret'];
	$failed = $casc->apply($moveToFileYaml, $plan['plan_hash']);
	expect($failed['applied'])->toBeFalse()
		->and(implode("\n", $failed['errors']))->toContain('Failed to remove stored vault credential');

	// Updates staying on Vault do NOT run vault cleanup.
	$GLOBALS['__cloud_db_exec'] = [];
	$GLOBALS['__cloud_db_fail'] = [];
	$stayVaultYaml = <<<YAML
schema_version: 1
accounts:
  - name: do-vault
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    collect_interval: 600
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope: {}
YAML;
	$stayPlan = $casc->plan($stayVaultYaml, 'yaml');
	$stayOk   = $casc->apply($stayVaultYaml, $stayPlan['plan_hash']);
	expect($stayOk['applied'])->toBeTrue()
		->and(implode("\n", array_column($GLOBALS['__cloud_db_exec'], 'sql')))->not->toContain('DELETE s FROM plugin_cloud_secret');
});

it('reports completed write counts and re-plan guidance on partial CLI apply failure instead of Apply refused', function () {
	$existingRow = [
		'id'                => 1,
		'provider'          => 'digitalocean',
		'name'              => 'a-delete-me',
		'poller_id'         => 1,
		'scope'             => '{}',
		'credential_source' => 'vault',
		'collect_interval'  => 300,
		'discover_interval' => 3600,
		'request_share'     => 50,
		'admin_state'       => 'enabled',
	];
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account ORDER BY name'] = [$existingRow];
	$GLOBALS['__cloud_db_rows']['FROM plugin_cloud_account WHERE id']      = [$existingRow];
	$GLOBALS['__cloud_db_fail'] = ['INSERT INTO plugin_cloud_account'];

	$desiredYaml = <<<YAML
schema_version: 1
accounts:
  - name: z-fail-create
    provider: digitalocean
    poller_id: 1
    credential_source: vault
    collect_interval: 300
    discover_interval: 3600
    request_share: 50
    enabled: true
    scope: {}
YAML;

	[$casc, $cli] = cloud_casc_fixture();
	$plan         = $casc->plan($desiredYaml, 'yaml');
	$res          = $cli->run(
		['apply', '--file=cloud.yaml', '--confirm=' . $plan['plan_hash']],
		static fn (): string => $desiredYaml
	);

	expect($res['exitCode'])->toBe(1)
		->and($res['stderr'])->toContain('deleted=1')
		->and($res['stderr'])->toContain('Generate a new plan before retrying.')
		->and($res['stderr'])->not->toContain('Apply refused');
});
