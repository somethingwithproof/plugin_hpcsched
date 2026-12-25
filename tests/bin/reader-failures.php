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
 * Failure and recovery against the installed Cacti database, included by
 * tests/bin/lifecycle.php (action reader_failures). For each scenario one
 * cluster collects a good snapshot, the fault starts, the reader runs, the
 * cause alone is fixed, and the reader runs again. Both transports talk to
 * the stand-ins of reader-flow.php; nothing contacts a cluster. Sets $result.
 */

use Somethingwithproof\Hpcsched\ClusterRepository;
use Somethingwithproof\Hpcsched\ClusterValues;
use Somethingwithproof\Hpcsched\DatabaseError;
use Somethingwithproof\Hpcsched\FixedClock;
use Somethingwithproof\Hpcsched\FreshnessEvaluator;
use Somethingwithproof\Hpcsched\HealthEvaluator;
use Somethingwithproof\Hpcsched\MaintRepository;
use Somethingwithproof\Hpcsched\RunRepository;
use Somethingwithproof\Hpcsched\Schema;
use Somethingwithproof\Hpcsched\ShareRepository;
use Somethingwithproof\Hpcsched\Tests\FakeRestd;
use Somethingwithproof\Hpcsched\Tests\Scratch;
use Somethingwithproof\Hpcsched\ViewRepository;

include_once($config['base_path'] . '/plugins/hpcsched/setup.php');
hpcsched_boot();
require_once($config['base_path'] . '/plugins/hpcsched/tests/support/FakeRestd.php');

$fail_plugin  = $config['base_path'] . '/plugins/hpcsched';
$fail_scratch = new Scratch();
$fail_server  = new FakeRestd('plain');
$fail_clock   = new FixedClock(1800000000);

// An unsigned token: the stand-in reads only its expiry, as slurmrestd does
// before anything else.
$fail_token = function (int $expires): string {
	$part = static fn (array $claims): string => rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=');

	return $part(array('alg' => 'HS256')) . '.' . $part(array('exp' => $expires, 'sun' => 'expiry')) . ".c2ln\n";
};

$fail_release = function (string $release) use ($fail_plugin, $fail_scratch): void {
	foreach (glob($fail_plugin . '/tests/fixtures/slurm/' . $release . '/*.json') as $file) {
		$fail_scratch->file(basename($file), (string) file_get_contents($file));
	}
};

$fail_scenario = function (string $name) use ($fail_scratch): void {
	$fail_scratch->file('slurm.conf', "$name\n{$fail_scratch->dir}\n");
};

