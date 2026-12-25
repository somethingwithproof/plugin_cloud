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

/*
 * Unit test bootstrap. Stubs the few Cacti helpers the plugin calls, so the
 * suite needs no database or Cacti checkout. Each stub records its calls in
 * $GLOBALS for tests to read.
 */

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_NONE', 1);
	define('POLLER_VERBOSITY_LOW', 2);
	define('POLLER_VERBOSITY_MEDIUM', 3);
	define('POLLER_VERBOSITY_HIGH', 4);
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 3);
}

$GLOBALS['__cloud_log'] = [];

if (!function_exists('__')) {
	// Core's __() (include/global_languages.php) passes every argument to
	// sprintf(), the trailing text domain included, when the text has a
	// placeholder. A placeholder therefore takes the domain unless the caller
	// supplied values before it: __('%d s', $n, 'cloud'), never
	// sprintf(__('%d s', 'cloud'), $n).
	function __() {
		$args = func_get_args();

		if (count($args) === 1 || preg_match('/%(%|c|[-0-9.]*[bdeEfFgGhHosuxX])/', $args[0]) !== 1) {
			return $args[0];
		}

		return call_user_func_array('sprintf', $args);
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
		$GLOBALS['__cloud_log'][] = ['message' => $string, 'environ' => $environ, 'level' => $level];

		return true;
	}
}

$GLOBALS['__cloud_options'] = [];

if (!function_exists('read_config_option')) {
	function read_config_option($config_name, $force = false) {
		return $GLOBALS['__cloud_options'][$config_name] ?? '';
	}
}

// Repositories in unit tests talk to these stubs. A test reads the
// statements from $GLOBALS['__cloud_db_exec'] and queues query results in
// $GLOBALS['__cloud_db_rows'] (keyed by a substring of the SQL; a closure
// there answers each query, so answers can change between calls). A
// statement containing a substring listed in $GLOBALS['__cloud_db_fail']
// fails, as core's wrapper reports an SQL error, by returning false.
$GLOBALS['__cloud_db_exec'] = [];
$GLOBALS['__cloud_db_rows'] = [];
$GLOBALS['__cloud_db_fail'] = [];

/**
 * The stub rows for the first needle the SQL contains. A Closure entry
 * answers from the bound parameters.
 *
 * @param list<mixed> $params
 */
function cloud_test_rows(string $sql, array $params = []): mixed {
	foreach ($GLOBALS['__cloud_db_rows'] as $needle => $rows) {
		if (str_contains($sql, $needle)) {
			return $rows instanceof Closure ? $rows($sql, $params) : $rows;
		}
	}

	return [];
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false, $log_function = null) {
		$GLOBALS['__cloud_db_log'] = $log;

		// The savepoint that marks a transaction is not one of its statements.
		if ($sql === 'SAVEPOINT plugin_cloud_tx') {
			return true;
		}

		if ($sql === 'RELEASE SAVEPOINT plugin_cloud_tx') {
			return $GLOBALS['__cloud_in_tx'] === [] || (bool) array_shift($GLOBALS['__cloud_in_tx']);
		}

		$GLOBALS['__cloud_db_exec'][] = ['sql' => $sql, 'params' => $params, 'log' => $log];

		foreach ($GLOBALS['__cloud_db_fail'] as $needle) {
			if (str_contains($sql, $needle)) {
				return false;
			}
		}

		return true;
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false, $log_function = null) {
		return cloud_test_rows($sql, $params);
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false, $log_function = null) {
		$rows = cloud_test_rows($sql);

		return is_array($rows) && isset($rows[0]) ? $rows[0] : [];
	}
}

// Transactions are recorded as BEGIN, COMMIT, and ROLLBACK statements.
// The transaction's savepoint answers from $GLOBALS['__cloud_in_tx'] in order, then 1,
// so a test can play InnoDB ending a transaction on a deadlock.
$GLOBALS['__cloud_in_tx'] = [];

if (!function_exists('db_check_reconnect')) {
	function db_check_reconnect($db_conn = false, $log = true) {
		return true;
	}
}

if (!function_exists('db_error')) {
	function db_error() {
		return 'DB Exec Failed!, Error 1213: Deadlock found';
	}
}

if (!function_exists('db_begin_transaction')) {
	function db_begin_transaction($db_conn = false) {
		$GLOBALS['__cloud_db_exec'][] = ['sql' => 'BEGIN', 'params' => []];

		return true;
	}

	function db_commit_transaction($db_conn = false) {
		$GLOBALS['__cloud_db_exec'][] = ['sql' => 'COMMIT', 'params' => []];

		return true;
	}

	function db_rollback_transaction($db_conn = false) {
		$GLOBALS['__cloud_db_exec'][] = ['sql' => 'ROLLBACK', 'params' => []];

		return true;
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared(
		$sql,
		$params = [],
		$col_name = '',
		$log = true,
		$db_conn = false,
		$log_function = null
	) {
		$rows = cloud_test_rows($sql);

		return is_array($rows) && isset($rows[0]) ? reset($rows[0]) : 0;
	}
}

if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id($db_conn = false) {
		return 1;
	}
}

$GLOBALS['config'] = [
	'base_path'    => '/var/www/cacti',
	'library_path' => '/var/www/cacti/lib',
	'poller_id'    => 1,
	'is_web'       => false,
];

require_once dirname(__DIR__) . '/setup.php';
require_once dirname(__DIR__) . '/include/autoload.php';

// Cacti's page helpers, enough to render a box into a string.
if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
	}
}

if (!function_exists('html_start_box')) {
	function html_start_box($title, $width, $div, $cell_padding, $align, $add_text) {
		print '<table><tr><th>' . html_escape($title) . '</th></tr>';
	}
}

if (!function_exists('html_end_box')) {
	function html_end_box($trailing_br = true) {
		print '</table>';
	}
}
