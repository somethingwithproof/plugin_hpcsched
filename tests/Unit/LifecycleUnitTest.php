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

use Somethingwithproof\Hpcsched\ClusterRepository;
use Somethingwithproof\Hpcsched\FixedClock;
use Somethingwithproof\Hpcsched\HealthWarnings;
use Somethingwithproof\Hpcsched\Pages;
use Somethingwithproof\Hpcsched\RunRepository;
use Somethingwithproof\Hpcsched\Scheduler;
use Somethingwithproof\Hpcsched\Schema;
use Somethingwithproof\Hpcsched\Settings;

it('applies documented defaults to settings that were never saved', function () {
	$settings = Settings::fromRow([]);

	expect($settings->squeue)->toBe(Settings::DEFAULT_SQUEUE)
		->and($settings->prlimit)->toBe(Settings::DEFAULT_PRLIMIT)
		->and($settings->callTimeout)->toBe(Settings::DEFAULT_CALL_TIMEOUT)
		->and($settings->maxOutputBytes())->toBe(Settings::DEFAULT_MAX_OUTPUT * 1048576)
		->and($settings->keepTablesOnUninstall)->toBeTrue();
});

it('fits the answer size to the reader memory and warns when the setting is larger', function () {
	$fit = static fn (array $row): Settings => Settings::fromRow($row);

	expect($fit([])->fittedOutputMib())->toBe(64)
		->and($fit(['hpcsched_max_output' => '128'])->fittedOutputMib())->toBe(80)
		->and($fit(['hpcsched_max_output' => '128'])->maxOutputBytes())->toBe(80 * 1048576)
		->and($fit(['hpcsched_max_output' => '128', 'hpcsched_reader_memory' => '2048'])->fittedOutputMib())->toBe(128)
		->and($fit(['hpcsched_max_output' => '1024', 'hpcsched_reader_memory' => '100'])->readerMemoryMib)->toBe(Settings::DEFAULT_READER_MEMORY)
		->and($fit(['hpcsched_max_output' => '1024', 'hpcsched_reader_memory' => '256'])->fittedOutputMib())->toBe(16)
		->and($fit([])->withMemoryLimit(512 * 1048576)->fittedOutputMib())->toBe(37)
		->and($fit([])->withMemoryLimit(-1))->toEqual($fit([]))
		->and($fit([])->withMemoryLimit(4096 * 1048576))->toEqual($fit([]))
		->and(HealthWarnings::global($fit([])))->toBe([])
		->and(implode('', HealthWarnings::global($fit(['hpcsched_max_output' => '128']))))->toContain('Maximum Answer Size is 128 MiB')
		->and(implode('', HealthWarnings::global($fit(['hpcsched_max_output' => '128']))))->toContain('the reader allows 80 MiB');
});

it('records a run that ran out of memory and frees its lease and process slot', function () {
	$GLOBALS['__hpcsched_db_exec']      = [];
	$GLOBALS['__hpcsched_log']          = [];
	$GLOBALS['__hpcsched_unregistered'] = [];

	hpcsched_record_memory_failure(3, 'reader-1-ab', new FixedClock(100000));

	$sql = array_column($GLOBALS['__hpcsched_db_exec'], 'sql');

	expect($sql[0])->toContain('UPDATE plugin_hpcsched_run SET finished_at')
		->and($GLOBALS['__hpcsched_db_exec'][0]['params'])->toContain('memory')
		->and($GLOBALS['__hpcsched_db_exec'][0]['params'])->toContain('failed')
		->and($sql[1])->toContain('SET lease_expires = 0')
		->and($GLOBALS['__hpcsched_unregistered'])->toBe([['hpcsched', 'reader', 3]])
		->and(json_encode($GLOBALS['__hpcsched_log']))->toContain('ran out of memory');
});

