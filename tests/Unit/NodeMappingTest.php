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

use Somethingwithproof\Hpcsched\DatabaseError;
use Somethingwithproof\Hpcsched\FixedClock;
use Somethingwithproof\Hpcsched\NodeMapRepository;

beforeEach(function () {
	$this->clock = new FixedClock(100000);
	$this->repo  = new NodeMapRepository(false, $this->clock);
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'FROM plugin_hpcsched_cluster' => [[
			'id' => 1, 'name' => 'demo', 'transport' => 'commands', 'admin_state' => 'enabled', 'collect_interval' => 60,
		]],
		'FROM plugin_hpcsched_section' => [[
			'cluster_id' => 1, 'section' => 'nodes', 'state' => 'completed', 'observed_at' => 100000, 'records' => 5,
		]],
		'FROM plugin_hpcsched_node ' => [
			['name' => '10'], ['name' => 'idle'], ['name' => 'lost'], ['name' => 'other'], ['name' => 'shared'],
		],
		'FROM host' => [
			['id' => 11, 'hostname' => '10'], ['id' => 12, 'hostname' => 'idle'],
			['id' => 13, 'hostname' => 'other'], ['id' => 14, 'hostname' => 'shared.a'], ['id' => 15, 'hostname' => 'shared.b'],
		],
		'FROM plugin_hpcsched_node_map' => [
			['node_name' => 'absent', 'host_id' => 13, 'match_state' => 'confirmed', 'source' => 'manual'],
			['node_name' => 'idle', 'host_id' => 12, 'match_state' => 'confirmed', 'source' => 'cli'],
		],
	];
});

afterEach(function () {
	$GLOBALS['__hpcsched_db_rows'] = [];
	$GLOBALS['__hpcsched_db_fail'] = [];
	$GLOBALS['__hpcsched_in_tx']   = [];
});

it('only confirms the reviewed unique matches and keeps absent and confirmed mappings', function () {
	$plan = $this->repo->mapNodes(1, 60);
	expect(array_column($plan->mappings, 'state', 'node_name'))->toBe([
		10 => 'proposed', 'idle' => 'confirmed', 'lost' => 'unmatched',
		'other' => 'conflict', 'shared' => 'ambiguous', 'absent' => 'absent',
	])->and($plan->mappings[0]['host_id'])->toBe(11)
		->and($plan->mappings[4]['host_id'])->toBeNull()
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toContain('ROLLBACK');

	$this->repo->mapNodes(1, 60, $plan->id);
	$writes = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'plugin_hpcsched_node_map'));
	expect(array_column($writes, 'params'))->toBe([[1, '10', 11, 'confirmed', 1, 'cli', 100000]])
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toContain('COMMIT');
});

it('refuses a confirmation after a reviewed mapping input changes', function (string $change) {
	$plan = $this->repo->mapNodes(1, 60);
	$rows = &$GLOBALS['__hpcsched_db_rows'];

	match ($change) {
		'cluster' => $rows['FROM plugin_hpcsched_cluster'][0]['name'] = 'changed',
		'node'    => $rows['FROM plugin_hpcsched_node '][0]['address'] = '192.0.2.44',
		'device'  => $rows['FROM host'][0]['id'] = 19,
		'rename'  => $rows['FROM host'][0]['description'] = 'renamed',
		'manual'  => $rows['FROM plugin_hpcsched_node_map'][] = ['node_name' => '10', 'host_id' => 99, 'source' => 'manual', 'match_state' => 'proposed'],
		'tie'     => $rows['FROM host'][] = ['id' => 99, 'hostname' => '10'],
	};

	expect(fn () => $this->repo->mapNodes(1, 60, $plan->id))->toThrow(RuntimeException::class, 'changed')
		->and(implode(' ', array_column($GLOBALS['__hpcsched_db_exec'], 'sql')))->not->toContain('plugin_hpcsched_node_map', 'COMMIT');
})->with(['cluster', 'node', 'device', 'rename', 'manual', 'tie']);

it('rejects unusable or partial nodes before confirming', function (string $change) {
	$plan = $this->repo->mapNodes(1, 60);
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	match ($change) {
		'stale'    => $this->clock->advance(181),
		'partial'  => $rows['FROM plugin_hpcsched_section'][0]['records'] = 6,
		'failed'   => $rows['FROM plugin_hpcsched_section'][0]['state'] = 'failed',
		'missing'  => $rows['FROM plugin_hpcsched_section'] = [],
		'edited'   => $rows['FROM plugin_hpcsched_cluster'][0]['updated_at'] = 100000,
		'disabled' => $rows['FROM plugin_hpcsched_cluster'][0]['admin_state'] = 'disabled',
	};

	expect(fn () => $this->repo->mapNodes(1, 60, $plan->id))->toThrow(RuntimeException::class)
		->and(implode(' ', array_column($GLOBALS['__hpcsched_db_exec'], 'sql')))->not->toContain('plugin_hpcsched_node_map', 'COMMIT');
})->with(['stale', 'partial', 'failed', 'missing', 'edited', 'disabled']);

it('rolls back if saving a confirmation fails', function () {
	$plan = $this->repo->mapNodes(1, 60);
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_fail'] = ['INSERT INTO plugin_hpcsched_node_map'];

	expect(fn () => $this->repo->mapNodes(1, 60, $plan->id))->toThrow(DatabaseError::class)
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toContain('ROLLBACK')
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->not->toContain('COMMIT');
});

it('does not propose or advertise unavailable devices even for saved confirmations', function () {
	$plan = $this->repo->mapNodes(1, 60);
	unset($GLOBALS['__hpcsched_db_rows']['FROM host'][1]);
	$changed = $this->repo->mapNodes(1, 60);

	expect($changed->mappings[1]['state'])->toBe('conflict')
		->and($changed->mappings[1]['host_id'])->toBeNull()
		->and(fn () => $this->repo->mapNodes(1, 60, $plan->id))->toThrow(RuntimeException::class, 'changed');
});

it('confirms only a matching automatic proposal without replacing protected rows', function (string $source, int $host, string $state) {
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node_map'][] = [
		'node_name' => '10', 'host_id' => $host, 'source' => $source, 'match_state' => 'proposed',
	];
	$plan = $this->repo->mapNodes(1, 60);
	$this->repo->mapNodes(1, 60, $plan->id);
	$writes = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'plugin_hpcsched_node_map'));

	expect($plan->mappings[0]['state'])->toBe($state)
		->and(array_column($writes, 'params'))->toBe($state === 'proposed' ? [[11, 'confirmed', 1, 'cli', 100000, 1, '10']] : []);
})->with([['auto', 11, 'proposed'], ['auto', 99, 'conflict'], ['manual', 11, 'conflict']]);

it('never offers synthetic cluster graph devices as matching compute nodes', function () {
	$GLOBALS['__hpcsched_db_rows']['FROM host'][0] = [
		'id' => 11, 'hostname' => '10.HpcSched.Invalid.', 'description' => 'HPC cluster 10',
	];
	$plan = $this->repo->mapNodes(1, 60);

	expect($plan->mappings[0]['state'])->toBe('unmatched')
		->and($plan->mappings[0]['host_id'])->toBeNull();
});

it('does not write if the database rolled back the reads before confirmation', function () {
	$plan = $this->repo->mapNodes(1, 60);
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_in_tx']   = [0, 0];

	expect(fn () => $this->repo->mapNodes(1, 60, $plan->id))->toThrow(DatabaseError::class)
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toBe(['SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', 'BEGIN']);
});
