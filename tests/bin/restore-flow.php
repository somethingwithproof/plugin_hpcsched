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
 * Backup, restore, and a full table (issue #49, REQ-FAIL-001 to REQ-FAIL-004).
 * Driven by tests/bin/restore-replay.sh:
 *
 *   setup      collect the 25.11 fixtures and create the cluster's device
 *   snapshot   record the objects, values, and RRD files
 *   drift      remove the device and the cluster, which the restore must undo
 *   verify     everything is back, and the reader resumes
 *   resumed    the next poll wrote into the restored RRD files
 *   full       a run that cannot store its rows fails and keeps the old ones
 *   recovered  the next run stores the new ones, with no cleanup
 *
 * State that must survive the restore is kept in HPCSCHED_RESTORE_DIR, not in
 * the database. Nothing contacts a cluster. Must parse on PHP 8.0.
 */

chdir(dirname(__DIR__, 4));

require('./include/cli_check.php');

$dir  = (string) getenv('HPCSCHED_RESTORE_DIR');
$step = isset($argv[1]) ? $argv[1] : '';

if (getenv('HPCSCHED_TEST_DATABASE') !== 'disposable' || !is_dir($dir) || !in_array($step, array('setup', 'snapshot', 'drift', 'verify', 'resumed', 'full', 'recovered'), true)) {
	fwrite(STDERR, "Set HPCSCHED_TEST_DATABASE=disposable and HPCSCHED_RESTORE_DIR, and pass a step\n");
	exit(2);
}

include_once($config['base_path'] . '/plugins/hpcsched/setup.php');

foreach (array('api_automation_tools', 'api_data_source', 'api_graph', 'api_tree', 'api_device', 'data_query', 'template', 'utility', 'poller', 'rrd') as $lib) {
	include_once($config['base_path'] . '/lib/' . $lib . '.php');
}

if (!hpcsched_boot()) {
	fwrite(STDERR, "The plugin did not boot\n");
	exit(1);
}

$failures = 0;

function restore_expect($ok, $message) {
	global $failures;

	print ($ok ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
	$failures += $ok ? 0 : 1;
}

function restore_state(array $add = array()) {
	global $dir;

	$file  = $dir . '/state.json';
	$state = is_file($file) ? json_decode((string) file_get_contents($file), true) : array();
	$state = array_merge($state, $add);
	file_put_contents($file, json_encode($state));

	return $state;
}

/** Runs the reader entry point; returns the run's outcome and the time its jobs were observed. */
function restore_collect($cluster) {
	global $config;

	// The observation time has a resolution of one second.
	sleep(2);
	exec(escapeshellarg(PHP_BINARY) . ' -q ' . escapeshellarg($config['base_path'] . '/plugins/hpcsched/poller_hpcsched.php') . ' --cluster=' . $cluster . ' --force 2>&1');

	return array(
		db_fetch_cell_prepared('SELECT outcome FROM plugin_hpcsched_run WHERE cluster_id = ?', array($cluster)),
		(int) db_fetch_cell_prepared("SELECT observed_at FROM plugin_hpcsched_section WHERE cluster_id = ? AND section = 'jobs'", array($cluster)),
	);
}

/** The answer for pending jobs, from a new process: one process reuses rows for up to 30 seconds. */
function restore_pending($host) {
	global $config;

	$answer = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -q ' . escapeshellarg($config['base_path'] . '/plugins/hpcsched/scripts/ss_hpcsched_cluster.php') . ' ' . (int) $host);

	return preg_match('/(?:^|\s)pending:(\S+)/', $answer, $m) === 1 ? $m[1] : '';
}

/** What a backup must bring back: the cluster, its device's objects by id, and the RRD file names. */
function restore_inventory($cluster, $host) {
	$sources = db_fetch_assoc_prepared('SELECT id, data_template_id, snmp_index FROM data_local WHERE host_id = ? ORDER BY id', array($host));

	return array(
		'cluster'     => db_fetch_row_prepared('SELECT id, name, host_id, transport, slurm_conf FROM plugin_hpcsched_cluster WHERE id = ?', array($cluster)),
		'job_counts'  => db_fetch_assoc_prepared('SELECT partition_name, kind, name, jobs FROM plugin_hpcsched_job_count WHERE cluster_id = ? ORDER BY partition_name, kind, name', array($cluster)),
		'nodes'       => db_fetch_assoc_prepared('SELECT name, state FROM plugin_hpcsched_node WHERE cluster_id = ? ORDER BY name', array($cluster)),
		'graphs'      => db_fetch_assoc_prepared('SELECT id, graph_template_id FROM graph_local WHERE host_id = ? ORDER BY id', array($host)),
		'sources'     => $sources,
		'poller_item' => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_item WHERE host_id = ?', array($host)),
		'rrd_files'   => array_map(function ($row) { return basename(get_data_source_path((int) $row['id'], true)); }, $sources),
	);
}

/** The content hash of each RRD file of the device; the poller recreates a missing file, so names prove nothing. */
function restore_rrd_hashes($host) {
	$hashes = array();

	foreach (db_fetch_assoc_prepared('SELECT id FROM data_local WHERE host_id = ? ORDER BY id', array($host)) as $row) {
		$path = get_data_source_path((int) $row['id'], true);
		$hashes[basename($path)] = is_file($path) ? hash_file('sha256', $path) : '';
	}

	return $hashes;
}

/** RRD files of the device that hold an update made at or after $since. */
function restore_written($host, $since) {
	$written = 0;

	foreach (db_fetch_assoc_prepared('SELECT id FROM data_local WHERE host_id = ?', array($host)) as $row) {
		$path = get_data_source_path((int) $row['id'], true);
		$out  = is_file($path) ? (string) shell_exec(escapeshellarg(read_config_option('path_rrdtool')) . ' lastupdate ' . escapeshellarg($path) . ' 2>&1') : '';
		$written += preg_match('/^(\d+):/m', $out, $m) === 1 && (int) $m[1] >= $since ? 1 : 0;
	}

	return $written;
}

$state   = restore_state();
$cluster = isset($state['cluster']) ? (int) $state['cluster'] : 0;
$host    = isset($state['host']) ? (int) $state['host'] : 0;

switch ($step) {
	case 'setup':
		foreach (glob($config['base_path'] . '/plugins/hpcsched/tests/fixtures/slurm/25.11/*.json') as $file) {
			copy($file, $dir . '/' . basename($file));
		}

		file_put_contents($dir . '/slurm.conf', "ok\n$dir\n");

		foreach (array('squeue', 'scontrol', 'sshare', 'prlimit') as $command) {
			db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', array('hpcsched_' . $command, $config['base_path'] . '/plugins/hpcsched/tests/fixtures/bin/' . $command));
		}

		// The Cacti poll also starts the reader for every enabled cluster;
		// earlier checks may have left some with nothing to reach.
		db_execute("UPDATE plugin_hpcsched_cluster SET admin_state = 'disabled'");
		db_execute_prepared("INSERT INTO plugin_hpcsched_cluster (name, poller_id, admin_state, transport, collect_interval, slurm_conf) VALUES ('restore', 1, 'enabled', 'commands', 300, ?)", array($dir . '/slurm.conf'));
		$cluster = (int) db_fetch_insert_id();

		list($outcome) = restore_collect($cluster);
		$clusters = new \Somethingwithproof\Hpcsched\ClusterRepository(false, new \Somethingwithproof\Hpcsched\SystemClock());
		$host     = hpcsched_provisioner()->create($clusters->get($cluster), true, new \Somethingwithproof\Hpcsched\DeviceAccess(function (int $host_id): bool { return true; }));
		restore_state(array('cluster' => $cluster, 'host' => $host, 'started' => time()));
		restore_expect($outcome === 'completed' && $host > 0, 'a collected cluster with a device exists before the backup');

		break;
	case 'snapshot':
		$inventory = restore_inventory($cluster, $host);
		restore_expect(count($inventory['graphs']) === 16 && restore_written($host, (int) $state['started']) === 16, 'the poll before the backup wrote all 16 RRD files');
		restore_expect(restore_pending($host) === '63', 'the device answers 63 pending jobs before the backup');
		restore_state(array('inventory' => $inventory, 'rrd_hashes' => restore_rrd_hashes($host)));

		break;
	case 'drift':
		api_device_remove($host);

		foreach (array('job_count', 'node', 'section', 'run') as $table) {
			db_execute_prepared("DELETE FROM plugin_hpcsched_$table WHERE cluster_id = ?", array($cluster));
		}

		db_execute_prepared('DELETE FROM plugin_hpcsched_cluster WHERE id = ?', array($cluster));
		$left = restore_inventory($cluster, $host);
		restore_expect(empty($left['cluster']) && $left['graphs'] === array() && $left['job_counts'] === array(), 'after the backup the cluster and its device were removed');

		break;
	case 'verify':
		$inventory = restore_inventory($cluster, $host);

		foreach ($state['inventory'] as $name => $expected) {
			restore_expect($inventory[$name] === $expected, "the restore brought back $name exactly");
		}

		restore_expect(count($state['rrd_hashes']) > 0 && restore_rrd_hashes($host) === $state['rrd_hashes'], 'the restore brought back the content of every RRD file');

		restore_expect((new \Somethingwithproof\Hpcsched\Schema(false))->isCurrent(), 'the restored plugin schema is current');
		restore_expect(restore_pending($host) === '63', 'the restored device answers 63 pending jobs');

		$before = (int) db_fetch_cell_prepared("SELECT observed_at FROM plugin_hpcsched_section WHERE cluster_id = ? AND section = 'jobs'", array($cluster));
		list($outcome, $observed) = restore_collect($cluster);
		restore_expect($outcome === 'completed' && $before > 0 && $observed > $before, 'the reader resumed on the restored cluster');
		restore_state(array('restored' => time()));

		break;
	case 'resumed':
		restore_expect(restore_inventory($cluster, $host) === $state['inventory'], 'the poll after the restore added and removed no object');
		restore_expect(restore_written($host, (int) $state['restored']) === 16, 'the poll after the restore wrote into all 16 restored RRD files');

		break;
	case 'full':
		// The shell script has made the job table refuse rows, as a full
		// table or disk does. One more job is queued, so a stored run shows.
		$jobs    = json_decode((string) file_get_contents($dir . '/jobs.json'), true);
		$pending = array_values(array_filter($jobs['jobs'], function ($job) { return $job['job_state'] === array('PENDING'); }));
		$jobs['jobs'][] = array_merge($pending[0], array('job_id' => 9001));
		file_put_contents($dir . '/jobs.json', json_encode($jobs));

		$observed = (int) db_fetch_cell_prepared("SELECT observed_at FROM plugin_hpcsched_section WHERE cluster_id = ? AND section = 'jobs'", array($cluster));
		$run      = restore_collect($cluster);
		restore_expect($run === array('failed', $observed), 'a run that cannot store its rows is recorded as failed and does not count as fresh data');
		restore_expect(restore_inventory($cluster, $host) === $state['inventory'] && restore_pending($host) === '63', 'the rows of the last good run are all still there');

		db_execute_prepared("UPDATE plugin_hpcsched_section SET observed_at = observed_at - 86400 WHERE cluster_id = ?", array($cluster));
		restore_expect(restore_pending($host) === 'U', 'once those rows are old the device answers unknown, not zero');

		break;
	case 'recovered':
		list($outcome) = restore_collect($cluster);
		restore_expect($outcome === 'completed' && restore_pending($host) === '64', 'the next run stores the new job count with no cleanup');

		api_device_remove($host);
		db_execute_prepared('DELETE FROM plugin_hpcsched_cluster WHERE id = ?', array($cluster));

		break;
}

exit($failures > 0 ? 1 : 0);