it('schedules due clusters scoped to the active remote data collector (Phase 3)', function () {
	$now = 1800000000;

	$GLOBALS['__hpcsched_db_exec']  = [];
	$GLOBALS['__hpcsched_db_reads'] = [];
	$GLOBALS['__hpcsched_log']      = [];
	$GLOBALS['__hpcsched_db_rows']  = [
		'FROM plugin_hpcsched_cluster' => [
			[
				'id' => 1, 'name' => 'main-cluster', 'poller_id' => 1, 'host_id' => 0, 'admin_state' => 'enabled',
				'transport' => 'commands', 'collect_interval' => 60, 'slurm_conf' => '', 'rest_url' => '',
				'rest_user' => '', 'token_file' => '', 'collect_reservations' => 0, 'collect_shares' => 0,
				'created_at' => $now - 3600, 'updated_at' => $now - 3600,
			],
			[
				'id' => 2, 'name' => 'remote-cluster', 'poller_id' => 2, 'host_id' => 0, 'admin_state' => 'enabled',
				'transport' => 'commands', 'collect_interval' => 60, 'slurm_conf' => '', 'rest_url' => '',
				'rest_user' => '', 'token_file' => '', 'collect_reservations' => 0, 'collect_shares' => 0,
				'created_at' => $now - 3600, 'updated_at' => $now - 3600,
			],
		],
		'FROM plugin_hpcsched_run' => [],
	];
	$GLOBALS['config']['poller_id'] = 2;

	try {
		expect(hpcsched_on_main_poller())->toBeFalse()
			->and(hpcsched_due_clusters(2))->toBe([2])
			->and(hpcsched_due_clusters(1))->toBe([1]);
	} finally {
		$GLOBALS['config']['poller_id'] = 1;
	}

	expect(hpcsched_on_main_poller())->toBeTrue();
});

it('resumes polling after a clock rollback while respecting leases and backoff (REQ-FAIL-004)', function (
	int $started, int $lease, int $backoff, array $due
) {
	$clock = new FixedClock(100000);
	$rows  = $GLOBALS['__hpcsched_db_rows'];

	$GLOBALS['__hpcsched_db_rows'] = [
		'FROM plugin_hpcsched_cluster' => [
			['id' => 1, 'name' => 'demo', 'poller_id' => 1, 'admin_state' => 'enabled', 'transport' => 'commands', 'collect_interval' => 60],
		],
		'FROM plugin_hpcsched_run' => [
			['cluster_id' => 1, 'started_at' => $started, 'lease_expires' => $lease, 'backoff_until' => $backoff],
		],
	];

	try {
		expect((new Scheduler(new ClusterRepository(false, $clock), new RunRepository(false, $clock), $clock))->due(1, 60))->toBe($due);
	} finally {
		$GLOBALS['__hpcsched_db_rows'] = $rows;
	}
})->with([
	'released beyond allowance' => [100121, 0, 0, [1]],
	'at the skew allowance'     => [100120, 0, 0, []],
	'active lease'              => [100121, 100240, 0, []],
	'rate limited'              => [100121, 0, 100181, []],
	'new run just started'      => [100000, 0, 0, []],
]);

it('turns the memory limit off only when the prlimit path was saved empty', function () {
	expect(Settings::fromRow(['hpcsched_prlimit' => ''])->prlimit)->toBe('')
		->and(Settings::fromRow(['hpcsched_prlimit' => 'relative'])->prlimit)->toBe(Settings::DEFAULT_PRLIMIT);
});

it('drops tables on uninstall only after the box was cleared and saved', function () {
	expect(Settings::fromRow(['hpcsched_uninstall_keep_tables' => ''])->keepTablesOnUninstall)->toBeFalse()
		->and(Settings::fromRow(['hpcsched_uninstall_keep_tables' => null])->keepTablesOnUninstall)->toBeFalse()
		->and(Settings::fromRow(['hpcsched_uninstall_keep_tables' => 'on'])->keepTablesOnUninstall)->toBeTrue();
});

it('accepts only a supported data parser and defaults to v0.0.43', function (mixed $stored, string $expected) {
	expect(Settings::fromRow(['hpcsched_data_parser' => $stored])->dataParser)->toBe($expected);
})->with([
	['v0.0.44', 'v0.0.44'],
	['v0.0.45', 'v0.0.45'],
	['v0.0.42', 'v0.0.43'],
	['v0.0.46', 'v0.0.43'],
	['--json', 'v0.0.43'],
	['', 'v0.0.43'],
	[null, 'v0.0.43'],
]);

