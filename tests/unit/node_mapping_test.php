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
		'SELECT n.name AS active_name' => [],
		'SELECT DISTINCT host_id, cluster_id' => [],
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
	expect(array_column($writes, 'params'))->toBe([[1, '10', 11, 'confirmed', 1, 'cli', 100000, 1, 11]])
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toContain('COMMIT');
});

it('previews a stale device without writing and repairs the mapping only on confirmation', function () {
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node_map'][1]['stale_identity'] = 1;
	$plan = $this->repo->mapNodes(1, 60);

	expect(array_column($plan->mappings, 'state', 'node_name')['idle'])->toBe('proposed')
		->and(implode(' ', array_column($GLOBALS['__hpcsched_db_exec'], 'sql')))->not->toContain('UPDATE');

	$this->repo->mapNodes(1, 60, $plan->id);
	$writes = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'plugin_hpcsched_node_map'));

	expect(array_column($writes, 'params'))->toBe([
		[100000, 12, 1],
		[1, '10', 11, 'confirmed', 1, 'cli', 100000, 1, 11],
		[12, 'confirmed', 1, 'cli', 100000, 1, 12, 1, 'idle'],
	]);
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
		->and(array_column($writes, 'params'))->toBe($state === 'proposed' ? [[11, 'confirmed', 1, 'cli', 100000, 1, 11, 1, '10']] : []);
})->with([['auto', 11, 'proposed'], ['auto', 99, 'conflict'], ['manual', 11, 'conflict']]);

it('never offers synthetic cluster graph devices as matching compute nodes', function () {
	$GLOBALS['__hpcsched_db_rows']['FROM host'][0] = [
		'id' => 11, 'hostname' => '10.HpcSched.Invalid.', 'description' => 'HPC cluster 10',
	];
	$plan = $this->repo->mapNodes(1, 60);

	expect($plan->mappings[0]['state'])->toBe('unmatched')
		->and($plan->mappings[0]['host_id'])->toBeNull();
});

it('does not write if the database rolled back the reads before confirmation', function (int $stale) {
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node_map'][1]['stale_identity'] = $stale;
	$plan = $this->repo->mapNodes(1, 60);
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_in_tx']   = [0];

	expect(fn () => $this->repo->mapNodes(1, 60, $plan->id))->toThrow(DatabaseError::class)
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toBe(['SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', 'BEGIN', 'ROLLBACK']);
})->with([0, 1]);

it('keeps the saved spelling and confirms unrelated pairs after a database name collision', function () {
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_node '][2] = ['name' => 'N01'];
	$rows['FROM host'][] = ['id' => 16, 'hostname' => 'N01'];
	$rows['FROM plugin_hpcsched_node_map'][] = [
		'node_name' => 'n01', 'host_id' => 17, 'match_state' => 'confirmed', 'source' => 'manual',
	];
	$rows = ['SELECT n.name AS active_name' => [['active_name' => 'N01']]] + $rows;
	$plan = $this->repo->mapNodes(1, 60);
	$states = array_column($plan->mappings, 'state', 'node_name');

	expect($states['N01'])->toBe('conflict')
		->and($states['n01'])->toBe('absent')
		->and($states[10])->toBe('proposed');

	$this->repo->mapNodes(1, 60, $plan->id);
	$writes = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'plugin_hpcsched_node_map'));
	expect(array_column($writes, 'params'))->toBe([[1, '10', 11, 'confirmed', 1, 'cli', 100000, 1, 11]]);
});

it('invalidates a reviewed pair when another cluster claims its device', function () {
	$plan = $this->repo->mapNodes(1, 60);
	$GLOBALS['__hpcsched_db_rows'] = [
		'SELECT DISTINCT host_id, cluster_id' => [
			['host_id' => 11, 'cluster_id' => 2],
			['host_id' => 11, 'cluster_id' => 4],
			['host_id' => 12, 'cluster_id' => 3],
		],
	] + $GLOBALS['__hpcsched_db_rows'];

	expect(fn () => $this->repo->mapNodes(1, 60, $plan->id))->toThrow(RuntimeException::class, 'changed');
	$changed = $this->repo->mapNodes(1, 60);
	$this->repo->mapNodes(1, 60, $changed->id);

	expect($changed->mappings[0]['state'])->toBe('ambiguous')
		->and($changed->mappings[0]['claimed_by_clusters'])->toBe([2, 4])
		->and($changed->mappings[1]['state'])->toBe('confirmed')
		->and($changed->mappings[1]['claimed_by_clusters'])->toBe([3])
		->and(implode(' ', array_column($GLOBALS['__hpcsched_db_exec'], 'sql')))->not->toContain('plugin_hpcsched_node_map');
});

