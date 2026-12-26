<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_hpcsched, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_hpcsched
 */

// Test code: refuse to run from a web request.
PHP_SAPI === 'cli' || exit(1);

/*
 * Exercise hpcsched data sources through Cacti's poller, Thold, and Maint.
 * Uses only the disposable database created by plugin-ci-workflow.yml and
 * the fixture cluster/device left by device-flow.php.
 */
chdir(dirname(__DIR__, 4));
require('./include/cli_check.php');

if (getenv('HPCSCHED_TEST_DATABASE') !== 'disposable') {
	fwrite(STDERR, "Set HPCSCHED_TEST_DATABASE=disposable\n");
	exit(2);
}

require_once($config['base_path'] . '/plugins/thold/includes/functions.php');

$failures = 0;

function alert_expect(bool $ok, string $message): void {
	global $failures;
	print ($ok ? 'PASS ' : 'FAIL ') . $message . PHP_EOL;
	$failures += $ok ? 0 : 1;
}

function alert_poll(int $thresholdId, callable $evaluated): void {
	static $lastPoll = 0;
	while (time() <= $lastPoll) {
		usleep(100000);
	}
	$lastPoll = time();
	$previousSample = (int) db_fetch_cell_prepared('SELECT UNIX_TIMESTAMP(lasttime) FROM thold_data WHERE id = ?', [$thresholdId]);
	$output = [];
	exec('php poller.php --poller=1 --force 2>&1', $output, $status);
	alert_expect($status === 0, 'Cacti poller exits successfully');
	if ($status !== 0) {
		exit(1);
	}

	// Collecting a sample sets tcheck. Only the background evaluator clears it after
	// checking this threshold. Wait for the master to exit before starting another cycle.
	$deadline = microtime(true) + 30;
	$finished = "SELECT COUNT(*) FROM thold_data
		WHERE id = ? AND UNIX_TIMESTAMP(lasttime) > ? AND tcheck = 0
		AND NOT EXISTS (SELECT 1 FROM processes WHERE tasktype = 'thold' AND taskname = 'master' AND taskid = 1)";
	while (!(int) db_fetch_cell_prepared($finished, [$thresholdId, $previousSample]) || !$evaluated()) {
		if (microtime(true) >= $deadline) {
			fwrite(STDERR, "Thold did not evaluate the expected fixture value within 30 seconds.\n");
			exit(1);
		}
		usleep(100000);
	}
}

$clusterId = (int) db_fetch_cell("SELECT id FROM plugin_hpcsched_cluster WHERE name = 'flowc' ORDER BY id DESC LIMIT 1");
$hostId    = (int) db_fetch_cell_prepared('SELECT host_id FROM plugin_hpcsched_cluster WHERE id = ?', [$clusterId]);

if ($clusterId < 1 || $hostId < 1) {
	fwrite(STDERR, "The fixture device flow must run first and keep its device.\n");
	exit(2);
}

// Stop the background reader: this test controls the persisted fixture values
// and observation time while still exercising the real Cacti poller and Thold.
$running = db_fetch_assoc("SELECT id FROM plugin_hpcsched_cluster WHERE admin_state = 'enabled'");
foreach ($running as $row) {
	db_execute_prepared("UPDATE plugin_hpcsched_cluster SET admin_state = 'disabled' WHERE id = ?", [$row['id']]);
}
register_shutdown_function(static function () use ($running): void {
	foreach ($running as $row) {
		db_execute_prepared("UPDATE plugin_hpcsched_cluster SET admin_state = 'enabled' WHERE id = ?", [$row['id']]);
	}
});

