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
 * Drive the plugin lifecycle through Cacti's own plugin API in a fresh PHP
 * process, the way plugins.php and cli/plugin_manage.php do, and print the
 * resulting state as JSON. Used by tests/integration. Disposable databases
 * only.
 *
 *   php plugins/hpcsched/tests/bin/lifecycle.php <action> [argument]
 */

chdir(dirname(__DIR__, 4));

require('./include/cli_check.php');
require_once($config['base_path'] . '/lib/plugins.php');
require_once($config['base_path'] . '/lib/poller.php');

if (getenv('HPCSCHED_TEST_DATABASE') !== 'disposable') {
	fwrite(STDERR, "Set HPCSCHED_TEST_DATABASE=disposable\n");
	exit(2);
}

$action   = isset($argv[1]) ? $argv[1] : 'state';
$argument = isset($argv[2]) ? $argv[2] : '';
$result   = null;

ob_start();

// Connection-local fixtures, even if Maint is installed.
if ($action === 'maint_audit' || $action === 'delayed_device_rename') {
	db_execute('CREATE TEMPORARY TABLE plugin_maint_schedules (id int AUTO_INCREMENT PRIMARY KEY, enabled varchar(3),
		name varchar(128), mtype int, stime int, etime int, minterval int) ENGINE=InnoDB');
	db_execute('CREATE TEMPORARY TABLE plugin_maint_hosts (type int, host int, schedule int) ENGINE=InnoDB');
}

