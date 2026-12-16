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

use Somethingwithproof\Cloud\Pages;
use Somethingwithproof\Cloud\Schema;
use Somethingwithproof\Cloud\Settings;

it('applies documented defaults to settings that were never saved', function () {
	$settings = Settings::fromRow([]);

	expect($settings->vaultKeyFile)->toBe(Settings::DEFAULT_KEY_FILE)
		->and($settings->collectorBudget)->toBe(Settings::DEFAULT_BUDGET)
		->and($settings->keepTablesOnUninstall)->toBeTrue();
});

it('drops tables on uninstall only after the box was cleared and saved', function () {
	expect(Settings::fromRow(['cloud_uninstall_keep_tables' => ''])->keepTablesOnUninstall)->toBeFalse()
		->and(Settings::fromRow(['cloud_uninstall_keep_tables' => null])->keepTablesOnUninstall)->toBeFalse()
		->and(Settings::fromRow(['cloud_uninstall_keep_tables' => 'on'])->keepTablesOnUninstall)->toBeTrue();
});

it('bounds the collector budget', function (mixed $stored, int $expected) {
	expect(Settings::fromRow(['cloud_collector_budget' => $stored])->collectorBudget)->toBe($expected);
})->with([
	['120', 120],
	['9', Settings::DEFAULT_BUDGET],
	['-5', Settings::DEFAULT_BUDGET],
	['abc', Settings::DEFAULT_BUDGET],
	['', Settings::DEFAULT_BUDGET],
	['99999', 3600],
]);

it('gives every setting in the form a default that fromRow agrees with', function () {
	$form = Settings::form();

	foreach (Settings::NAMES as $name) {
		expect($form)->toHaveKey($name);
	}

	$defaults = Settings::fromRow([
		'cloud_vault_key_file'        => $form['cloud_vault_key_file']['default'],
		'cloud_collector_budget'      => $form['cloud_collector_budget']['default'],
		'cloud_uninstall_keep_tables' => $form['cloud_uninstall_keep_tables']['default'],
	]);

	expect($defaults)->toEqual(Settings::fromRow([]));
});

it('puts every page in exactly one realm', function () {
	$files = Pages::files();

	expect($files)->toBe(array_values(array_unique($files)));

	foreach (Pages::realms() as $realm) {
		expect($realm['files'])->not->toBe([]);
	}
});

it('lists every page script the plugin ships in a realm', function () {
	$root    = dirname(__DIR__, 2);
	$scripts = array_map('basename', glob($root . '/cloud*.php'));

	expect(Pages::files())->not->toBeEmpty();

	foreach ($scripts as $script) {
		expect(in_array($script, Pages::files(), true))->toBeTrue($script);
	}
});

it('gives every menu page a breadcrumb under the console', function () {
	$nav = Pages::navigation();

	foreach (array_keys(Pages::menu()) as $file) {
		expect($nav[$file . ':']['mapping'])->toBe('index.php:')
			->and($nav[$file . ':']['url'])->toBe($file);
	}
});

it('names every hook function that setup.php defines', function () {
	foreach (Schema::HOOKS as $function) {
		expect(function_exists($function))->toBeTrue($function);
	}
});

it('defines plugin tables with the plugin prefix, a primary key, and no secret columns in the clear', function () {
	foreach (Schema::tables() as $table => $definition) {
		expect($table)->toStartWith('plugin_cloud_')
			->and($definition)->toHaveKey('primary')
			->and($definition['type'])->toBe('InnoDB');

		foreach ($definition['columns'] as $column) {
			expect($column['name'])->not->toMatch('/token|password|secret|private_key/');
		}
	}
});