it('bounds numeric settings', function (string $name, mixed $stored, string $property, int $expected) {
	expect(Settings::fromRow([$name => $stored])->{$property})->toBe($expected);
})->with([
	['hpcsched_call_timeout', '10', 'callTimeout', 10],
	['hpcsched_call_timeout', '1', 'callTimeout', Settings::DEFAULT_CALL_TIMEOUT],
	['hpcsched_call_timeout', '9999', 'callTimeout', 300],
	['hpcsched_max_output', 'abc', 'maxOutputMib', Settings::DEFAULT_MAX_OUTPUT],
	['hpcsched_child_memory', '8', 'childMemoryMib', Settings::DEFAULT_CHILD_MEMORY],
	['hpcsched_token_warning', '0', 'tokenWarning', 0],
]);

it('accepts only plain absolute paths for the client commands', function (string $stored, string $expected) {
	expect(Settings::fromRow(['hpcsched_squeue' => $stored])->squeue)->toBe($expected);
})->with([
	['/opt/slurm/bin/squeue', '/opt/slurm/bin/squeue'],
	['squeue', Settings::DEFAULT_SQUEUE],
	['/opt/../bin/sh', Settings::DEFAULT_SQUEUE],
	['/opt/slurm/bin/squeue --all; id', Settings::DEFAULT_SQUEUE],
	["/opt/squeue\nx", Settings::DEFAULT_SQUEUE],
	['/opt//squeue', Settings::DEFAULT_SQUEUE],
	['', Settings::DEFAULT_SQUEUE],
]);

it('gives every setting in the form a default that fromRow agrees with', function () {
	$form = Settings::form();
	$row  = [];

	foreach (Settings::NAMES as $name) {
		expect($form)->toHaveKey($name);
		$row[$name] = $form[$name]['default'];
	}

	expect(Settings::fromRow($row))->toEqual(Settings::fromRow([]));
});

it('puts every page in exactly one realm, with configuration and health in the admin realm only (REQ-UI-001)', function () {
	$files = Pages::files();

	expect($files)->toBe(array_values(array_unique($files)))
		->and(Pages::ADMIN)->toBe(['hpcsched_clusters.php', 'hpcsched_health.php'])
		->and(Pages::VIEW)->toBe(['hpcsched.php']);
});