$data = db_fetch_row_prepared("SELECT dl.id AS local_data_id, dtr.id AS data_template_rrd_id, dtr.data_source_name,
	dt.id AS data_template_id, dt.name AS data_template_name, gl.id AS local_graph_id
	FROM data_local AS dl
	INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id = dl.id
	INNER JOIN data_template_data AS dtd ON dtd.local_data_id = dl.id
	INNER JOIN data_template AS dt ON dt.id = dtd.data_template_id
	INNER JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id
	INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id AND gl.host_id = dl.host_id
	WHERE dl.host_id = ? AND dt.name = 'HPC Scheduler Cluster Values'
	AND dtr.data_source_name = 'pending' LIMIT 1", [$hostId]);
$age = db_fetch_row_prepared("SELECT dl.id AS local_data_id, dtr.id AS data_template_rrd_id,
	dtr.data_source_name, dt.id AS data_template_id, dt.name AS data_template_name,
	gl.id AS local_graph_id
	FROM data_local AS dl
	INNER JOIN data_template_rrd AS dtr ON dtr.local_data_id = dl.id
	INNER JOIN data_template_data AS dtd ON dtd.local_data_id = dl.id
	INNER JOIN data_template AS dt ON dt.id = dtd.data_template_id
	INNER JOIN graph_templates_item AS gti ON gti.task_item_id = dtr.id
	INNER JOIN graph_local AS gl ON gl.id = gti.local_graph_id AND gl.host_id = dl.host_id
	WHERE dl.host_id = ? AND dt.name = 'HPC Scheduler Cluster Values'
	AND dtr.data_source_name = 'age' LIMIT 1", [$hostId]);

if (!is_array($data) || !is_array($age)) {
	fwrite(STDERR, "Could not locate fixture pending and age data sources.\n");
	exit(2);
}

function alert_threshold(array $source, string $name, int $high): int {
	$sourceTemplate = (int) db_fetch_cell_prepared('SELECT id FROM data_template_rrd WHERE data_template_id = ? AND local_data_id = 0 AND data_source_name = ?', [$source['data_template_id'], $name]);
	$hash = md5('hpcsched-e2e:' . $name);
	db_execute_prepared('DELETE FROM thold_data WHERE local_data_id = ? AND data_source_name = ?', [(int) $source['local_data_id'], $name]);
	db_execute_prepared('DELETE FROM thold_template WHERE hash = ?', [$hash]);
	db_execute_prepared('INSERT INTO thold_template
		(hash, name, suggested_name, data_template_id, data_template_hash, data_template_name, data_source_id, data_source_name, data_source_friendly,
		thold_hi, thold_fail_trigger, thold_enabled, thold_type, notify_extra, restored_alert)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, \'on\', 0, \'ops@example.test\', \'\')',
		[$hash, 'HPC Scheduler ' . $name, '|host_description| - HPC Scheduler ' . $name, $source['data_template_id'], '', $source['data_template_name'],
			$sourceTemplate, $name, $name, $high]);
	$templateId = (int) db_fetch_cell_prepared('SELECT id FROM thold_template WHERE hash = ?', [$hash]);
	$message = '';
	if (!thold_create_from_template((int) $source['local_data_id'], (int) $source['local_graph_id'], (int) $source['data_template_rrd_id'], $templateId, $message)) {
		throw new RuntimeException('Could not create ' . $name . ' threshold: ' . $message);
	}
	return (int) db_fetch_cell_prepared('SELECT id FROM thold_data WHERE local_data_id = ? AND data_source_name = ?', [(int) $source['local_data_id'], $name]);
}

$pendingThreshold = alert_threshold($data, 'pending', 100);
$ageThreshold     = alert_threshold($age, 'age', 300);
$noticeCount = static fn (int $id, int $status): int => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_thold_log WHERE threshold_id = ? AND status = ?', [$id, $status]);
$notifyAlert = 4;
$notifyRestore = 5;

// A fixture queue at 63 is below the threshold; growing it to 120 must alert,
// then returning it to zero must recover.
db_execute_prepared("UPDATE plugin_hpcsched_job_count SET jobs = 120, observed_at = ?, ingested_at = ? WHERE cluster_id = ? AND partition_name = '' AND kind = 'state' AND name = 'pending'", [time(), time(), $clusterId]);
alert_poll($pendingThreshold, static fn (): bool => $noticeCount($pendingThreshold, $notifyAlert) === 1);
alert_expect($noticeCount($pendingThreshold, $notifyAlert) === 1, 'Thold alerts when the fixture pending queue grows above its threshold');
db_execute_prepared("UPDATE plugin_hpcsched_job_count SET jobs = 0, observed_at = ?, ingested_at = ? WHERE cluster_id = ? AND partition_name = '' AND kind = 'state' AND name = 'pending'", [time(), time(), $clusterId]);
alert_poll($pendingThreshold, static fn (): bool => $noticeCount($pendingThreshold, $notifyRestore) === 1);
alert_expect($noticeCount($pendingThreshold, $notifyRestore) === 1, 'Thold records a recovery when the pending queue returns below its threshold');

// A schedule for the fixture device suppresses notifications, while the real
// Cacti poller continues to update the data source.
db_execute_prepared('INSERT INTO plugin_maint_schedules (enabled, name, mtype, stime, etime, minterval) VALUES (\'on\', \'hpcsched-e2e\', 1, ?, ?, 0)', [time() - 60, time() + 600]);
$scheduleId = (int) db_fetch_cell("SELECT MAX(id) FROM plugin_maint_schedules");
db_execute_prepared('INSERT INTO plugin_maint_hosts (type, host, schedule) VALUES (1, ?, ?)', [$hostId, $scheduleId]);
db_execute_prepared("UPDATE plugin_hpcsched_job_count SET jobs = 120, observed_at = ?, ingested_at = ? WHERE cluster_id = ? AND partition_name = '' AND kind = 'state' AND name = 'pending'", [time(), time(), $clusterId]);
alert_poll($pendingThreshold, static fn (): bool => (float) db_fetch_cell_prepared('SELECT lastread FROM thold_data WHERE id = ?', [$pendingThreshold]) >= 120);
alert_expect($noticeCount($pendingThreshold, $notifyAlert) === 1, 'Maint suppresses the next pending alert for the scheduled device');
$lastRead = (float) db_fetch_cell_prepared('SELECT lastread FROM thold_data WHERE id = ?', [$pendingThreshold]);
alert_expect($lastRead >= 120, 'the pending data source continues updating during Maint');

// The reader stops during the same window: age keeps rising in Thold, with no
// notification. It resumes before the window ends, so the age alert below is
// the first one.
$ageRead = static fn (): float => (float) db_fetch_cell_prepared('SELECT lastread FROM thold_data WHERE id = ?', [$ageThreshold]);
db_execute_prepared("UPDATE plugin_hpcsched_section SET observed_at = ?, ingested_at = ?, attempted_at = ? WHERE cluster_id = ? AND state = 'completed'", [time() - 900, time() - 900, time() - 900, $clusterId]);
alert_poll($ageThreshold, static fn (): bool => $ageRead() >= 900);
alert_expect($ageRead() >= 900, 'the age data source keeps rising during Maint while the reader is stopped');
alert_expect((int) db_fetch_cell_prepared('SELECT thold_alert FROM thold_data WHERE id = ?', [$ageThreshold]) !== 0, 'Thold sees the age breach during Maint');
alert_expect($noticeCount($ageThreshold, $notifyAlert) === 0, 'Maint suppresses the age alert for the scheduled device');
db_execute_prepared("UPDATE plugin_hpcsched_section SET observed_at = ?, ingested_at = ?, attempted_at = ? WHERE cluster_id = ? AND state = 'completed'", [time(), time(), time(), $clusterId]);
alert_poll($ageThreshold, static fn (): bool => $ageRead() < 300);
alert_expect($ageRead() < 300, 'the age data source falls again when collection resumes during Maint');
// Thold logs this return to normal, marked as logging only, but sends nothing.
$loggedInMaint = $noticeCount($ageThreshold, $notifyRestore);
db_execute('DELETE FROM plugin_maint_hosts WHERE schedule = ' . $scheduleId);
db_execute('DELETE FROM plugin_maint_schedules WHERE id = ' . $scheduleId);

db_execute_prepared('DELETE FROM thold_data WHERE id = ?', [$pendingThreshold]);

// Age stays numeric and becomes alertable after the fixture reader stops.
db_execute_prepared("UPDATE plugin_hpcsched_section SET observed_at = ?, ingested_at = ?, attempted_at = ? WHERE cluster_id = ? AND state = 'completed'", [time() - 900, time() - 900, time() - 900, $clusterId]);
alert_poll($ageThreshold, static fn (): bool => $noticeCount($ageThreshold, $notifyAlert) === 1);
alert_expect($noticeCount($ageThreshold, $notifyAlert) === 1, 'Thold alerts when the stopped fixture reader ages past its threshold');
db_execute_prepared("UPDATE plugin_hpcsched_section SET observed_at = ?, ingested_at = ?, attempted_at = ? WHERE cluster_id = ? AND state = 'completed'", [time(), time(), time(), $clusterId]);
alert_poll($ageThreshold, static fn (): bool => $noticeCount($ageThreshold, $notifyRestore) === $loggedInMaint + 1);
alert_expect($noticeCount($ageThreshold, $notifyRestore) === $loggedInMaint + 1, 'Thold recovers when fixture collection resumes');

// REQ-MAINT-012/013/015. The poller test above uses a cluster device.
// After its last poll, exercise sync-maint on three actual compute hosts.
use Somethingwithproof\Hpcsched as Hpc;

require_once($config['base_path'] . '/plugins/hpcsched/setup.php');
// Maint 2 moved its functions to includes/.
$maintDir = $config['base_path'] . '/plugins/maint/';
require_once($maintDir . (is_file($maintDir . 'includes/functions.php') ? 'includes/functions.php' : 'functions.php'));
hpcsched_boot();

function alert_insert(string $sql, array $params): int {
	if (!db_execute_prepared($sql, $params) || ($id = (int) db_fetch_insert_id()) < 1) {
		throw new RuntimeException('Could not create a maintenance test record.');
	}

	return $id;
}

function alert_check_node(int $host, bool $suppressed): void {
	global $noticeCount, $notifyAlert;

	$id = alert_insert("INSERT INTO thold_data
		(host_id, name_cache, name, data_source_name, thold_hi, lastread, thold_fail_trigger, thold_type, thold_enabled)
		VALUES (?, 'load', 'load', 'load', 100, 120, 1, 0, 'on')", [$host]);
	try {
		$threshold = db_fetch_row_prepared('SELECT * FROM thold_data WHERE id = ?', [$id]);
		thold_check_threshold($threshold);
		$row = db_fetch_row_prepared('SELECT thold_alert, thold_fail_count FROM thold_data WHERE id = ?', [$id]);
		// A suppressed breach still reaches the evaluator and sets STAT_HI.
		alert_expect(plugin_maint_check_cacti_host($host) === $suppressed
			&& (int) $row['thold_alert'] === STAT_HI
			&& (int) $row['thold_fail_count'] === (int) !$suppressed
			&& $noticeCount($id, $notifyAlert) === (int) !$suppressed,
			"Thold evaluates host $host and " . ($suppressed ? 'suppresses' : 'records') . ' its high alert');
	} finally {
		db_execute_prepared('DELETE FROM plugin_thold_log WHERE threshold_id = ?', [$id]);
		db_execute_prepared('DELETE FROM thold_data WHERE id = ?', [$id]);
	}
}

// Maint tests the wall clock strictly inside the window. Start in the past.
$clock = new Hpc\FixedClock(time() - 8);
$clusters = new Hpc\ClusterRepository(false, $clock);
$maps = new Hpc\NodeMapRepository(false, $clock);
$maint = new Hpc\MaintRepository(false, $clock);
$sync = new Hpc\MaintSynchronizer($clusters, $maps, $maint, new Hpc\NodeMatcher(), $clock, pollerInterval: 60);
$revision = $clock->now() - 60;
$fixture = alert_insert("INSERT INTO plugin_hpcsched_cluster
	(name, poller_id, admin_state, transport, collect_interval, collect_reservations, updated_at)
	VALUES ('thold-sync', 1, 'enabled', 'commands', 60, 1, ?)", [$revision]);
$devices = [];
$events = static fn (): array => array_column(db_fetch_assoc_prepared(
	'SELECT operation FROM plugin_hpcsched_maint_audit WHERE cluster_id = ? ORDER BY id', [$fixture]), 'operation');
try {
	foreach (['e2e01', 'e2e02', 'e2e03'] as $name) {
		$devices[$name] = alert_insert('INSERT INTO host (hostname, description, status) VALUES (?, ?, 3)', [$name, $name]);
	}

	$publish = static function (bool $active) use ($fixture, $clock, $revision): void {
		$now = $clock->now();
		$nodes = Hpc\SlurmParser::nodes(['nodes' => [
			['name' => 'e2e01', 'state' => $active ? ['IDLE', 'DRAIN'] : ['IDLE']],
			['name' => 'e2e02', 'state' => ['IDLE']],
			['name' => 'e2e03', 'state' => ['IDLE']],
		]]);
		$reservations = Hpc\SlurmParser::reservations(['reservations' => $active ? [[
			'name' => 'patch', 'flags' => ['MAINT'], 'node_list' => 'e2e02', 'start_time' => $now - 60, 'end_time' => $now + 600,
		]] : []]);
		$snapshot = new Hpc\Snapshot($now - 1, $now, 'slurm', Hpc\Transport::Commands, '', '', [
			'nodes' => Hpc\SectionOutcome::completed(count($nodes)),
			'reservations' => Hpc\SectionOutcome::completed(count($reservations)),
		], nodes: $nodes, reservations: $reservations);
		if (!(new Hpc\RunRepository(false, $clock))->acquire($fixture, 'test', 60)
			|| !(new Hpc\SnapshotRepository(false))->apply($fixture, 'test', $now, 60, $snapshot, $revision)) {
			throw new RuntimeException('Could not publish the maintenance snapshot.');
		}
	};

	$publish(true);
	$maps->mapNodes($fixture, 60, $maps->mapNodes($fixture, 60)->id);
	$windows = static fn (): array => db_fetch_assoc_prepared(
		'SELECT s.id, h.host FROM plugin_maint_schedules s LEFT JOIN plugin_maint_hosts h ON h.schedule = s.id
		WHERE s.name LIKE ? ORDER BY s.id', ["hpcsched:$fixture:%"]);
	$firstWindows = null;
	for ($i = 0; $i < 20; $i++) {
		$outcome = $sync->apply($fixture);
		if ($outcome['errors'] !== [] || $outcome['applied'] !== ($i === 0 ? 2 : 0)) {
			throw new RuntimeException('Unexpected maintenance changes at apply ' . ($i + 1));
		}
		$firstWindows ??= $windows();
	}

	$links = $maint->linksForCluster($fixture);
	alert_expect(array_column($links, 'reason_kind', 'node_name') === ['e2e01' => 'drain', 'e2e02' => 'reservation']
		&& count($firstWindows) === 2 && $windows() === $firstWindows
		&& array_map('intval', array_column($firstWindows, 'host', 'id')) === [
			$links['e2e01']['schedule_id'] => $devices['e2e01'], $links['e2e02']['schedule_id'] => $devices['e2e02'],
		]
		&& $events() === ['create', 'create'],
		'20 applies create one drain and one reservation schedule');
	alert_check_node($devices['e2e01'], true);
	alert_check_node($devices['e2e02'], true);
	alert_check_node($devices['e2e03'], false);

	$clock->advance(1);
	$publish(false);
	$outcome = $sync->apply($fixture);
	alert_expect($outcome['errors'] === [] && $outcome['applied'] === 2
		&& $maint->linksForCluster($fixture) === [] && $windows() === []
		&& $events() === ['create', 'create', 'remove', 'remove']
		&& Hpc\Row::count(db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_maint_hosts WHERE type = 1 AND host IN (?, ?, ?)', array_values($devices))) === 0,
		'Resuming the node and cancelling the reservation end both schedules');
	alert_check_node($devices['e2e01'], false);
	alert_check_node($devices['e2e02'], false);
} finally {
	// If an assertion failed, clean up only windows still owned by this fixture.
	foreach ($devices as $host) {
		db_execute_prepared('DELETE h, s FROM plugin_maint_hosts h
			INNER JOIN plugin_maint_schedules s ON s.id = h.schedule
			INNER JOIN plugin_hpcsched_maint_link l ON l.schedule_id = s.id AND l.host_id = h.host
			WHERE l.cluster_id = ? AND h.type = 1 AND h.host = ?', [$fixture, $host]);
		db_execute_prepared('DELETE FROM host WHERE id = ?', [$host]);
	}
	db_execute_prepared('DELETE FROM plugin_hpcsched_maint_audit WHERE cluster_id = ?', [$fixture]);
	alert_expect($clusters->delete($fixture) && $events() === [] && $maint->linksForCluster($fixture) === [],
		'Fixture cleanup leaves no schedule links or audit records');
}

exit($failures === 0 ? 0 : 1);
