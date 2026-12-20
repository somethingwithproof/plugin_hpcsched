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
 * Stands in for Cacti's include/auth.php when a page script runs in a child
 * process (tests/unit/realm_gate_test.php). It loads the unit stubs, then
 * answers the request, the realms, and the device permissions from the JSON
 * in HPCSCHED_PAGE_SETUP, and writes what the page did to HPCSCHED_PAGE_LOG
 * when the script exits.
 */

require_once dirname(__DIR__) . '/bootstrap-unit.php';
require_once __DIR__ . '/CactiDeviceStubs.php';

if (!defined('MESSAGE_LEVEL_INFO')) {
	define('MESSAGE_LEVEL_INFO', 1);
}

$hpcsched_page_setup = json_decode((string) getenv('HPCSCHED_PAGE_SETUP'), true, 16, JSON_THROW_ON_ERROR);

$GLOBALS['config']['base_path'] = $hpcsched_page_setup['base_path'];
$GLOBALS['__hpcsched_db_rows']  = $hpcsched_page_setup['rows'];
$GLOBALS['__hpcsched_new_host'] = $hpcsched_page_setup['new_host'];
$GLOBALS['__hpcsched_messages'] = [];
$_SERVER['REQUEST_METHOD']      = 'POST';

// The signed-in, enabled user that Cacti's auth.php leaves behind, which
// hpcsched_page_allowed() checks again before the page acts.
$_SESSION['sess_user_id'] = 1;
$GLOBALS['current_user']  = ['id' => 1, 'enabled' => 'on'];

register_shutdown_function(static function (): void {
	file_put_contents((string) getenv('HPCSCHED_PAGE_LOG'), json_encode([
		'calls'    => $GLOBALS['__hpcsched_cacti_calls'],
		'messages' => $GLOBALS['__hpcsched_messages'],
		'options'  => $GLOBALS['__hpcsched_options'],
		'log'      => array_column($GLOBALS['__hpcsched_log'], 'message'),
	]));
});

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['hpcsched_page_setup']['request'][$name] ?? $default;
}

function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	return $GLOBALS['hpcsched_page_setup']['request'][$name] ?? '';
}

function raise_message($message_id, $message = '', $message_level = MESSAGE_LEVEL_INFO) {
	$GLOBALS['__hpcsched_messages'][] = ['id' => $message_id, 'text' => $message, 'level' => $message_level];
}

function api_plugin_is_enabled($plugin) {
	return $plugin === 'hpcsched';
}

function api_user_realm_auth($filename = '') {
	return in_array($filename, $GLOBALS['hpcsched_page_setup']['realms'], true);
}

// The health page is in the HPC Scheduler Admin realm with the clusters
// page (Pages::ADMIN), so holding either file grants both.
function api_plugin_user_realm_auth($filename = '') {
	return api_user_realm_auth(in_array($filename, \Somethingwithproof\Hpcsched\Pages::ADMIN, true) ? \Somethingwithproof\Hpcsched\Pages::ADMIN[0] : $filename);
}

function get_current_page($basename = true) {
	return basename((string) $_SERVER['SCRIPT_NAME']);
}

function is_device_allowed($device_id, $user_id = 0) {
	return in_array((int) $device_id, $GLOBALS['hpcsched_page_setup']['devices'], true);
}

function top_header() {
}

function bottom_footer() {
}