it('lists every page script the plugin ships in a realm', function () {
	$scripts = array_map('basename', glob(dirname(__DIR__, 2) . '/hpcsched*.php') ?: []);

	expect($scripts)->toEqualCanonicalizing(Pages::files());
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

it('clears only confirmations affected by a saved device rename', function (string $hostname, string $description, array $filters) {
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = ['FROM host WHERE id = ?' => [['hostname' => 'n01.local', 'description' => 'Node 01']]];
	$save = ['id' => '21', 'hostname' => $hostname, 'description' => $description, 'notes' => 'Edited'];

	expect(Schema::HOOKS['api_device_save']($save))->toBe($save)
		->and($GLOBALS['__hpcsched_db_exec'])->toBe([]);

	$GLOBALS['__hpcsched_db_rows']['FROM host WHERE id = ?'] = [$save];
	$save['id'] = 21;
	expect(Schema::HOOKS['api_device_new']($save))->toBe($save);
	$writes = $GLOBALS['__hpcsched_db_exec'];

	if ($filters === []) {
		expect($writes)->toBe([]);
	} else {
		expect($writes)->toHaveCount(1)
			->and($writes[0]['sql'])->toContain('UPDATE plugin_hpcsched_node_map', "match_state = 'confirmed'", "match_state = 'unmatched'")
			->and(array_slice($writes[0]['params'], 1))->toBe($filters);
	}
})->with([
	'hostname'         => ['n02.local', 'Node 01', [21]],
	'alias only'       => ['n01.local', 'Node 02', [21, 3]],
	'both changed'     => ['n02.local', 'Node 02', [21]],
	'equivalent names' => [' N01.LOCAL. ', ' NODE 01 ', []],
	'other fields only' => ['n01.local', 'Node 01', []],
]);

it('pairs device hooks by positive ID and consumes each original identity once', function () {
	$GLOBALS['__hpcsched_db_exec']  = [];
	$GLOBALS['__hpcsched_db_reads'] = [];
	$GLOBALS['__hpcsched_db_rows']  = ['FROM host WHERE id = ?' => [['hostname' => 'old', 'description' => 'Node']]];
	$new = ['id' => 0, 'hostname' => 'new', 'description' => 'Node'];

	expect(hpcsched_api_device_save($new))->toBe($new);
	hpcsched_api_device_new(['id' => 31]);
	expect($GLOBALS['__hpcsched_db_reads'])->toBe([]);

	hpcsched_api_device_save(['id' => 32]);
	hpcsched_api_device_save(['id' => 33]);
	$GLOBALS['__hpcsched_db_rows']['FROM host WHERE id = ?'] = [$new];
	hpcsched_api_device_new(['id' => 32]);
	hpcsched_api_device_new(['id' => 32]);
	hpcsched_api_device_new(['id' => 33]);

	expect(array_column(array_column($GLOBALS['__hpcsched_db_exec'], 'params'), 1))->toBe([32, 33]);
});

it('compares stored names after a retry instead of a failed save or a changed hook payload', function () {
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = ['FROM host WHERE id = ?' => [['hostname' => 'n01', 'description' => 'node']]];
	$save = ['id' => 34, 'hostname' => 'different', 'description' => 'node'];

	hpcsched_api_device_save($save);
	// A failed write has no post hook. Another request edits the host before the retry.
	$GLOBALS['__hpcsched_db_rows']['FROM host WHERE id = ?'][0]['hostname'] = 'n02';
	hpcsched_api_device_save($save);
	hpcsched_api_device_new($save);

	expect($GLOBALS['__hpcsched_db_exec'])->toBe([]);
});

it('logs an unreadable device without treating it as a rename or altering the save', function () {
	$GLOBALS['__hpcsched_log']     = [];
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = ['FROM host WHERE id = ?' => [['hostname' => 'n01', 'description' => 'node']]];
	$save = ['id' => 35, 'hostname' => 'n01', 'description' => 'node'];

	hpcsched_api_device_save($save);
	$GLOBALS['__hpcsched_db_rows']['FROM host WHERE id = ?'] = false;
	expect(hpcsched_api_device_new($save))->toBe($save)
		->and($GLOBALS['__hpcsched_db_exec'])->toBe([])
		->and(json_encode($GLOBALS['__hpcsched_log']))->toContain('device 35');
});

it('defines plugin tables with the plugin prefix, a key, and no credential column (REQ-CRED-001)', function () {
	foreach (Schema::tables() as $table => $definition) {
		expect($table)->toStartWith('plugin_hpcsched_')
			->and(isset($definition['primary']) || isset($definition['unique_keys']))->toBeTrue($table)
			->and($definition['type'])->toBe('InnoDB');

		foreach ($definition['columns'] as $column) {
			expect($column['name'] === 'token_file' || $column['name'] === 'token_state' || $column['name'] === 'token_expires' || preg_match('/token|password|secret|jwt/', $column['name']) !== 1)->toBeTrue("$table.{$column['name']}");
		}
	}
});

it('stamps every cached value table with observation, ingestion, and interval (REQ-STATE-004)', function () {
	foreach (['plugin_hpcsched_job_count', 'plugin_hpcsched_node', 'plugin_hpcsched_partition', 'plugin_hpcsched_reservation', 'plugin_hpcsched_share', 'plugin_hpcsched_section'] as $table) {
		$names = array_column(Schema::tables()[$table]['columns'], 'name');

		expect($names)->toContain('observed_at')
			->and($names)->toContain('ingested_at')
			->and($names)->toContain('collect_interval');
	}
});

it('stores enum values as strings, never positions (REQ-CODE-003)', function () {
	foreach (Schema::tables() as $table => $definition) {
		foreach ($definition['columns'] as $column) {
			expect(strtolower($column['type']))->not->toStartWith('enum', "$table.{$column['name']}");
		}
	}
});