it('retires only an explicitly reviewed absent CLI mapping in a separate plan', function () {
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node_map'][0]['source'] = 'cli';
	$ordinary = $this->repo->mapNodes(1, 60);
	$retire   = $this->repo->mapNodes(1, 60, null, 'absent');

	expect($retire->id)->not->toBe($ordinary->id)
		->and(array_column($retire->mappings, 'state', 'node_name'))->toBe(['absent' => 'retire']);
	expect(fn () => $this->repo->mapNodes(1, 60, $ordinary->id, 'absent'))->toThrow(RuntimeException::class);

	$this->repo->mapNodes(1, 60, $retire->id, 'absent');
	$writes = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'plugin_hpcsched_node_map'));
	expect(array_column($writes, 'params'))->toBe([[1, 'absent', 13, 'cli', 'confirmed']])
		->and(implode('', array_column($writes, 'sql')))->toContain('DELETE FROM plugin_hpcsched_node_map');
});

it('refuses retirement for present, manual, unknown or still scheduled mappings', function (string $name) {
	if ($name === 'scheduled') {
		$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node_map'][0]['source'] = 'cli';
		$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_maint_link'] = [['c' => 1]];
		$name = 'absent';
	}

	expect(fn () => $this->repo->mapNodes(1, 60, null, $name))->toThrow(RuntimeException::class);
	expect(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->not->toContain('COMMIT');
})->with(['idle', 'absent', 'unknown', 'scheduled']);

it('can retire an empty automatic placeholder left by a controller change', function () {
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node_map'][0] = [
		'node_name' => 'absent', 'host_id' => 0, 'match_state' => 'unmatched', 'source' => 'auto',
	];

	$plan = $this->repo->mapNodes(1, 60, null, 'absent');
	expect($plan->mappings[0]['host_id'])->toBeNull()
		->and($plan->mappings[0]['state'])->toBe('retire');
	$this->repo->mapNodes(1, 60, $plan->id, 'absent');
	$writes = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'plugin_hpcsched_node_map'));
	expect(array_column($writes, 'params'))->toBe([[1, 'absent', 0, 'auto', 'unmatched']]);
});