it('retries a migration when its version could not be saved', function () {
	if (!function_exists('api_plugin_db_table_create')) {
		function api_plugin_db_table_create(string $plugin, string $table, array $definition): void {
			// The previous attempt already created the table.
		}
	}

	$schema = new Schema(false);
	$GLOBALS['__cloud_db_rows'] = [
		'FROM settings'              => [['value' => '2']],
		'information_schema.TABLES'  => [['COUNT(*)' => 1]],
	];
	$GLOBALS['__cloud_db_fail'] = ['REPLACE INTO settings'];
	$GLOBALS['__cloud_log']     = [];

	try {
		expect($schema->migrate(3))->toBeFalse()
			->and(array_column($GLOBALS['__cloud_log'], 'message'))->toContain('ERROR: Could not record schema version 3')
			->and(array_column($GLOBALS['__cloud_log'], 'message'))->not->toContain('NOTE: Schema migrated to version 3');

		$GLOBALS['__cloud_db_fail'] = [];
		$GLOBALS['__cloud_db_exec'] = [];
		expect($schema->migrate(3))->toBeTrue()
			->and(array_column($GLOBALS['__cloud_db_exec'], 'params'))->toContain(['cloud_schema_version', '3'])
			->and(array_column($GLOBALS['__cloud_log'], 'message'))->toContain('NOTE: Schema migrated to version 3');
	} finally {
		$GLOBALS['__cloud_db_fail'] = [];
		$GLOBALS['__cloud_db_rows'] = [];
		$GLOBALS['__cloud_db_exec'] = [];
		$GLOBALS['__cloud_log']     = [];
	}
});

it('detects missing PR hooks on a prior main 9-hook installation and supports schema upgrades', function () {
	$mainHooks = [
		'api_device_new',
		'api_device_save',
		'auth_alternate_realms',
		'config_arrays',
		'config_settings',
		'device_remove',
		'draw_navigation_text',
		'graphs_new_top_links',
		'poller_bottom',
	];

	foreach ($mainHooks as $hook) {
		expect(Schema::HOOKS)->toHaveKey($hook);
	}

	expect(Schema::HOOKS)
		->toHaveKey('doctor_register_debug_info', 'cloud_doctor_register_debug_info')
		->toHaveKey('api_register_resources', 'cloud_api_register_resources')
		->and(count(Schema::HOOKS))->toBe(16);

	$schema = new Schema(false);

	// Prior main installation with only 9 hooks registered must trigger re-registration.
	$GLOBALS['__cloud_db_rows'] = [
		'FROM plugin_hooks'  => [['cnt' => 9]],
		'FROM plugin_realms' => [['cnt' => count(Pages::realms())]],
	];
	expect($schema->hooksRegistered())->toBeFalse();

	// Once all 16 hooks and all realms are registered, hooksRegistered() returns true.
	$GLOBALS['__cloud_db_rows']['FROM plugin_hooks'] = [['cnt' => count(Schema::HOOKS)]];
	expect($schema->hooksRegistered())->toBeTrue();

	// Stored schema version newer than code is rejected without running migrations.
	$GLOBALS['__cloud_db_rows'] = [
		'FROM settings WHERE name = ?' => [['value' => '99']],
	];
	expect($schema->isCurrent())->toBeFalse()
		->and($schema->migrate())->toBeFalse();

	// Current schema version is a clean idempotent no-op.
	$GLOBALS['__cloud_db_rows'] = [
		'FROM settings WHERE name = ?'  => [['value' => (string) Schema::VERSION]],
		'FROM plugin_config WHERE'      => [['version' => '0.1.0-dev']],
	];
	expect($schema->isCurrent())->toBeTrue()
		->and($schema->migrate())->toBeTrue()
		->and($schema->recordedPluginVersion())->toBe('0.1.0-dev');

	// Tracking, untracking, and forgetting version emit prepared statements.
	$GLOBALS['__cloud_db_exec'] = [];
	$GLOBALS['__cloud_db_rows'] = [
		'information_schema.TABLES' => [['cnt' => 1]],
	];
	$schema->trackTables();
	$schema->untrackTables();
	$schema->forgetVersion();
	$schema->recordPluginVersion('0.1.0-dev', 'Thomas Vincent', 'https://example.invalid');

	$sqls = array_column($GLOBALS['__cloud_db_exec'], 'sql');
	expect($sqls)->toContain("DELETE FROM plugin_db_changes WHERE plugin = ? AND method IN ('create', 'addcolumn')")
		->and($sqls)->toContain('DELETE FROM settings WHERE name = ?')
		->and($sqls)->toContain('UPDATE plugin_config SET version = ?, author = ?, webpage = ? WHERE directory = ?');

	$GLOBALS['__cloud_db_rows'] = [];
	$GLOBALS['__cloud_db_exec'] = [];
});