try {
	foreach (array('hpcsched_squeue' => 'squeue', 'hpcsched_scontrol' => 'scontrol', 'hpcsched_sshare' => 'sshare', 'hpcsched_prlimit' => 'prlimit') as $fail_name => $fail_bin) {
		db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?)', array($fail_name, $fail_plugin . '/tests/fixtures/bin/' . $fail_bin));
	}

	db_execute_prepared("REPLACE INTO settings (name, value) VALUES ('hpcsched_token_dirs', ?), ('hpcsched_call_timeout', '2')", array($fail_scratch->dir));

	$fail_run = function (int $id, int $budget = 60) use ($fail_clock) {
		$clusters = new ClusterRepository(false, $fail_clock);
		$view     = new ViewRepository(false);

		try {
			$run   = hpcsched_reader(hpcsched_settings(), 'failures', $fail_clock)->run($clusters->get($id), $budget);
			$shown = array('outcome' => $run->outcome->value, 'error' => $run->error === null ? '' : $run->error->value, 'release' => $run->release);
		} catch (DatabaseError $e) {
			$shown = array('outcome' => 'failed', 'error' => 'database', 'release' => '');
		}

		$evaluator = new FreshnessEvaluator($fail_clock);
		$values    = ClusterValues::of($clusters->get($id), $view->sections()[$id] ?? array(), $view->jobStates()[$id] ?? array(), $view->nodeStates()[$id] ?? array(), $evaluator, 60);
		$health    = (new HealthEvaluator($clusters, new RunRepository(false, $fail_clock), $view, new ShareRepository(false), new MaintRepository(false, $fail_clock), hpcsched_settings(), $evaluator, $fail_clock, new Schema(false), 60))->evaluate();
		$row       = array_column($health['clusters'], null, 'id')[$id];

		return $shown + array(
			'values'  => $values->values,
			'age'     => $values->age,
			'health'  => $row['status'],
			'expired' => $row['token_expired'],
			'nodes'   => (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hpcsched_node WHERE cluster_id = ?', array($id)),
			'leases'  => (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_hpcsched_run WHERE cluster_id = ? AND lease_expires <> 0", array($id)),
		);
	};

	// A write the database refuses. The reader sees no difference from a
	// full disk, where the server refuses it with "table is full".
	$fail_refuse = function (bool $on): void {
		db_execute($on
			? 'ALTER TABLE plugin_hpcsched_node ADD CONSTRAINT hpcsched_test_refuse CHECK (ingested_at <= ' . (int) db_fetch_cell('SELECT MAX(ingested_at) FROM plugin_hpcsched_node') . ')'
			: 'ALTER TABLE plugin_hpcsched_node DROP CONSTRAINT hpcsched_test_refuse');
	};

	// name => transport, start of the fault, its end, seconds until the
	// next run after the end.
	$fail_scenarios = array(
		'unreachable'  => array('commands', fn () => $fail_scenario('unreachable'), fn () => $fail_scenario('ok'), 60),
		'slow'         => array('commands', fn () => $fail_scenario('hang'), fn () => $fail_scenario('ok'), 60),
		'overloaded'   => array('commands', fn () => $fail_scenario('ratelimit'), fn () => $fail_scenario('ok'), 60),
		'permissions'  => array('commands', fn () => $fail_scenario('denied'), fn () => $fail_scenario('ok'), 60),
		'expired'      => array('rest', fn () => $fail_scratch->file('token', $fail_token(1)), fn () => $fail_scratch->file('token', $fail_token(4102444800)), 60),
		'write'        => array('commands', fn () => $fail_refuse(true), fn () => $fail_refuse(false), 60),
		// Half way through a Slurm upgrade the commands refuse the data
		// parser asked for; after it they answer as the new release.
		'slurm_upgrade' => array('commands', fn () => $fail_scenario('parser'), function () use ($fail_scenario, $fail_release) {
			$fail_release('26.05');
			$fail_scenario('ok');
		}, 60),
	);

	$result = array();

	foreach ($fail_scenarios as $fail_name => [$fail_transport, $fail_start, $fail_end, $fail_wait]) {
		$fail_release($fail_name === 'slurm_upgrade' ? '25.05' : '25.11');
		$fail_scenario('ok');
		$fail_scratch->file('token', $fail_token(4102444800));
		db_execute_prepared('INSERT INTO plugin_hpcsched_cluster (name, poller_id, admin_state, transport, collect_interval, slurm_conf, rest_url, rest_user, token_file, collect_reservations, collect_shares) VALUES (?, 1, ?, ?, 60, ?, ?, ?, ?, ?, ?)', $fail_transport === 'rest'
			? array($fail_name, 'enabled', 'rest', '', $fail_server->url(), 'expiry', $fail_scratch->dir . '/token', 1, 1)
			: array($fail_name, 'enabled', 'commands', $fail_scratch->dir . '/slurm.conf', '', '', '', 1, 1));
		$fail_id = (int) db_fetch_insert_id();

		$result[$fail_name]['before'] = $fail_run($fail_id);
		$fail_start();
		$fail_clock->advance(60);

		try {
			$result[$fail_name]['during'] = $fail_run($fail_id);
		} finally {
			$fail_end();
		}

		$fail_clock->advance($fail_wait);
		$result[$fail_name]['after'] = $fail_run($fail_id);
	}
} finally {
	$fail_server->stop();
	$fail_scratch->remove();
}