describe('retirement with a retained maintenance window', function () {
	beforeEach(function () {
		$rows = &$GLOBALS['__hpcsched_db_rows'];
		$rows['FROM plugin_hpcsched_node '][3] = ['name' => 'ABSENT', 'hostname' => 'other'];
		$rows['SELECT n.name AS active_name'] = [['active_name' => 'ABSENT']];
		$rows['FROM plugin_hpcsched_node_map'][0] = [
			'node_name' => 'absent', 'host_id' => 0, 'match_state' => 'unmatched', 'source' => 'auto',
		];
		$rows['FROM plugin_hpcsched_maint_link'] = [[
			'host_id' => 13, 'node_name' => 'absent', 'schedule_id' => 502, 'start_time' => 98000, 'end_time' => 99000,
		]];
		$rows['information_schema.TABLES'] = [['c' => 2]];
		$rows['FROM plugin_maint_schedules'] = [[
			'cluster_id' => 1, 'node_name' => 'absent', 'host_id' => 13, 'start_time' => 98000, 'end_time' => 99000,
			'name' => 'hpcsched:1:absent (drain)', 'enabled' => 'on', 'mtype' => 1, 'minterval' => 0,
			'stime' => 98000, 'etime' => 99000, 'type' => 1, 'host' => 13,
		]];
	});

	it('retires only the reviewed expired link and the absent placeholder after a case-only rename', function () {
		$ordinary = $this->repo->mapNodes(1, 60);
		$plan = $this->repo->mapNodes(1, 60, null, 'absent');
		expect($ordinary->mappings[3]['state'])->toBe('conflict')
			->and($plan->mappings[0]['expired_link'])->toBe([
				'schedule_id' => 502, 'schedule_name' => 'hpcsched:1:absent (drain)', 'host_id' => 13,
				'start_time' => 98000, 'end_time' => 99000,
			]);
		expect(fn () => $this->repo->mapNodes(1, 60, $ordinary->id, 'absent'))->toThrow(RuntimeException::class);
		$this->repo->mapNodes(1, 60, $plan->id, 'absent');
		$writes = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'plugin_'));
		expect(array_column($writes, 'params'))->toBe([[1, 'absent', 13, 502, 98000, 99000], [1, 'absent', 0, 'auto', 'unmatched']])
			->and(implode('', array_column($writes, 'sql')))->toContain('DELETE FROM plugin_hpcsched_maint_link')
			->not->toContain('plugin_maint_')
			->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toContain('COMMIT');
	});

	it('accepts only a complete node identity when Maint truncates the multibyte schedule name', function (string $name) {
		$rows = &$GLOBALS['__hpcsched_db_rows'];
		$rows['FROM plugin_hpcsched_node_map'][0]['node_name'] = $name;
		$rows['FROM plugin_hpcsched_maint_link'][0]['node_name'] = $name;
		$rows['FROM plugin_maint_schedules'][0]['node_name'] = $name;
		$rows['FROM plugin_maint_schedules'][0]['name'] = substr("hpcsched:1:$name (drain)", 0, 128);
		if (strlen("hpcsched:1:$name") > 128) {
			expect(fn () => $this->repo->mapNodes(1, 60, null, $name))->toThrow(RuntimeException::class);

			return;
		}

		$plan = $this->repo->mapNodes(1, 60, null, $name);
		expect($plan->mappings[0]['expired_link']['schedule_name'])->toBe("hpcsched:1:$name (dra");
	})->with([str_repeat('é', 56), 'n' . str_repeat('é', 63)]);

	it('preserves active, changed and unverified ownership', function (string $case) {
		$rows = &$GLOBALS['__hpcsched_db_rows'];
		$link = &$rows['FROM plugin_hpcsched_maint_link'][0];
		$maint = &$rows['FROM plugin_maint_schedules'];
		$plan = $this->repo->mapNodes(1, 60, null, 'absent');

		match ($case) {
			'active' => $maint[0]['etime'] = $maint[0]['end_time'] = $link['end_time'] = 100001,
			'unknown' => $maint[0]['stime'] = $maint[0]['start_time'] = $link['start_time'] = 0,
			'renamed' => $maint[0]['name'] = 'admin',
			'recurring' => $maint[0]['minterval'] = 1,
			'extended' => $maint[0]['etime'] = 100200,
			'other device' => $maint[0]['host'] = 14,
			'other owner or attachment' => $maint[] = $maint[0],
			'other spelling' => $link['node_name'] = 'ABSENT',
			'uninstalled' => $rows['information_schema.TABLES'] = [],
			'missing' => $maint = [],
			'replaced' => $link['schedule_id'] = 503,
			'relabelled' => $maint[0]['name'] = 'hpcsched:1:absent (down)',
		};

		if (!in_array($case, ['replaced', 'relabelled'], true)) {
			expect(fn () => $this->repo->mapNodes(1, 60, null, 'absent'))->toThrow(RuntimeException::class);
		}
		expect(fn () => $this->repo->mapNodes(1, 60, $plan->id, 'absent'))->toThrow(RuntimeException::class);
		expect(implode('', array_column($GLOBALS['__hpcsched_db_exec'], 'sql')))->not->toContain('DELETE', 'COMMIT');
	})->with(['active', 'unknown', 'renamed', 'recurring', 'extended', 'other device', 'other owner or attachment',
		'other spelling', 'uninstalled', 'missing', 'replaced', 'relabelled']);

	it('rolls back link retirement if deleting the mapping fails', function () {
		$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node_map'][0] = [
			'node_name' => 'absent', 'host_id' => 13, 'match_state' => 'confirmed', 'source' => 'cli',
		];
		$plan = $this->repo->mapNodes(1, 60, null, 'absent');
		$GLOBALS['__hpcsched_db_exec'] = [];
		$GLOBALS['__hpcsched_db_fail'] = ['DELETE FROM plugin_hpcsched_node_map'];
		expect(fn () => $this->repo->mapNodes(1, 60, $plan->id, 'absent'))->toThrow(DatabaseError::class);
		expect(implode('', array_column($GLOBALS['__hpcsched_db_exec'], 'sql')))->toContain('DELETE FROM plugin_hpcsched_maint_link', 'ROLLBACK')
			->not->toContain('COMMIT');
	});
});
