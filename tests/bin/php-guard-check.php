<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_hpcsched, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_hpcsched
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

// Test code: refuse to run from a web request.
PHP_SAPI === 'cli' || exit(1);

/*
 * Proves the PHP 8.2 guard against a real Cacti install, on whatever PHP runs
 * this script. Run from the Cacti root as the poller user:
 *
 *   php plugins/hpcsched/tests/bin/php-guard-check.php
 *
 * Below 8.2 it expects install and enable to be refused with a message, no
 * tables, hooks, or realms, no plugin class loaded, and every hook shim to
 * return quietly even when hooks were registered by an earlier, supported
 * PHP. On 8.2 and later it expects install and enable to succeed.
 *
 * This file must itself parse on PHP 8.0. Exits non-zero on any failure.
 */

chdir(dirname(__DIR__, 4));

require('./include/cli_check.php');
require_once($config['base_path'] . '/lib/plugins.php');
require_once($config['base_path'] . '/lib/poller.php');

$failures = 0;

function guard_expect($condition, $message) {
	global $failures;

	print ($condition ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;

	if (!$condition) {
		$failures++;
	}
}

function guard_state() {
	return array(
		'status' => db_fetch_cell("SELECT status FROM plugin_config WHERE directory = 'hpcsched'"),
		'hooks'  => (int) db_fetch_cell("SELECT COUNT(*) FROM plugin_hooks WHERE name = 'hpcsched'"),
		'realms' => (int) db_fetch_cell("SELECT COUNT(*) FROM plugin_realms WHERE plugin = 'hpcsched'"),
		'tables' => array_column(db_fetch_assoc("SELECT TABLE_NAME AS plugin_table FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'plugin\\_hpcsched\\_%' ORDER BY BINARY TABLE_NAME"), 'plugin_table'),
	);
}

/*
 * Every hook callback setup.php defines, called as Cacti would. Listed by
 * name so that this file needs no plugin class to enumerate them.
 */
function guard_call_shims() {
	$nav = array('index.php:' => array('title' => 'Console'));

	foreach (array('hpcsched_config_arrays', 'hpcsched_config_settings', 'hpcsched_poller_bottom', 'hpcsched_replicate_out', 'hpcsched_doctor_register_checks', 'hpcsched_doctor_register_debug_info', 'hpcsched_api_register_resources', 'hpcsched_casc_register_providers') as $function) {
		if (function_exists($function)) {
			$function(array());
		}
	}

	if (function_exists('hpcsched_draw_navigation_text')) {
		guard_expect(hpcsched_draw_navigation_text($nav) === $nav, 'draw_navigation_text returns the navigation unchanged');
	}

	$device = array('id' => 12, 'hostname' => 'node.invalid', 'description' => 'Compute');
	foreach (array('hpcsched_api_device_save', 'hpcsched_api_device_new') as $function) {
		if (function_exists($function)) {
			guard_expect($function($device) === $device, $function . ' returns the device unchanged');
		}
	}

	// Core's own dispatch, as every page load does.
	api_plugin_hook('config_arrays');
	api_plugin_hook('config_settings');
	api_plugin_hook('poller_bottom');
	// Core's own entries (plugins.php) are added by the dispatch; none of ours may be.
	$dispatched = api_plugin_hook_function('draw_navigation_text', $nav);
	guard_expect(is_array($dispatched) && preg_grep('/^hpcsched/', array_keys($dispatched)) === array(), 'core dispatch of draw_navigation_text adds no hpcsched entry');
}

$supported   = version_compare(PHP_VERSION, '8.2.0', '>=');
$preexisting = guard_state();

print 'PHP ' . PHP_VERSION . ', Cacti ' . CACTI_VERSION . ', status ' . var_export($preexisting['status'], true) . ', hooks already registered: ' . $preexisting['hooks'] . PHP_EOL;

if (!$supported && ($preexisting['status'] == 1 || $preexisting['hooks'] > 0)) {
	// Enabled under a supported PHP, then PHP was downgraded. Cacti
	// still calls the shims; each must return before loading any class.
	include_once($config['base_path'] . '/plugins/hpcsched/setup.php');

	guard_call_shims();
	guard_expect(plugin_hpcsched_check_config() === false, 'check_config refuses');
	guard_expect(!class_exists('Somethingwithproof\\Hpcsched\\Log', false), 'no plugin class was loaded');
	guard_expect(guard_state()['tables'] === $preexisting['tables'], 'plugin tables were not touched');
} else {
	ob_start();
	api_plugin_install('hpcsched');
	api_plugin_enable('hpcsched');
	ob_end_clean();

	$state = guard_state();

	if ($supported) {
		guard_expect($state['status'] == 1, 'install and enable succeed (status ' . $state['status'] . ')');
		$expected = array_keys(\Somethingwithproof\Hpcsched\Schema::tables());
		sort($expected);
		guard_expect($state['tables'] === $expected, 'installed tables match the schema (' . implode(', ', $state['tables']) . ')');
		$hooks = array_column(db_fetch_assoc("SELECT hook, `function` FROM plugin_hooks WHERE name = 'hpcsched'"), 'function', 'hook');
		$expectedHooks = \Somethingwithproof\Hpcsched\Schema::HOOKS;
		ksort($hooks);
		ksort($expectedHooks);
		guard_expect($hooks === $expectedHooks && $state['hooks'] === count($expectedHooks), 'each hook has the expected callback exactly once');
		guard_expect($state['realms'] === 3, 'three realms are registered');
	} else {
		guard_expect($state['status'] == 2, 'plugin is left as needing configuration, not enabled (status ' . $state['status'] . ')');
		guard_expect($state['tables'] === array() && $state['hooks'] === 0 && $state['realms'] === 0, 'no tables, hooks, or realms were created');
		guard_expect(!class_exists('Somethingwithproof\\Hpcsched\\Log', false), 'no plugin class was loaded');

		$logged = (int) shell_exec('grep -c ' . escapeshellarg('HPCSCHED ERROR: The HPC Scheduler plugin requires PHP 8.2.0 or later') . ' ' . escapeshellarg(cacti_log_file()));
		guard_expect($logged > 0, 'the refusal naming PHP 8.2.0 was logged');

		guard_call_shims();
	}
}

exit($failures > 0 ? 1 : 0);