switch ($action) {
	case 'reset':
		api_plugin_uninstall('hpcsched');

		foreach (db_fetch_assoc("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'plugin\\_hpcsched\\_%'") as $row) {
			db_execute('DROP TABLE `' . $row['t'] . '`');
		}

		db_execute("DELETE FROM settings WHERE name LIKE 'hpcsched\\_%'");
		db_execute("DELETE FROM plugin_db_changes WHERE plugin = 'hpcsched'");

		break;
	case 'install':
		api_plugin_install('hpcsched');

		break;
	case 'enable':
		api_plugin_enable('hpcsched');

		break;
	case 'disable':
		api_plugin_disable('hpcsched');

		break;
	case 'uninstall':
		api_plugin_uninstall('hpcsched');

		break;
	case 'upgrade':
		include_once($config['base_path'] . '/plugins/hpcsched/setup.php');
		$result = plugin_hpcsched_upgrade();

		break;
	case 'migrate_through':
		// Stop after the given migration, as an upgrade killed part way would.
		include_once($config['base_path'] . '/plugins/hpcsched/setup.php');
		hpcsched_boot();
		$result = (new \Somethingwithproof\Hpcsched\Schema(false))->migrate((int) $argument);

		break;
	case 'set_version':
		db_execute_prepared("UPDATE plugin_config SET version = ? WHERE directory = 'hpcsched'", array($argument));

		break;
	case 'set_schema':
		db_execute_prepared("REPLACE INTO settings (name, value) VALUES ('hpcsched_schema_version', ?)", array($argument));

		break;
	case 'set_setting':
		list($name, $value) = explode('=', $argument, 2);
		db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', array($name, $value));

		break;
	case 'drop_registrations':
		// What a failed hook registration on an earlier request leaves.
		db_execute("DELETE FROM plugin_hooks WHERE name = 'hpcsched'");
		db_execute("DELETE FROM plugin_realms WHERE plugin = 'hpcsched'");

		break;
	case 'drop_table':
		db_execute('DROP TABLE IF EXISTS `' . preg_replace('/[^a-z_]/', '', $argument) . '`');

		break;
	case 'make_schema_1':
		// What a schema 1 install has: no device column, no node count
		// table, and no phase 2 node-map/maint-link tables.
		db_execute('ALTER TABLE plugin_hpcsched_cluster DROP KEY host_id, DROP COLUMN host_id');
		db_execute('DROP TABLE IF EXISTS plugin_hpcsched_node_count');
		db_execute("DELETE FROM plugin_db_changes WHERE plugin = 'hpcsched' AND `table` = 'plugin_hpcsched_node_count'");
		// Fall through to remove the later tables too.
	case 'make_schema_2':
		db_execute('DROP TABLE IF EXISTS plugin_hpcsched_node_map');
		db_execute('DROP TABLE IF EXISTS plugin_hpcsched_maint_link');
		db_execute("DELETE FROM plugin_db_changes WHERE plugin = 'hpcsched' AND `table` IN ('plugin_hpcsched_node_map', 'plugin_hpcsched_maint_link')");
		// Fall through.
	case 'make_schema_3':
		db_execute('DROP TABLE IF EXISTS plugin_hpcsched_maint_audit');
		db_execute("DELETE FROM plugin_db_changes WHERE plugin = 'hpcsched' AND `table` = 'plugin_hpcsched_maint_audit'");

		break;
	case 'maint_audit':
		include_once($config['base_path'] . '/plugins/hpcsched/setup.php');
		hpcsched_boot();
		$clock = new \Somethingwithproof\Hpcsched\FixedClock(1800000000);
		$repo  = new \Somethingwithproof\Hpcsched\MaintRepository(false, $clock);
		$id    = (int) db_fetch_cell("SELECT id FROM plugin_hpcsched_cluster WHERE name = 'seed'");
		$create = new \Somethingwithproof\Hpcsched\MaintAction('create', $id, 'n01', 11, 'drain', 'slurm:drain', 1800000000, 1800000600);
		$sid = $repo->createSchedule($create, "hpcsched:$id:n01 (drain)");
		$clock->advance(60);
		$change = new \Somethingwithproof\Hpcsched\MaintAction('update', $id, 'n01', 12, 'reservation', 'repair', 1800000000, 1800001200, $sid);
		$result = array('updated' => $repo->updateSchedule($change), 'replayed' => $repo->updateSchedule($change));
		$clock->advance(60);
		$remove = new \Somethingwithproof\Hpcsched\MaintAction('remove', $id, 'n01', 12, 'reservation', 'repair', 1800000000, 1800001200, $sid);
		// Shadow the audit table to simulate an unavailable migration.
		db_execute('CREATE TEMPORARY TABLE plugin_hpcsched_maint_audit (id int) ENGINE=InnoDB');
		$result['failed'] = !$repo->removeSchedule($remove);
		db_execute('DROP TEMPORARY TABLE plugin_hpcsched_maint_audit');
		$result['intact'] = (int) db_fetch_cell('SELECT COUNT(*) FROM plugin_maint_schedules s
			INNER JOIN plugin_maint_hosts h ON h.schedule = s.id
			INNER JOIN plugin_hpcsched_maint_link l ON l.schedule_id = s.id AND l.host_id = h.host
			WHERE h.host = 12 AND s.etime = 1800001200');
		$result['removed'] = $repo->removeSchedule($remove);
		$result['events'] = db_fetch_assoc('SELECT operation, recorded_at, cluster_id, node_name, host_id, schedule_id,
			reason_kind, source_ref, start_time, end_time FROM plugin_hpcsched_maint_audit ORDER BY id');

		break;
	case 'seed':
		// A cluster row, so table drops and keeps are visible.
		db_execute("INSERT INTO plugin_hpcsched_cluster (name, poller_id, admin_state, transport, collect_interval) VALUES ('seed', 1, 'enabled', 'commands', 60)");

		break;
	case 'upgrade_device_mappings':
	case 'delayed_device_rename':
	case 'rename_node_devices':
	case 'remove_node_devices':
		require_once($config['base_path'] . '/lib/api_data_source.php');
		require_once($config['base_path'] . '/lib/api_graph.php');
		require_once($config['base_path'] . '/lib/api_device.php');
		include_once($config['base_path'] . '/plugins/hpcsched/setup.php');
		hpcsched_boot();
		$clock = new \Somethingwithproof\Hpcsched\FixedClock(1800000000);
		$maps = new \Somethingwithproof\Hpcsched\NodeMapRepository(false, $clock);
		$id   = (int) db_fetch_cell("SELECT id FROM plugin_hpcsched_cluster WHERE name = 'seed'");
		if ($id <= 0) {
			throw new RuntimeException('Missing fixture cluster');
		}

		$hosts = array();
		try {
			foreach (array('n01', 'n02', 'n03', 'n04') as $name) {
				$descriptionMatch = $action !== 'remove_node_devices' && $name === 'n03';
				$hostname = $descriptionMatch ? 'server.invalid' : $name;
				if (!db_execute_prepared('INSERT INTO host (hostname, description, poller_id) VALUES (?, ?, 1)', array($hostname, $name))) {
					throw new RuntimeException('Could not create fixture device');
				}

				$host = (int) db_fetch_insert_id();
				if ($host <= 0) {
					throw new RuntimeException('Missing fixture device ID');
				}
				$hosts[$name] = $host;
				$match = new \Somethingwithproof\Hpcsched\NodeMatch($name, \Somethingwithproof\Hpcsched\NodeMatchState::Confirmed, $host, $descriptionMatch ? 3 : 1);
				if (!$maps->saveMapping($id, $match, $descriptionMatch ? 'manual' : 'cli')) {
					throw new RuntimeException('Could not save fixture mapping');
				}
			}

			$result = array('before' => $maps->mappings($id));

			if ($action === 'upgrade_device_mappings') {
				if (!db_execute('ALTER TABLE plugin_hpcsched_node_map DROP COLUMN device_identity')) {
					throw new RuntimeException('Cannot restore the schema 4 mapping table');
				}
				// A description match can point to a Cacti device without a hostname.
				db_execute_prepared('UPDATE host SET hostname = NULL WHERE id = ?', array($hosts['n03']));
				$result['unnamed'] = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM host WHERE id = ? AND hostname IS NULL', array($hosts['n03']));
				db_execute("REPLACE INTO settings (name, value) VALUES ('hpcsched_schema_version', '4')");
				$result['from'] = (int) db_fetch_cell("SELECT value FROM settings WHERE name = 'hpcsched_schema_version'");
				$result['upgraded'] = plugin_hpcsched_upgrade();
				$result['identities'] = (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_hpcsched_node_map
					WHERE cluster_id = ? AND match_state = 'confirmed' AND CHAR_LENGTH(device_identity) = 64", array($id));
				$result['after'] = $maps->mappings($id);

				// Simulate a lost version write, then a device edit before retry.
				// Rebinding the row would silently confirm the replacement.
				db_execute("REPLACE INTO settings (name, value) VALUES ('hpcsched_schema_version', '4')");
				db_execute_prepared("UPDATE host SET hostname = 'replacement.invalid' WHERE id = ?", array($hosts['n02']));
				$result['retry'] = plugin_hpcsched_upgrade();
				$result['repeated'] = $maps->mappings($id);

				break;
			}

			if ($action === 'delayed_device_rename') {
				$maint = new \Somethingwithproof\Hpcsched\MaintRepository(false, $clock);
				$sync = new \Somethingwithproof\Hpcsched\MaintSynchronizer(
					new \Somethingwithproof\Hpcsched\ClusterRepository(false, $clock),
					$maps, $maint, new \Somethingwithproof\Hpcsched\NodeMatcher(), $clock, pollerInterval: 60
				);
				$host = $hosts['n01'];
				db_execute_prepared("INSERT INTO plugin_hpcsched_node (cluster_id, name, state, raw_state)
					VALUES (?, 'n01', 'drained', 'IDLE+DRAIN')", array($id));
				db_execute_prepared("INSERT INTO plugin_hpcsched_section (cluster_id, section, state, records, observed_at, ingested_at, collect_interval)
					VALUES (?, 'nodes', 'completed', 1, 1800000000, 1800000000, 60)", array($id));
				$create = new \Somethingwithproof\Hpcsched\MaintAction('create', $id, 'n01', $host, 'drain', 'slurm:drain', 1800000000, 1800000600);
				$sid = $maint->createSchedule($create, "hpcsched:$id:n01 (drain)");
				$renewal = $sync->plan($id)->actions[0] ?? null;
				if ($sid < 1 || $renewal === null || $renewal->operation !== 'update' || $renewal->scheduleId !== $sid) {
					throw new RuntimeException('Missing fixture renewal');
				}

				// Save the new hostname after planning. Neither the writer nor the
				// next preview can rely on the post-save hook having run yet.
				$device = array('id' => $host, 'hostname' => 'replacement.invalid', 'description' => 'n01');
				api_plugin_hook_function('api_device_save', $device);
				db_execute_prepared('UPDATE host SET hostname = ? WHERE id = ?', array($device['hostname'], $host));
				$result['renewed'] = $maint->updateSchedule($renewal);
				$result['expiry'] = $maint->ownedSchedule($sid, $id, 'n01')['end_time'] ?? null;
				$result['pending'] = $maps->mappings($id);

				// The description still matches. A new confirmation precedes the late hook.
				$preview = $maps->mapNodes($id, 60);
				$result['proposal'] = $preview->mappings[0];
				$maps->mapNodes($id, 60, $preview->id);
				api_plugin_hook_function('api_device_new', $device);
				$result['after'] = $maps->mappings($id);
				$fresh = $sync->plan($id)->actions[0] ?? null;
				$result['replanned'] = $fresh !== null && $fresh->operation === 'update' && $maint->updateSchedule($fresh);

				break;
			}

			if ($action === 'rename_node_devices') {
				require_once($config['base_path'] . '/lib/api_automation_tools.php');
				require_once($config['base_path'] . '/lib/api_tree.php');
				require_once($config['base_path'] . '/lib/template.php');

				// Exercise the save hook through Cacti. A failed save must not
				// look like a successful test of a retained confirmation.
				$edit = static function (int $host, string $hostname, string $description): void {
					$saved = api_device_save($host, 0, $description, $hostname, '', 0, '', '', 161, 500, '', AVAIL_NONE, 0, 23, 400, 1,
						'', 'MD5', '', 'DES', '', '', 5, 1, 1, 0);
					$row = db_fetch_row_prepared('SELECT hostname, description FROM host WHERE id = ?', array($host));

					if ((int) $saved !== $host || $row['hostname'] !== $hostname || $row['description'] !== $description) {
						throw new RuntimeException('Cacti did not save the expected fixture identity');
					}
				};

				db_execute_prepared("INSERT INTO plugin_hpcsched_maint_link
					(cluster_id, node_name, host_id, schedule_id, reason_kind, source_ref, start_time, end_time, synced_at)
					VALUES (?, 'n02', ?, 501, 'drain', 'slurm:drain', 1800000000, 1800000600, 1800000000)", array($id, $hosts['n02']));
				$edit($hosts['n01'], 'N01', 'New label');
				$result['label'] = $maps->mappings($id);
				$edit($hosts['n02'], 'replacement.invalid', 'n02');
				$result['hostname'] = $maps->mappings($id);
				$edit($hosts['n03'], 'server.invalid', 'New description');
				$result['description'] = $maps->mappings($id);
				// Check stored rows too. A read can hide a stale confirmation.
				$result['cleared'] = array_column(db_fetch_assoc_prepared("SELECT node_name FROM plugin_hpcsched_node_map
					WHERE cluster_id = ? AND match_state = 'unmatched' AND host_id = 0 ORDER BY node_name", array($id)), 'node_name');
				$result['link'] = (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_hpcsched_maint_link
					WHERE cluster_id = ? AND node_name = 'n02' AND host_id = ? AND schedule_id = 501 AND end_time = 1800000600",
					array($id, $hosts['n02']));

				break;
			}

			api_device_remove($hosts['n01']);
			$result['single'] = $maps->mappings($id);
			api_device_remove_multi(array($hosts['n02'], $hosts['n03']));
			$result['bulk'] = $maps->mappings($id);
			$result['remaining'] = array_map('intval', array_column(db_fetch_assoc_prepared(
				'SELECT id FROM host WHERE id IN (?, ?, ?, ?)', array_values($hosts)), 'id'));
		} finally {
			if ($action === 'rename_node_devices') {
				db_execute_prepared("DELETE FROM plugin_hpcsched_maint_link WHERE cluster_id = ? AND node_name = 'n02'", array($id));
			}
			$maps->unmapHosts(array_values($hosts));
			foreach ($hosts as $host) {
				db_execute_prepared('DELETE FROM host WHERE id = ?', array($host));
			}
		}

		break;
	case 'retarget_cluster':
		include_once($config['base_path'] . '/plugins/hpcsched/setup.php');
		hpcsched_boot();
		$clock = new \Somethingwithproof\Hpcsched\FixedClock(1800000000);
		$repo  = new \Somethingwithproof\Hpcsched\ClusterRepository(false, $clock);
		$maps  = new \Somethingwithproof\Hpcsched\NodeMapRepository(false, $clock);
		$id    = (int) db_fetch_cell("SELECT id FROM plugin_hpcsched_cluster WHERE name = 'seed'");
		db_execute_prepared("INSERT INTO plugin_hpcsched_node_map (cluster_id, node_name, host_id, match_state, match_tier, source)
			VALUES (?, 'n01', 11, 'confirmed', 1, 'cli'), (?, 'n02', 12, 'confirmed', 2, 'manual'),
				(?, 'n03', 13, 'confirmed', 3, 'cli')", array($id, $id, $id));
		$form = array('name' => 'renamed', 'poller_id' => '1', 'transport' => 'commands', 'collect_interval' => '120');
		$parse = function (array $fields) use ($repo, $id) {
			return \Somethingwithproof\Hpcsched\ClusterInput::parse($fields, $repo->get($id), array(1 => 'Main'), hpcsched_settings());
		};

		$result = array('before' => $maps->mappings($id));
		$result['edited'] = $repo->save($parse($form + array('updated_at' => '0'))) === $id;
		$form['slurm_conf'] = '/etc/other/slurm.conf';
		$result['stale'] = $repo->save($parse($form + array('updated_at' => '0'))) === 0;
		$result['unchanged'] = $maps->mappings($id);
		$result['retargeted'] = $repo->save($parse($form + array('updated_at' => (string) $repo->get($id)->updatedAt))) === $id;
		$result['after'] = $maps->mappings($id);

		break;
	case 'reader_flow':
		include($config['base_path'] . '/plugins/hpcsched/tests/bin/reader-flow.php');

		break;
	case 'reader_failures':
		include($config['base_path'] . '/plugins/hpcsched/tests/bin/reader-failures.php');

		break;
	case 'uninstall_unbooted':
		// What core does on uninstall when hpcsched_boot() refuses: the PHP 8.0
		// fallback, then core drops whatever is still tracked.
		include_once($config['base_path'] . '/plugins/hpcsched/include/unbooted-uninstall.php');
		hpcsched_uninstall_unbooted();
		api_plugin_db_changes_remove('hpcsched');
		api_plugin_remove_hooks('hpcsched');
		api_plugin_remove_realms('hpcsched');
		db_execute("DELETE FROM plugin_config WHERE directory = 'hpcsched'");

		break;
	case 'repair_as_viewer':
		// A viewer opens a plugin page after the realm rows went missing.
		db_execute("DELETE FROM user_auth WHERE username = 'hpcschedviewer'");
		db_execute("INSERT INTO user_auth (username, password, realm, full_name, enabled) VALUES ('hpcschedviewer', '', 0, 'viewer', 'on')");
		$viewer = (int) db_fetch_insert_id();
		db_execute("DELETE FROM plugin_realms WHERE plugin = 'hpcsched'");
		db_execute("DELETE FROM plugin_hooks WHERE name = 'hpcsched'");
		$_SESSION['sess_user_id'] = $viewer;
		db_execute("REPLACE INTO settings (name, value) VALUES ('admin_user', '0')");
		include_once($config['base_path'] . '/plugins/hpcsched/setup.php');
		plugin_hpcsched_upgrade();
		$result = array('viewer_realms' => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM user_auth_realm WHERE user_id = ?', array($viewer)));
		db_execute("REPLACE INTO settings (name, value) VALUES ('admin_user', '1')");

		break;
	case 'reader_second':
	case 'reader_victim':
	case 'reader_kill':
		include($config['base_path'] . '/plugins/hpcsched/tests/bin/reader-restart.php');

		break;
	case 'operator_roles':
		include(__DIR__ . '/operator-roles.php');

		break;
	case 'state':
		break;
	default:
		fwrite(STDERR, "Unknown action $action\n");
		exit(2);
}

$output = ob_get_clean();

$tables = array();

foreach (db_fetch_assoc("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'plugin\\_hpcsched\\_%' ORDER BY TABLE_NAME") as $row) {
	$tables[$row['t']] = (int) db_fetch_cell('SELECT COUNT(*) FROM `' . $row['t'] . '`');
}

// Cacti objects the template import creates, counted by table, and
// whether the installer finds them all and the query file in place.
$templates = array();

foreach (array('host_template', 'data_input', 'data_input_fields', 'data_template', 'data_template_rrd', 'graph_templates', 'graph_templates_item', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd') as $table) {
	$templates[$table] = (int) db_fetch_cell("SELECT COUNT(*) FROM `$table`");
}

include_once($config['base_path'] . '/plugins/hpcsched/setup.php');

$columns = array_column(db_fetch_assoc("SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'plugin_hpcsched_cluster' ORDER BY ORDINAL_POSITION"), 'c');

print json_encode(array(
	'templates' => $templates,
	'templates_current' => hpcsched_boot() && hpcsched_template_installer()->isCurrent(),
	'query_file' => is_file($config['base_path'] . '/resource/script_server/hpcsched_partitions.xml'),
	'columns' => $columns,
	'result'  => $result,
	'output'  => $output,
	'plugin'  => db_fetch_row("SELECT status, version FROM plugin_config WHERE directory = 'hpcsched'"),
	'schema'  => db_fetch_cell("SELECT value FROM settings WHERE name = 'hpcsched_schema_version'"),
	'hooks'   => array_column(db_fetch_assoc("SELECT hook, status FROM plugin_hooks WHERE name = 'hpcsched' ORDER BY hook"), 'status', 'hook'),
	'realms'  => array_column(db_fetch_assoc("SELECT file, display FROM plugin_realms WHERE plugin = 'hpcsched' ORDER BY file"), 'display', 'file'),
	'admin'   => (int) db_fetch_cell("SELECT COUNT(*) FROM user_auth_realm AS uar INNER JOIN plugin_realms AS pr ON pr.id + 100 = uar.realm_id WHERE pr.plugin = 'hpcsched' AND uar.user_id = 1"),
	'tracked' => array_column(db_fetch_assoc("SELECT `table` FROM plugin_db_changes WHERE plugin = 'hpcsched' AND method = 'create' ORDER BY `table`"), 'table'),
	'tables'  => $tables,
), JSON_PRETTY_PRINT) . PHP_EOL;
