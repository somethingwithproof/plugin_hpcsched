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
 * Cacti's device API functions that DeviceProvisioner calls, with core's
 * signatures. Each records its call in $GLOBALS['__hpcsched_cacti_calls'];
 * api_device_save() answers $GLOBALS['__hpcsched_new_host'].
 */

if (!defined('AVAIL_NONE')) {
	define('AVAIL_NONE', 0);
}

if (!defined('DATA_QUERY_AUTOINDEX_INDEX_NUM_CHANGE')) {
	define('DATA_QUERY_AUTOINDEX_INDEX_NUM_CHANGE', 2);
}

$GLOBALS['__hpcsched_cacti_calls'] = [];
$GLOBALS['__hpcsched_new_host']    = 0;

if (!function_exists('api_device_save')) {
	function api_device_save($id, $device_template_id, $description, $hostname, $snmp_community, $snmp_version,
		$snmp_username, $snmp_password, $snmp_port, $snmp_timeout, $disabled,
		$availability_method, $ping_method, $ping_port, $ping_timeout, $ping_retries,
		$notes, $snmp_auth_protocol, $snmp_priv_passphrase, $snmp_priv_protocol, $snmp_context, $snmp_engine_id,
		$max_oids = 5, $device_threads = 1, $poller_id = 1, $site_id = 1, $external_id = '', $location = '', $bulk_walk_size = -1) {
		$GLOBALS['__hpcsched_cacti_calls'][] = ['api_device_save', $description];

		return $GLOBALS['__hpcsched_new_host'];
	}

	function api_device_remove($device_id) {
		$GLOBALS['__hpcsched_cacti_calls'][] = ['api_device_remove', (int) $device_id];
	}

	function api_device_dq_add($device_id, $data_query_id, $reindex_method) {
		$GLOBALS['__hpcsched_cacti_calls'][] = ['api_device_dq_add', (int) $device_id];
	}

	function push_out_host($host_id, $local_data_id = 0, $data_template_id = 0) {
		$GLOBALS['__hpcsched_cacti_calls'][] = ['push_out_host', (int) $host_id];
	}
}

if (!function_exists('run_data_query')) {
	// Records every argument, so a test sees whether the automation or force
	// flags were passed.
	function run_data_query($host_id, $snmp_query_id, $automation = false, $force = false) {
		$GLOBALS['__hpcsched_cacti_calls'][] = ['run_data_query', func_get_args()];

		return true;
	}
}
