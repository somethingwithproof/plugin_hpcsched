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
use Somethingwithproof\Hpcsched\HostList;
use Somethingwithproof\Hpcsched\MaintRepository;
use Somethingwithproof\Hpcsched\MaintSynchronizer;
use Somethingwithproof\Hpcsched\NodeMapRepository;
use Somethingwithproof\Hpcsched\NodeMatcher;
use Somethingwithproof\Hpcsched\NodeMatchState;
use Somethingwithproof\Hpcsched\NodeState;
use Somethingwithproof\Hpcsched\ReplicatorRepository;
use Somethingwithproof\Hpcsched\ShareRecord;
use Somethingwithproof\Hpcsched\ShareSummary;

function hpcsched_maint_sections(int $observedAt, int $nodes, int $reservations): array {
	$stamp = ['cluster_id' => 1, 'state' => 'completed', 'observed_at' => $observedAt, 'collect_interval' => 60];

	return [
		['section' => 'nodes', 'records' => $nodes] + $stamp,
		['section' => 'reservations', 'records' => $reservations] + $stamp,
	];
}

/** A locked lookup returns only the schedule named by its bound ID. */
function hpcsched_owned_windows(): Closure {
	return static function (array $params): array {
		foreach ($GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_maint_link'] as $link) {
			if ($link['schedule_id'] === $params[0]) {
				return [$link + [
					'cluster_id' => 1, 'name' => 'hpcsched:1:' . $link['node_name'] . ' (drain)',
					'enabled' => 'on', 'mtype' => 1, 'minterval' => 0,
					'stime' => $link['start_time'], 'etime' => $link['end_time'],
					'type' => 1, 'host' => $link['host_id'],
				]];
			}
		}

		return [];
	};
}

it('matches every node-matching fixture case identically to the specification', function () {
	$raw     = file_get_contents(dirname(__DIR__) . '/node-matching/fixtures.json');
	$decoded = is_string($raw) ? json_decode($raw, true, 16, JSON_THROW_ON_ERROR) : [];
	$matcher = new NodeMatcher();

	expect($decoded['cases'])->not->toBeEmpty();

	foreach ($decoded['cases'] as $case) {
		$got = $matcher->match($case['nodes'], $case['devices']);

		foreach ($case['expect'] as $nodeName => $want) {
			expect($got)->toHaveKey($nodeName);
			$match = $got[$nodeName];

			expect($match->state->value)->toBe($want['state'], $case['id'] . ':' . $nodeName);

			if (isset($want['device'])) {
				expect($match->hostId)->toBe($want['device'], $case['id'] . ':' . $nodeName);
			} else {
				expect($match->hostId)->toBeNull($case['id'] . ':' . $nodeName);
			}

			if (isset($want['tier'])) {
				expect($match->tier)->toBe($want['tier'], $case['id'] . ':' . $nodeName);
			} else {
				expect($match->tier)->toBeNull($case['id'] . ':' . $nodeName);
			}
		}
	}
});

it('keeps a device ambiguous when it is also a candidate for another node', function () {
	$devices = [
		['id' => 11, 'hostname' => 'n01.a.example.org', 'description' => 'compute'],
		['id' => 12, 'hostname' => 'n01.b.example.org', 'description' => 'compute'],
		['id' => 13, 'hostname' => 'n01.c.example.org', 'description' => 'compute'],
		['id' => 14, 'hostname' => 'n02.example.org', 'description' => 'other'],
	];
	$nodes = [
		['name' => 'rack-c', 'hostname' => 'N01.C.EXAMPLE.ORG.', 'address' => 'n02.example.org'],
		['name' => 'compute'],
		['name' => 'n02', 'hostname' => 'n02.example.org'],
	];

	foreach ([$devices, array_reverse($devices)] as $hosts) {
		$matches = (new NodeMatcher())->match($nodes, $hosts);

		expect($matches['compute']->state)->toBe(NodeMatchState::Ambiguous)
			->and($matches['compute']->tier)->toBe(NodeMatcher::TIER_DESCRIPTION)
			->and($matches['rack-c']->state)->toBe(NodeMatchState::Ambiguous)
			->and($matches['rack-c']->hostId)->toBeNull()
			->and($matches['rack-c']->tier)->toBe(NodeMatcher::TIER_HOSTNAME)
			->and($matches['n02']->hostId)->toBe(14);
	}
});

it('withholds a description match when the device also matches a shared hostname or address', function (array $node, int $tier) {
	$devices = [
		['id' => 11, 'hostname' => '192.0.2.1', 'description' => 'gpu-a'],
		['id' => 12, 'hostname' => '192.0.2.1', 'description' => 'gpu-b'],
	];
	$matches = (new NodeMatcher())->match([$node, ['name' => 'gpu-b']], $devices);

	expect($matches['shared']->tier)->toBe($tier)
		->and($matches['shared']->state)->toBe(NodeMatchState::Ambiguous)
		->and($matches['gpu-b']->state)->toBe(NodeMatchState::Ambiguous)
		->and($matches['gpu-b']->hostId)->toBeNull();
})->with([
	'hostname' => [['name' => 'shared', 'hostname' => '192.0.2.1'], NodeMatcher::TIER_HOSTNAME],
	'address'  => [['name' => 'shared', 'address' => '192.0.2.1'], NodeMatcher::TIER_ADDRESS],
]);

it('does not schedule maintenance for an exact match shared with a short-name candidate', function () {
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'information_schema.TABLES'    => [['c' => 2]],
		'FROM plugin_hpcsched_cluster' => [['id' => 1, 'name' => 'prod', 'admin_state' => 'enabled', 'transport' => 'commands']],
		'FROM plugin_hpcsched_section' => hpcsched_maint_sections(time(), 2, 0),
		'FROM host' => [
			['id' => 11, 'hostname' => 'n01.a.example.org', 'description' => 'rack a'],
			['id' => 12, 'hostname' => 'n01.b.example.org', 'description' => 'rack b'],
		],
		'FROM plugin_hpcsched_node ' => [
			['name' => 'n01', 'hostname' => 'n01', 'state' => 'idle', 'raw_state' => 'IDLE'],
			['name' => 'gpu', 'hostname' => 'n01.a.example.org', 'state' => 'drained', 'raw_state' => 'IDLE+DRAIN'],
		],
	];

	$result = hpcsched_maint_synchronizer()->apply();

	expect($result['errors'])->toBe([])
		->and($result['plan']->actions)->toBe([])
		->and(hpcsched_maint_writes())->toBe([]);

	array_shift($GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node ']);
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section'][0]['records'] = 1;
	// Even a unique match is only a proposal until an administrator confirms it.
	$result = hpcsched_maint_synchronizer()->apply();
	expect($result['applied'])->toBe(0)
		->and($result['plan']->warnings[0])->toContain('map-nodes --cluster=1')
		->and(hpcsched_maint_writes())->toBe([]);

	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_node_map'] = [
		['node_name' => 'gpu', 'host_id' => 11, 'match_state' => 'confirmed'],
	];
	$actions = hpcsched_maint_synchronizer()->plan()->actions;

	expect($actions)->toHaveCount(1)
		->and($actions[0]->hostId)->toBe(11);
});

it('expands bounded Slurm hostlist expressions safely', function () {
	expect(HostList::expand(''))->toBe([])
		->and(HostList::expand('n01,n02'))->toBe(['n01', 'n02'])
		->and(HostList::expand('c[01-03,07]'))->toBe(['c01', 'c02', 'c03', 'c07'])
		->and(HostList::expand('gpu[1-2]-ib[0-1]'))->toBe(['gpu1-ib0', 'gpu1-ib1', 'gpu2-ib0', 'gpu2-ib1'])
		->and(HostList::expand('huge[00001-99999]', 5))->toBe([]);

	$exact    = HostList::expandChecked('n[1-10000]');
	$overflow = HostList::expandChecked('n[1-10001]');
	$multi    = HostList::expandChecked('n[1-3],n4', 3);

	expect($exact['complete'])->toBeTrue()
		->and(count($exact['nodes']))->toBe(HostList::MAX_EXPANSION)
		->and($overflow['complete'])->toBeFalse()
		->and($multi['complete'])->toBeFalse();
});

it('plans create, update, and removal of hpcsched-managed Maint windows without touching unowned schedules', function () {
	$now = 1800000000;

	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'information_schema.TABLES' => [['c' => 2]],
		'FROM host'                 => [
			['id' => 11, 'hostname' => 'n01.example.org', 'description' => 'compute 1'],
			['id' => 12, 'hostname' => 'n02.example.org', 'description' => 'compute 2'],
			['id' => 13, 'hostname' => 'n03.example.org', 'description' => 'compute 3'],
			['id' => 14, 'hostname' => 'n04.example.org', 'description' => 'compute 4'],
		],
		'FROM plugin_hpcsched_cluster' => [[
			'id'                   => 1,
			'name'                 => 'prod',
			'poller_id'            => 1,
			'host_id'              => 100,
			'admin_state'          => 'enabled',
			'transport'            => 'commands',
			'collect_interval'     => 60,
			'slurm_conf'           => '',
			'rest_url'             => '',
			'rest_user'            => '',
			'token_file'           => '',
			'collect_reservations' => 1,
			'collect_shares'       => 1,
			'created_at'           => $now - 3600,
			'updated_at'           => $now - 3600,
		]],
		'SELECT COUNT(*) FROM plugin_hpcsched_node_map' => [['c' => 1]],
		'FROM plugin_hpcsched_node_map' => [
			['node_name' => 'n01', 'host_id' => 11, 'match_state' => NodeMatchState::Confirmed->value, 'match_tier' => 1, 'source' => 'manual'],
			['node_name' => 'n02', 'host_id' => 12, 'match_state' => 'confirmed'],
			['node_name' => 'n03', 'host_id' => 13, 'match_state' => 'confirmed'],
			['node_name' => 'n04', 'host_id' => 14, 'match_state' => 'confirmed'],
		],
		'FROM plugin_hpcsched_section' => hpcsched_maint_sections($now, 4, 1),
		'FROM plugin_hpcsched_node ' => [
			['name' => 'n01', 'hostname' => 'n01', 'address' => '10.0.0.1', 'state' => 'drained', 'raw_state' => 'IDLE+DRAIN', 'reason' => 'firmware'],
			['name' => 'n02', 'hostname' => 'n02', 'address' => '10.0.0.2', 'state' => 'idle', 'raw_state' => 'IDLE', 'reason' => ''],
			['name' => 'n03', 'hostname' => 'n03', 'address' => '10.0.0.3', 'state' => 'idle', 'raw_state' => 'IDLE', 'reason' => ''],
			['name' => 'n04', 'hostname' => 'n04', 'address' => '10.0.0.4', 'state' => 'down', 'raw_state' => 'DOWN', 'reason' => 'bad dimm'],
		],
		'FROM plugin_hpcsched_reservation' => [[
			'name'       => 'fw-upgrade',
			'start_time' => $now - 60,
			'end_time'   => $now + 7200,
			'node_list'  => 'n[03-03]',
			'flags'      => 'MAINT,SPEC_NODES',
		]],
		'SELECT (s.stime <>' => [['changed' => 1]],
		'SELECT COUNT(*) FROM plugin_hpcsched_maint_link AS existing' => [['c' => 0]],
		'SELECT l.cluster_id, l.node_name, l.host_id' => hpcsched_owned_windows(),
		'FROM plugin_hpcsched_maint_link' => [
			// n02 returned IDLE -> should be removed cleanly.
			['node_name' => 'n02', 'host_id' => 12, 'schedule_id' => 502, 'reason_kind' => 'drain', 'source_ref' => 'slurm:drain', 'start_time' => $now - 600, 'end_time' => $now + 3000],
			// n04 is still DOWN, but its window is nearing expiry -> should be updated.
			['node_name' => 'n04', 'host_id' => 14, 'schedule_id' => 504, 'reason_kind' => 'down', 'source_ref' => 'slurm:down', 'start_time' => $now - 3500, 'end_time' => $now + 100],
		],
	];

	$sync = new MaintSynchronizer(
		new ClusterRepository(false, new FixedClock($now)),
		new NodeMapRepository(false, new FixedClock($now)),
		new MaintRepository(false, new FixedClock($now)),
		new NodeMatcher(),
		new FixedClock($now),
	);

	$plan = $sync->plan();
	$byNode = [];

	foreach ($plan->actions as $action) {
		$byNode[$action->nodeName] = $action;
	}

	expect($plan->maintAvailable)->toBeTrue()
		->and($plan->warnings[0])->toContain('Collection alone does not renew maintenance')
		->and(array_keys($byNode))->toEqualCanonicalizing(['n01', 'n02', 'n03', 'n04'])
		->and($byNode['n01']->operation)->toBe('create')
		->and($byNode['n01']->reasonKind)->toBe('drain')
		->and($byNode['n01']->hostId)->toBe(11)
		->and($byNode['n02']->operation)->toBe('remove')
		->and($byNode['n02']->scheduleId)->toBe(502)
		->and($byNode['n03']->operation)->toBe('create')
		->and($byNode['n03']->reasonKind)->toBe('reservation')
		->and($byNode['n03']->sourceRef)->toBe('fw-upgrade')
		->and($byNode['n03']->endTime)->toBe($now + MaintSynchronizer::DEFAULT_DRAIN_HORIZON)
		->and($byNode['n04']->operation)->toBe('update')
		->and($byNode['n04']->scheduleId)->toBe(504);

	$result = $sync->apply();
	$sqls   = array_column($GLOBALS['__hpcsched_db_exec'], 'sql');

	$events = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $q): bool => str_contains($q['sql'], 'INSERT INTO plugin_hpcsched_maint_audit'));
	expect(array_column($events, 'params'))->toBe([
		['create', $now, 1, 'n01', 1],
		['remove', $now, 1, 'n02', 502],
		['create', $now, 1, 'n03', 1],
		['update', $now, 1, 'n04', 504],
	]);

	expect($result['applied'])->toBe(4)
		->and($result['errors'])->toBe([])
		->and(implode("\n", $sqls))->toContain('INSERT INTO plugin_maint_schedules')
		->and(implode("\n", $sqls))->toContain('UPDATE plugin_maint_schedules')
		->and(implode("\n", $sqls))->toContain('DELETE FROM plugin_maint_schedules');
});

it('keeps updated windows inside the reservation and the renewable horizon', function (string $reason, int $oldStart, int $oldEnd, int $end) {
	$now   = 1800000000;
	$clock = new FixedClock($now);
	$sync  = new MaintSynchronizer(
		new ClusterRepository(false, $clock), new NodeMapRepository(false, $clock),
		new MaintRepository(false, $clock), new NodeMatcher(), $clock, drainHorizon: 240,
	);

	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'information_schema.TABLES' => [['c' => 2]],
		'FROM plugin_hpcsched_cluster' => [[
			'id' => 1, 'name' => 'prod', 'admin_state' => 'enabled', 'transport' => 'commands',
			'collect_interval' => 60, 'collect_reservations' => 1,
		]],
		'FROM plugin_hpcsched_section' => hpcsched_maint_sections($now, 1, 2),
		'FROM plugin_hpcsched_node ' => [['name' => 'n01', 'state' => 'idle', 'raw_state' => 'IDLE']],
		'SELECT COUNT(*) FROM plugin_hpcsched_node_map' => [['c' => 1]],
		'FROM plugin_hpcsched_node_map' => [['node_name' => 'n01', 'host_id' => 11, 'match_state' => 'confirmed']],
		'FROM plugin_hpcsched_reservation' => [
			['name' => 'first', 'flags' => 'MAINT', 'node_list' => 'n01', 'start_time' => $now - 80, 'end_time' => $now + $end - 10],
			['name' => 'last', 'flags' => 'MAINT', 'node_list' => 'n01', 'start_time' => $now - 60, 'end_time' => $now + $end],
		],
		'SELECT (s.stime <>' => [['changed' => 1]],
		'SELECT COUNT(*) FROM plugin_hpcsched_maint_link AS existing' => [['c' => 0]],
		'SELECT l.cluster_id, l.node_name, l.host_id' => hpcsched_owned_windows(),
		'FROM plugin_hpcsched_maint_link' => [[
			'node_name' => 'n01', 'host_id' => 11, 'schedule_id' => 501, 'reason_kind' => $reason,
			'source_ref' => $reason === 'drain' ? 'slurm:drain' : 'last', 'start_time' => $now + $oldStart, 'end_time' => $now + $oldEnd,
		]],
	];

	$result = $sync->apply();
	expect($result['applied'])->toBe(1)
		->and($result['plan']->actions[0]->sourceRef)->toBe('last');

	$updates = array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $row): bool => str_starts_with($row['sql'], 'UPDATE plugin_maint_schedules'));
	expect(array_column($updates, 'params'))->toBe([[$now - 60, $now + min(240, $end), 501]]);
})->with([
	'drain becomes a short reservation' => ['drain', -1800, 1200, 90],
	'reservation starts later' => ['reservation', -180, 90, 90],
	'end shortened inside renewal margin' => ['reservation', -60, 180, 90],
	'longest reservation renews to the horizon' => ['reservation', -60, 30, 86400],
]);

function hpcsched_maint_fixture(FixedClock $clock, int $horizon = MaintSynchronizer::DEFAULT_DRAIN_HORIZON): MaintSynchronizer {
	$now   = $clock->now();
	$sync  = new MaintSynchronizer(
		new ClusterRepository(false, $clock), new NodeMapRepository(false, $clock),
		new MaintRepository(false, $clock), new NodeMatcher(), $clock, drainHorizon: $horizon,
	);

	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'information_schema.TABLES' => [['c' => 2]],
		'FROM plugin_hpcsched_cluster' => [[
			'id' => 1, 'name' => 'prod', 'admin_state' => 'enabled', 'transport' => 'commands',
			'collect_interval' => 60, 'collect_reservations' => 1,
		]],
		'FROM plugin_hpcsched_section' => hpcsched_maint_sections($now, 2, 1),
		'FROM plugin_hpcsched_node ' => [
			['name' => 'n01', 'state' => 'drained', 'raw_state' => 'IDLE+DRAIN'],
			['name' => 'n02', 'state' => 'idle', 'raw_state' => 'IDLE'],
		],
		'SELECT COUNT(*) FROM plugin_hpcsched_node_map' => [['c' => 1]],
		'FROM plugin_hpcsched_node_map' => [
			['node_name' => 'n01', 'host_id' => 11, 'match_state' => 'confirmed'],
			['node_name' => 'n02', 'host_id' => 12, 'match_state' => 'confirmed'],
		],
		'FROM plugin_hpcsched_reservation' => [[
			'name' => 'upgrade', 'flags' => 'MAINT', 'node_list' => 'n02', 'start_time' => $now - 60, 'end_time' => $now + 300,
		]],
		'SELECT (s.stime <>' => [['changed' => 1]],
		'SELECT COUNT(*) FROM plugin_hpcsched_maint_link AS existing' => [['c' => 0]],
		'SELECT l.cluster_id, l.node_name, l.host_id' => hpcsched_owned_windows(),
		'FROM plugin_hpcsched_maint_link' => [[
			'node_name' => 'n01', 'host_id' => 11, 'schedule_id' => 501, 'reason_kind' => 'drain',
			'source_ref' => 'slurm:drain', 'start_time' => $now - 3500, 'end_time' => $now + 100,
		]],
	];

	return $sync;
}

it('applies the selected states without filtering active reservations', function (string $states, array $expected) {
	$now = time();
	hpcsched_maint_fixture(new FixedClock($now));
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_section'] = hpcsched_maint_sections($now, 5, 1);
	$rows['FROM plugin_hpcsched_reservation'][0]['end_time'] = $now + 7200;
	$rows['FROM plugin_hpcsched_maint_link'] = [];
	$rows['FROM plugin_hpcsched_node '] = [
		['name' => 'n01', 'state' => 'drained', 'raw_state' => 'IDLE+DRAIN'],
		['name' => 'n02', 'state' => 'down', 'raw_state' => 'DOWN+DRAIN'],
		['name' => 'n03', 'state' => 'down', 'raw_state' => 'DOWN'],
		['name' => 'n04', 'state' => 'draining', 'raw_state' => 'ALLOCATED+DRAIN'],
		['name' => 'n05', 'state' => 'drained', 'raw_state' => 'DOWN+DRAIN'],
	];
	foreach ([3, 4, 5] as $id) {
		$rows['FROM plugin_hpcsched_node_map'][] = ['node_name' => 'n0' . $id, 'host_id' => 10 + $id, 'match_state' => 'confirmed'];
	}

	$sync = hpcsched_maint_synchronizer($states);
	$plan = $sync->plan(1);
	expect(array_column($plan->actions, 'reasonKind', 'nodeName'))->toBe($expected)
		->and($plan->warnings[0])->toContain('sync-maint --apply --cluster=1 --states=' . $states)
		->and(hpcsched_maint_writes())->toBe([]);

	$result = $sync->apply(1);
	expect($result['errors'])->toBe([])
		->and($result['applied'])->toBe(count($expected))
		->and(array_column($result['plan']->actions, 'reasonKind', 'nodeName'))->toBe($expected);
})->with([
	['drain', ['n01' => 'drain', 'n02' => 'reservation', 'n04' => 'drain']],
	['down', ['n02' => 'reservation', 'n03' => 'down', 'n05' => 'down']],
	['drain,down', ['n01' => 'drain', 'n02' => 'reservation', 'n03' => 'down', 'n04' => 'drain', 'n05' => 'down']],
	['none', ['n02' => 'reservation']],
]);

it('requires a drain flag for explicit maintenance even when FAIL looks drained', function (string $raw, ?string $states, bool $eligible) {
	$now = time();
	hpcsched_maint_fixture(new FixedClock($now));
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_node '][0] = ['name' => 'n01', 'state' => NodeState::fromFlags(explode('+', $raw))->value, 'raw_state' => $raw];
	$rows['FROM plugin_hpcsched_reservation'][0]['end_time'] = $now + 7200;
	$rows['FROM plugin_hpcsched_maint_link'] = [];

	$sync = $states === null ? hpcsched_maint_synchronizer() : hpcsched_maint_synchronizer($states);
	$plan = $sync->plan(1);
	$repeat = 'sync-maint --apply --cluster=1' . ($states === null ? '' : ' --states=' . $states) . ' before expiry';
	$expected = $eligible ? ['n01' => 'drain', 'n02' => 'reservation'] : ['n02' => 'reservation'];

	expect(array_column($plan->actions, 'reasonKind', 'nodeName'))->toBe($expected)
		->and($plan->warnings[0])->toContain($repeat);
	$result = $sync->apply(1);
	expect($result['errors'])->toBe([])
		->and($result['applied'])->toBe(count($expected))
		->and(array_column($result['plan']->actions, 'reasonKind', 'nodeName'))->toBe($expected);
})->with([
	['IDLE+FAIL', 'drain', false],
	['ALLOCATED+FAIL', 'drain', false],
	['IDLE+FAIL', 'drain,down', false],
	['IDLE+FAIL+DRAIN', 'drain', true],
	['ALLOCATED+FAIL+DRAIN', 'drain,down', true],
	['IDLE+FAIL', null, true],
	['ALLOCATED+FAIL', null, true],
]);

it('ends excluded windows only for confirmed devices on a current snapshot', function () {
	hpcsched_maint_fixture(new FixedClock(time()));
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$sync = hpcsched_maint_synchronizer('drain');
	$rows['FROM plugin_hpcsched_node '][0] = ['name' => 'n01', 'state' => 'down', 'raw_state' => 'DOWN+DRAIN'];
	$rows['FROM plugin_hpcsched_node_map'][1]['match_state'] = 'proposed';
	$rows['FROM plugin_hpcsched_section'][0]['state'] = 'failed';
	expect($sync->apply(1)['applied'])->toBe(0);

	$rows['FROM plugin_hpcsched_section'][0]['state'] = 'completed';
	$rows['FROM plugin_hpcsched_node_map'][0]['match_state'] = 'proposed';
	expect($sync->apply(1)['applied'])->toBe(0)
		->and(hpcsched_maint_writes())->toBe([]);

	$rows['FROM plugin_hpcsched_node_map'][0]['match_state'] = 'confirmed';
	$result = $sync->apply(1);
	expect($result['applied'])->toBe(1)
		->and(array_column($result['plan']->actions, 'operation', 'scheduleId'))->toBe([501 => 'remove']);
});

it('rejects unsupported maintenance states before planning', function (string $states) {
	expect(fn () => hpcsched_maint_synchronizer($states))->toThrow(InvalidArgumentException::class);
})->with(['', 'DRAIN', 'drain,', 'drain,down,', 'down,drain', 'down,down', 'drain, down', 'none,down', 'all']);

it('leaves unconfirmed windows to expire and skips reservation proposals', function (string $state) {
	$sync = hpcsched_maint_fixture(new FixedClock(1800000000));
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	foreach ($rows['FROM plugin_hpcsched_node_map'] as $i => $mapping) {
		$rows['FROM plugin_hpcsched_node_map'][$i]['match_state'] = $state;
	}
	$rows['FROM host'] = [
		['id' => 11, 'hostname' => 'n01', 'description' => 'node 1'],
		['id' => 12, 'hostname' => 'n02', 'description' => 'node 2'],
	];

	$result = $sync->apply();
	expect($result['applied'])->toBe(0)
		->and($result['plan']->actions)->toBe([])
		->and($result['plan']->warnings[0])->toContain('map-nodes --cluster=1')
		->and(hpcsched_maint_writes())->toBe([]);

	$rows['FROM plugin_hpcsched_node '][0] = ['name' => 'n01', 'state' => 'idle', 'raw_state' => 'IDLE'];
	expect($sync->plan()->actions)->toBe([]);

	$rows['FROM plugin_hpcsched_node '] = [];
	$rows['FROM plugin_hpcsched_section'] = hpcsched_maint_sections(1800000000, 0, 1);
	expect($sync->apply()['applied'])->toBe(0)
		->and(hpcsched_maint_writes())->toBe([]);
})->with(['proposed', 'ambiguous', 'unmatched']);

it('rejects changes if confirmation is lost between preview and the locked write', function () {
	$sync = hpcsched_maint_fixture(new FixedClock(1800000000));
	$GLOBALS['__hpcsched_db_rows']['SELECT COUNT(*) FROM plugin_hpcsched_node_map'] = [['c' => 0]];
	$outcome = $sync->apply();

	expect(array_column($outcome['plan']->actions, 'operation'))->toBe(['update', 'create'])
		->and($outcome['applied'])->toBe(0)
		->and($outcome['errors'])->toHaveCount(2)
		->and(hpcsched_maint_writes())->toBe([]);
});

it('refuses maintenance writes when the snapshot changes before the action', function (string $change) {
	$now  = 1800000000;
	$sync = hpcsched_maint_fixture(new FixedClock($now));
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_node_map'][] = ['node_name' => 'gone', 'host_id' => 13, 'match_state' => 'confirmed'];
	$rows['FROM plugin_hpcsched_maint_link'][] = [
		'node_name' => 'gone', 'host_id' => 13, 'schedule_id' => 503, 'reason_kind' => 'drain',
		'source_ref' => 'slurm:drain', 'start_time' => $now - 90, 'end_time' => $now + 300,
	];

	if ($change === 'revoked confirmation') {
		$rows['SELECT COUNT(*) FROM plugin_hpcsched_node_map'] = [['c' => 0]];
	} elseif ($change === 'failed lock read') {
		$rows = ['FROM plugin_hpcsched_section WHERE cluster_id = ? FOR UPDATE' => false] + $rows;
	} elseif ($change === 'controller') {
		$current = $rows['FROM plugin_hpcsched_cluster'];
		$current[0]['updated_at'] = $now + 1;
		$rows = ['FROM plugin_hpcsched_cluster WHERE id = ? FOR UPDATE' => $current] + $rows;
	} else {
		$current = hpcsched_maint_sections($now, 2, 1);
		$current[$change === 'nodes' ? 0 : 1]['observed_at']++;
		$rows = ['FROM plugin_hpcsched_section WHERE cluster_id = ? FOR UPDATE' => $current] + $rows;
	}

	$outcome = $sync->apply();
	expect(array_column($outcome['plan']->actions, 'operation'))->toBe(['update', 'create', 'remove'])
		->and($outcome['applied'])->toBe(0)
		->and($outcome['errors'])->not->toBeEmpty()
		->and(hpcsched_maint_writes())->toBe([]);

	$sql = array_column($GLOBALS['__hpcsched_db_exec'], 'sql');
	expect(array_count_values($sql)['ROLLBACK'])->toBe(array_count_values($sql)['BEGIN'])
		->and($sql)->not->toContain('COMMIT');
})->with(['controller', 'nodes', 'reservations', 'failed lock read', 'revoked confirmation']);

it('refuses a plan if a consistent scheduler snapshot cannot be read', function () {
	$sync = hpcsched_maint_fixture(new FixedClock(1800000000));
	$GLOBALS['__hpcsched_db_fail'] = ['SET TRANSACTION'];

	try {
		$outcome = $sync->apply();
		expect($outcome['applied'])->toBe(0)
			->and($outcome['errors'][0])->toContain('snapshot')
			->and($outcome['plan']->actions)->toBe([])
			->and(hpcsched_maint_writes())->toBe([]);
	} finally {
		$GLOBALS['__hpcsched_db_fail'] = [];
	}
});

it('rolls back a failed section read during planning', function () {
	$sync = hpcsched_maint_fixture(new FixedClock(1800000000));
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section'] = false;

	$outcome = $sync->apply();
	expect($outcome['applied'])->toBe(0)
		->and($outcome['errors'][0])->toContain('snapshot')
		->and(hpcsched_maint_writes())->toBe([])
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toContain('ROLLBACK');
});

it('discards a plan if the transaction ends during the read', function () {
	$sync = hpcsched_maint_fixture(new FixedClock(1800000000));
	$GLOBALS['__hpcsched_in_tx'] = [0, 0];

	try {
		$outcome = $sync->apply();
		expect($outcome['applied'])->toBe(0)
			->and($outcome['errors'][0])->toContain('snapshot')
			->and(hpcsched_maint_writes())->toBe([]);
	} finally {
		$GLOBALS['__hpcsched_in_tx'] = [];
	}
});

function hpcsched_maint_writes(): array {
	return array_values(array_diff(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'), [
		'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'BEGIN', 'COMMIT', 'ROLLBACK',
	]));
}

it('rolls back each schedule change when the audit insert fails', function () {
	$clock = new FixedClock(1800000000);
	$sync  = hpcsched_maint_fixture($clock);
	$rows  = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_maint_link'][] = [
		'node_name' => 'gone', 'host_id' => 13, 'schedule_id' => 503, 'reason_kind' => 'down',
		'source_ref' => 'slurm:down', 'start_time' => $clock->now() - 100, 'end_time' => $clock->now() + 300,
	];
	$rows['FROM plugin_hpcsched_node_map'][] = ['node_name' => 'gone', 'host_id' => 13, 'match_state' => 'confirmed'];
	$GLOBALS['__hpcsched_db_fail'] = ['INSERT INTO plugin_hpcsched_maint_audit'];
	try {
		$result = $sync->apply();
		$sqls = array_column($GLOBALS['__hpcsched_db_exec'], 'sql');
		expect(array_column($result['plan']->actions, 'operation'))->toBe(['update', 'create', 'remove'])
			->and($result['applied'])->toBe(0)
			->and($result['errors'])->toHaveCount(3)
			->and(substr_count(implode("\n", $sqls), 'INSERT INTO plugin_hpcsched_maint_audit'))->toBe(3)
			->and(array_count_values($sqls)['ROLLBACK'])->toBe(4)
			->and($sqls)->not->toContain('COMMIT');
	} finally {
		$GLOBALS['__hpcsched_db_fail'] = [];
	}
});

it('respects a short drain horizon when a reservation ends', function () {
	$now  = 1800000000;
	$sync = hpcsched_maint_fixture(new FixedClock($now), 240);
	$link = &$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_maint_link'][0];
	$link['reason_kind'] = 'reservation';
	$link['source_ref']  = 'upgrade';

	$plan = $sync->plan();
	expect($plan->actions[0]->operation)->toBe('update')
		->and($plan->actions[0]->sourceRef)->toBe('slurm:drain')
		->and($plan->actions[0]->endTime)->toBe($now + 240);
});

it('does not rewrite a long reservation just because its renewal horizon moved', function () {
	$now   = 1800000000;
	$clock = new FixedClock($now);
	$sync  = hpcsched_maint_fixture($clock);
	$rows  = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_maint_link'][0]['end_time'] = $now + 3600;
	$rows['FROM plugin_hpcsched_reservation'][0]['end_time'] = $now + 86400;
	$rows['FROM plugin_hpcsched_maint_link'][] = [
		'node_name' => 'n02', 'host_id' => 12, 'schedule_id' => 502, 'reason_kind' => 'reservation',
		'source_ref' => 'upgrade', 'start_time' => $now - 60, 'end_time' => $now + 3600,
	];

	$clock->advance(1);
	$replay = $sync->apply();
	expect($replay['plan']->warnings[0])->toContain('sync-maint --apply')
		->and($replay['applied'])->toBe(0)
		->and(hpcsched_maint_writes())->toBe([]);

	$clock->advance(3100);
	expect($sync->plan()->actions)->toBe([]);
	$rows['FROM plugin_hpcsched_section'] = hpcsched_maint_sections($clock->now(), 2, 1);
	$plan = $sync->plan();
	expect(array_column($plan->actions, 'operation'))->toBe(['update', 'update'])
		->and($plan->actions[1]->endTime)->toBe($clock->now() + 3600);
});

it('distinguishes lost rows from a cancelled reservation and an empty cluster', function () {
	$now  = 1800000000;
	$sync = hpcsched_maint_fixture(new FixedClock($now));
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_maint_link'][] = [
		'node_name' => 'n02', 'host_id' => 12, 'schedule_id' => 502, 'reason_kind' => 'reservation',
		'source_ref' => 'upgrade', 'start_time' => $now - 60, 'end_time' => $now + 300,
	];

	// A 304 refreshes the section observation without re-ingesting the rows.
	$rows['FROM plugin_hpcsched_section'][0]['ingested_at'] = $now - 86400;
	expect(array_column($sync->plan()->actions, 'operation'))->toBe(['update']);

	$rows['FROM plugin_hpcsched_reservation'] = [];
	expect($sync->apply()['applied'])->toBe(0)
		->and(hpcsched_maint_writes())->toBe([]);

	$rows['FROM plugin_hpcsched_section'] = hpcsched_maint_sections($now, 2, 0);
	$plan = $sync->plan();
	expect(array_column($plan->actions, 'operation'))->toBe(['update', 'remove'])
		->and($plan->actions[1]->scheduleId)->toBe(502);

	$rows['FROM plugin_hpcsched_node '] = [];
	expect($sync->apply()['applied'])->toBe(0)
		->and(hpcsched_maint_writes())->toBe([]);

	$rows['FROM plugin_hpcsched_section'] = hpcsched_maint_sections($now, 0, 0);
	expect(array_column($sync->plan()->actions, 'operation'))->toBe(['remove', 'remove']);
});

it('leaves owned windows to expire when the maintenance snapshot is unusable', function (string $state, int $age, int $section) {
	$now      = 1800000000;
	$clock    = new FixedClock($now);
	$sync     = hpcsched_maint_fixture($clock);
	$sections = &$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section'];
	if ($state === 'missing') {
		unset($sections[$section]);
	} elseif ($state === 'incomplete') {
		$sections[$section]['records']++;
	} elseif ($state === 'edited') {
		$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_cluster'][0]['updated_at'] = $now - 10;
		$sections[$section]['observed_at'] = $now - $age;
	} else {
		$sections[$section]['state'] = $state;
		$sections[$section]['observed_at'] = $now - $age;
	}

	$result = $sync->apply();
	expect($result['applied'])->toBe(0)
		->and($result['plan']->actions)->toBe([])
		->and($result['plan']->warnings[0])->toContain($section === 0 ? 'nodes' : 'reservations')
		->and(hpcsched_maint_writes())->toBe([]);

	// A completed section is still usable at exactly three intervals.
	$sections = hpcsched_maint_sections($now, 2, 1);
	$clock->advance(180);
	$plan = $sync->plan();
	expect(array_column($plan->actions, 'operation'))->toBe(['update', 'create'])
		->and(hpcsched_maint_writes())->toBe([]);

	// Apply rechecks freshness even when the preview was usable.
	$clock->advance(1);
	expect($sync->apply()['applied'])->toBe(0)
		->and(hpcsched_maint_writes())->toBe([]);
})->with([
	'stopped reader' => ['completed', 181, 0],
	'failed nodes with retained rows' => ['failed', 10, 0],
	'missing nodes metadata' => ['missing', 0, 0],
	'future nodes' => ['completed', -121, 0],
	'stale reservations' => ['completed', 181, 1],
	'partial nodes' => ['incomplete', 0, 0],
	'partial reservations' => ['incomplete', 0, 1],
	'nodes at controller edit' => ['edited', 10, 0],
	'reservations before controller edit' => ['edited', 11, 1],
]);

it('uses the poller interval for nodes and ignores old rows from disabled reservation collection', function () {
	$now = time();
	$GLOBALS['__hpcsched_db_rows'] = [
		'information_schema.TABLES' => [['c' => 2]],
		'FROM plugin_hpcsched_cluster' => [[
			'id' => 1, 'name' => 'prod', 'admin_state' => 'enabled', 'transport' => 'commands',
			'collect_interval' => 60, 'collect_reservations' => 0,
		]],
		'FROM plugin_hpcsched_section' => [hpcsched_maint_sections($now - 450, 1, 0)[0]],
		'FROM plugin_hpcsched_node ' => [['name' => 'n01', 'state' => 'drained', 'raw_state' => 'IDLE+DRAIN']],
		'SELECT COUNT(*) FROM plugin_hpcsched_node_map' => [['c' => 1]],
		'FROM plugin_hpcsched_node_map' => [['node_name' => 'n01', 'host_id' => 11, 'match_state' => 'confirmed']],
		'FROM plugin_hpcsched_reservation' => [[
			'name' => 'old', 'flags' => 'MAINT', 'node_list' => 'n01', 'start_time' => $now - 3600, 'end_time' => $now + 300,
		]],
	];

	$options = $GLOBALS['__hpcsched_options'];
	try {
		$GLOBALS['__hpcsched_options']['poller_interval'] = '300';
		$plan = hpcsched_maint_synchronizer()->plan();
		expect($plan->warnings)->toBe([])
			->and(array_column($plan->actions, 'reasonKind'))->toBe(['drain']);
	} finally {
		$GLOBALS['__hpcsched_options'] = $options;
	}
});

it('refuses Maint sync apply cleanly when Cacti Maint plugin tables are absent', function () {
	$now = 1800000000;

	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'information_schema.TABLES'    => [['c' => 0]],
		'FROM host'                    => [],
		'FROM plugin_hpcsched_cluster' => [],
	];

	$sync = new MaintSynchronizer(
		new ClusterRepository(false, new FixedClock($now)),
		new NodeMapRepository(false, new FixedClock($now)),
		new MaintRepository(false, new FixedClock($now)),
		new NodeMatcher(),
		new FixedClock($now),
	);

	$applied = $sync->apply();

	expect($applied['applied'])->toBe(0)
		->and($applied['errors'])->not->toBeEmpty()
		->and(hpcsched_maint_writes())->toBe([]);
});

it('aggregates account-level fair-share summaries without exposing user rows', function () {
	$summary = ShareSummary::fromRecords(1, [
		new ShareRecord('physics', 'batch', 'root', 2500.0, 0.5, 0.45, 0.72, 0.8),
		new ShareRecord('chem', 'gpu', 'root', 1000.0, 0.25, 0.20, 0.91, 0.9),
		new ShareRecord('bio', 'batch', 'root', 500.0, 0.25, 0.10, 0.50, 0.6),
	], 2);

	expect($summary->accountCount)->toBe(3)
		->and($summary->partitionCount)->toBe(2)
		->and($summary->totalRawUsage)->toBe(4000.0)
		->and($summary->totalEffectiveUsage)->toBe(0.75)
		->and($summary->minFairshareFactor)->toBe(0.5)
		->and($summary->maxFairshareFactor)->toBe(0.91)
		->and(count($summary->topAccounts))->toBe(2)
		->and($summary->topAccounts[0]['account'])->toBe('physics')
		->and($summary->topAccounts[1]['account'])->toBe('chem');
});

it('replicates only remote-poller cluster metadata and strips token_file references', function () {
	$GLOBALS['__hpcsched_db_reads'] = [];
	$GLOBALS['__hpcsched_db_rows']  = [
		'FROM plugin_hpcsched_cluster WHERE poller_id = ?' => [[
			'id'         => 2,
			'name'       => 'remote-hpc',
			'poller_id'  => 2,
			'token_file' => '',
		]],
	];

	$repo = new ReplicatorRepository(false);

	expect($repo->clustersForPoller(1))->toBe([]);

	$rows = $repo->clustersForPoller(2);

	expect($rows)->toHaveCount(1)
		->and($rows[0]['token_file'])->toBe('')
		->and($GLOBALS['__hpcsched_db_reads'][0])->toContain("'' AS token_file");

	// Stale remote cluster pruning deletes removed rows without touching active rows.
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'information_schema.TABLES' => [['c' => 1]],
	];
	expect($repo->pruneStaleRemoteClusters([2, 3]))->toBeTrue()
		->and($GLOBALS['__hpcsched_db_exec'][0]['sql'])->toContain('DELETE FROM plugin_hpcsched_cluster WHERE id NOT IN (?, ?)')
		->and($GLOBALS['__hpcsched_db_exec'][0]['params'])->toBe([2, 3]);

	$GLOBALS['__hpcsched_db_exec'] = [];
	expect($repo->pruneStaleRemoteClusters([]))->toBeTrue()
		->and($GLOBALS['__hpcsched_db_exec'][0]['sql'])->toBe('DELETE FROM plugin_hpcsched_cluster');

	// Verify hpcsched_replicate_out uses update mode with token_file excluded.
	if (!function_exists('replicate_out_table')) {
		/**
		 * @param mixed                  $db_conn
		 * @param list<array<mixed>>     $data
		 * @param string                 $table
		 * @param int                    $remote_poller_id
		 * @param bool                   $truncate
		 * @param mixed                  $exclude
		 */
		function replicate_out_table($db_conn, array &$data, string $table, int $remote_poller_id, bool $truncate = true, $exclude = false): void {
			$GLOBALS['__hpcsched_replicate_calls'][] = [
				'table'     => $table,
				'poller_id' => $remote_poller_id,
				'truncate'  => $truncate,
				'exclude'   => $exclude,
				'rows'      => $data,
			];
		}
	}

	$GLOBALS['__hpcsched_replicate_calls'] = [];
	$GLOBALS['__hpcsched_db_rows']         = [
		'FROM plugin_hpcsched_cluster WHERE poller_id = ?' => [[
			'id'         => 2,
			'name'       => 'remote-hpc',
			'poller_id'  => 2,
			'token_file' => '',
		]],
	];

	hpcsched_replicate_out(['remote_poller_id' => 2, 'rcnn_id' => 'stub-conn']);

	expect($GLOBALS['__hpcsched_replicate_calls'])->toHaveCount(1)
		->and($GLOBALS['__hpcsched_replicate_calls'][0]['table'])->toBe('plugin_hpcsched_cluster')
		->and($GLOBALS['__hpcsched_replicate_calls'][0]['truncate'])->toBeFalse()
		->and($GLOBALS['__hpcsched_replicate_calls'][0]['exclude'])->toBe(['token_file']);
});

it('handles future reservations, ambiguous idle removals, host remapping, and incomplete hostlists safely', function () {
	$now = 1800000000;

	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_fail'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'information_schema.TABLES' => [['c' => 2]],
		'FROM host'                 => [
			['id' => 10, 'hostname' => 'n01.example.org', 'description' => 'old host'],
			['id' => 20, 'hostname' => 'n01-new.example.org', 'description' => 'new host'],
			// Ambiguous short-label match for n02 (two devices share short label n02).
			['id' => 21, 'hostname' => 'n02.a.example.org', 'description' => 'ambig a'],
			['id' => 22, 'hostname' => 'n02.b.example.org', 'description' => 'ambig b'],
			['id' => 30, 'hostname' => 'n03.example.org', 'description' => 'down node'],
		],
		'FROM plugin_hpcsched_cluster' => [[
			'id'                   => 1,
			'name'                 => 'prod',
			'poller_id'            => 1,
			'host_id'              => 100,
			'admin_state'          => 'enabled',
			'transport'            => 'commands',
			'collect_interval'     => 60,
			'slurm_conf'           => '',
			'rest_url'             => '',
			'rest_user'            => '',
			'token_file'           => '',
			'collect_reservations' => 1,
			'collect_shares'       => 1,
			'created_at'           => $now - 3600,
			'updated_at'           => $now - 3600,
		]],
		'SELECT COUNT(*) FROM plugin_hpcsched_node_map' => [['c' => 1]],
		'FROM plugin_hpcsched_node_map' => [
			// Confirmed mapping moved from host 10 to host 20.
			['node_name' => 'n01', 'host_id' => 20, 'match_state' => NodeMatchState::Confirmed->value, 'match_tier' => 1, 'source' => 'manual'],
			['node_name' => 'n02', 'host_id' => 21, 'match_state' => 'confirmed'],
			['node_name' => 'n03', 'host_id' => 22, 'match_state' => 'confirmed'],
		],
		'FROM plugin_hpcsched_section' => hpcsched_maint_sections($now, 3, 1),
		'FROM plugin_hpcsched_node ' => [
			['name' => 'n01', 'hostname' => 'n01', 'address' => '10.0.0.1', 'state' => 'down', 'raw_state' => 'DOWN', 'reason' => 'dimm'],
			['name' => 'n02', 'hostname' => 'n02', 'address' => '10.0.0.2', 'state' => 'idle', 'raw_state' => 'IDLE', 'reason' => ''],
			['name' => 'n03', 'hostname' => 'n03', 'address' => '10.0.0.3', 'state' => 'down', 'raw_state' => 'DOWN', 'reason' => 'fan'],
		],
		'FROM plugin_hpcsched_reservation' => [[
			// Future reservation must NOT override current DOWN maintenance on n03.
			'name'       => 'future-maint',
			'start_time' => $now + 5000,
			'end_time'   => $now + 8000,
			'node_list'  => 'n03',
			'flags'      => 'MAINT,SPEC_NODES',
		]],
		'SELECT (s.stime <>' => [['changed' => 1]],
		'SELECT COUNT(*) FROM plugin_hpcsched_maint_link AS existing' => [['c' => 0]],
		'SELECT l.cluster_id, l.node_name, l.host_id' => hpcsched_owned_windows(),
		'FROM plugin_hpcsched_maint_link' => [
			['node_name' => 'n01', 'host_id' => 10, 'schedule_id' => 601, 'reason_kind' => 'down', 'source_ref' => 'slurm:down', 'start_time' => $now - 100, 'end_time' => $now + 3500],
			['node_name' => 'n02', 'host_id' => 21, 'schedule_id' => 602, 'reason_kind' => 'drain', 'source_ref' => 'slurm:drain', 'start_time' => $now - 600, 'end_time' => $now + 3000],
		],
	];

	$sync = new MaintSynchronizer(
		new ClusterRepository(false, new FixedClock($now)),
		new NodeMapRepository(false, new FixedClock($now)),
		new MaintRepository(false, new FixedClock($now)),
		new NodeMatcher(),
		new FixedClock($now),
	);

	$plan   = $sync->plan();
	$byNode = [];

	foreach ($plan->actions as $action) {
		$byNode[$action->nodeName] = $action;
	}

	expect(array_keys($byNode))->toEqualCanonicalizing(['n01', 'n02', 'n03'])
		->and($byNode['n01']->operation)->toBe('update')
		->and($byNode['n01']->hostId)->toBe(20)
		->and($byNode['n02']->operation)->toBe('remove')
		->and($byNode['n02']->hostId)->toBe(21)
		->and($byNode['n02']->scheduleId)->toBe(602)
		->and($byNode['n03']->operation)->toBe('create')
		->and($byNode['n03']->reasonKind)->toBe('down')
		->and($byNode['n03']->startTime)->toBe($now);

	// Apply moves plugin_maint_hosts.host and plugin_hpcsched_maint_link.host_id atomically.
	$applied = $sync->apply();
	$sqls    = implode("\n", array_column($GLOBALS['__hpcsched_db_exec'], 'sql'));
	expect($applied['errors'])->toBe([])
		->and($sqls)->toContain('UPDATE plugin_maint_hosts SET host = ? WHERE type = 1 AND schedule = ?')
		->and($sqls)->toContain('UPDATE plugin_hpcsched_maint_link SET host_id = ?');

	// Incomplete hostlist expansion (> 10000 nodes) skips changes for that cluster and emits warning.
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_reservation'] = [[
		'name'       => 'huge-maint',
		'start_time' => $now - 60,
		'end_time'   => $now + 3600,
		'node_list'  => 'n[1-10001]',
		'flags'      => 'MAINT,SPEC_NODES',
	]];

	$incompletePlan = $sync->plan();
	expect($incompletePlan->actions)->toBe([])
		->and($incompletePlan->warnings)->not->toBeEmpty();
});

it('creates a schedule only when the full node identity fits the Maint name', function (string $name, bool $valid) {
	$repo = new MaintRepository(false, new FixedClock(1800000000));
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'SELECT COUNT(*) FROM plugin_hpcsched_maint_link AS existing' => [['c' => 0]],
	];
	$action = new Somethingwithproof\Hpcsched\MaintAction('create', 1, $name, 10, 'down', 'slurm:down', 1800000000, 1800003600);

	expect($repo->createSchedule($action, "hpcsched:1:$name (down)"))->toBe($valid ? 1 : 0);
	if ($valid) {
		$stored = $GLOBALS['__hpcsched_db_exec'][2]['params'][0];
		expect($stored)->toBe("hpcsched:1:$name");
	} else {
		expect(hpcsched_maint_writes())->toBe([]);
	}
})->with([
	'only the suffix truncated' => ['n' . str_repeat('é', 58), true],
	'truncated node' => [str_repeat('é', 64), false],
]);

it('rejects a second create if the first apply already claimed the node', function () {
	$repo = new MaintRepository(false, new FixedClock(1800000000));
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'SELECT COUNT(*) FROM plugin_hpcsched_maint_link AS existing' => [['c' => 1]],
	];
	$action = new Somethingwithproof\Hpcsched\MaintAction('create', 1, 'n01', 10, 'down', 'slurm:down', 1800000000, 1800003600);

	expect($repo->createSchedule($action, 'hpcsched:1:n01 (down)'))->toBe(0)
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toBe([
			'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'BEGIN', 'ROLLBACK',
		]);
});

it('rolls back a reused schedule ID with a surviving owner or attachment', function (string $reference) {
	$repo = new MaintRepository(false, new FixedClock(1800000000));
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		$reference => [['c' => 1]],
		'SELECT COUNT(*) FROM plugin_hpcsched_maint_link AS existing' => [['c' => 0]],
	];
	$action = new Somethingwithproof\Hpcsched\MaintAction('create', 1, 'n01', 10, 'down', 'slurm:down', 1800000000, 1800003600);

	expect($repo->createSchedule($action, 'hpcsched:1:n01 (down)'))->toBe(0)
		->and(hpcsched_maint_writes())->toHaveCount(1)
		->and(hpcsched_maint_writes()[0])->toContain('INSERT INTO plugin_maint_schedules')
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toContain('ROLLBACK')->not->toContain('COMMIT');
})->with(['WHERE schedule_id = ? FOR UPDATE', 'WHERE schedule = ? FOR UPDATE']);

it('rejects stale updates and removals when another apply has replaced the ownership link', function () {
	$repo = new MaintRepository(false, new FixedClock(1800000000));
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		'SELECT l.cluster_id, l.node_name, l.host_id' => [],
	];

	foreach (['update', 'remove'] as $operation) {
		$action = new Somethingwithproof\Hpcsched\MaintAction($operation, 1, 'n01', 10, 'down', 'slurm:down', 1800000000, 1800003600, 500);
		expect($operation === 'update' ? $repo->updateSchedule($action) : $repo->removeSchedule($action))->toBeFalse();
	}

	expect(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toBe([
		'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'BEGIN', 'ROLLBACK',
		'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'BEGIN', 'ROLLBACK',
	]);
});

it('leaves operator edits and shared schedules untouched on update and removal', function (string $change) {
	$clock = new FixedClock(1800000000);
	hpcsched_maint_fixture($clock);
	$repo = new MaintRepository(false, $clock);
	$rows = hpcsched_owned_windows()([501]);
	match ($change) {
		'missing'     => $rows = [],
		'shared'      => $rows[] = ['host' => 12] + $rows[0],
		'other owner' => $rows[] = ['cluster_id' => 2] + $rows[0],
		'reassigned'  => $rows[0]['host'] = 12,
		'other type'  => $rows[0]['type'] = 2,
		'renamed'     => $rows[0]['name'] = 'operator',
		'disabled'    => $rows[0]['enabled'] = '',
		'recurring'   => $rows[0]['mtype'] = 2,
		'interval'    => $rows[0]['minterval'] = 60,
		'edited'      => $rows[0]['etime']++,
		'old node'    => $rows[0]['node_name'] = 'N01',
		'old cluster' => $rows[0]['cluster_id'] = 2,
	};
	$GLOBALS['__hpcsched_db_rows']['SELECT l.cluster_id, l.node_name, l.host_id'] = $rows;
	foreach (['update', 'remove'] as $operation) {
		$action = new Somethingwithproof\Hpcsched\MaintAction($operation, 1, 'n01', 11, 'drain', 'slurm:drain', 1799996500, 1800000100, 501);
		expect($operation === 'update' ? $repo->updateSchedule($action) : $repo->removeSchedule($action))->toBeFalse();
	}

	expect(hpcsched_maint_writes())->toBe([])
		->and(array_count_values(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))['ROLLBACK'])->toBe(2);
})->with(['missing', 'shared', 'other owner', 'reassigned', 'other type', 'renamed', 'disabled', 'recurring',
	'interval', 'edited', 'old node', 'old cluster']);

it('leaves an outer transaction alone', function () {
	$repo = new MaintRepository(false, new FixedClock(1800000000));
	$action = new Somethingwithproof\Hpcsched\MaintAction('remove', 1, 'n01', 11, 'drain', 'slurm:drain', 1799996500, 1800000100, 501);
	$GLOBALS['__hpcsched_db_exec'] = [];
	db_begin_transaction();

	try {
		expect($repo->removeSchedule($action))->toBeFalse()
			->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toBe(['BEGIN']);
	} finally {
		db_rollback_transaction();
	}
});

it('does not schedule floating reservations or lookalike maintenance flags', function (string $flags) {
	$sync = hpcsched_maint_fixture(new FixedClock(1800000000));
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_reservation'][0]['flags'] = $flags;

	$result = $sync->apply();
	expect($result['errors'])->toBe([])
		->and($result['applied'])->toBe(1)
		->and(array_column($result['plan']->actions, 'reasonKind', 'nodeName'))->toBe(['n01' => 'drain']);
})->with(['MAINT,TIME_FLOAT', 'TIME_FLOAT,MAINT', 'maintenance, time_float', 'TIME_FLOAT', 'NO_MAINT', 'NOTMAINT', 'MAINTENANCE_PENDING']);

it('keeps a fixed recurring window when a floating window overlaps or has an unusable hostlist', function (string $flags) {
	$now  = 1800000000;
	$sync = hpcsched_maint_fixture(new FixedClock($now));
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_section'] = hpcsched_maint_sections($now, 2, 3);
	$rows['FROM plugin_hpcsched_reservation'][0]['flags'] = $flags;

	foreach (['n02', 'n[1-10001]'] as $list) {
		$rows['FROM plugin_hpcsched_reservation'][] = [
			'name' => 'floating-' . $list, 'flags' => 'TIME_FLOAT,MAINT', 'node_list' => $list,
			'start_time' => $now - 60, 'end_time' => $now + 600,
		];
	}

	$plan = $sync->plan();
	expect($plan->actions)->toHaveCount(2)
		->and($plan->actions[1]->sourceRef)->toBe('upgrade')
		->and($plan->actions[1]->endTime)->toBe($now + 300);
})->with(['DAILY,MAINT', 'MAINTENANCE,WEEKLY', 'MAINT,NO_TIME_FLOAT']);

it('removes an owned fixed window when its reservation becomes floating', function () {
	$now  = 1800000000;
	$sync = hpcsched_maint_fixture(new FixedClock($now));
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_reservation'][0]['flags'] = 'MAINT,TIME_FLOAT';
	$rows['FROM plugin_hpcsched_maint_link'][] = [
		'node_name' => 'n02', 'host_id' => 12, 'schedule_id' => 502, 'reason_kind' => 'reservation',
		'source_ref' => 'upgrade', 'start_time' => $now - 60, 'end_time' => $now + 300,
	];

	$result = $sync->apply();
	expect($result['errors'])->toBe([])
		->and($result['applied'])->toBe(2)
		->and(array_column($result['plan']->actions, 'operation', 'nodeName'))->toBe(['n01' => 'update', 'n02' => 'remove']);
});

it('rolls back MaintRepository create and remove operations atomically on partial failure', function () {
	$clock  = new FixedClock(1800000000);
	$repo   = new MaintRepository(false, $clock);
	$action = new Somethingwithproof\Hpcsched\MaintAction('create', 1, 'n01', 10, 'down', 'slurm:down', 1800000000, 1800003600, 500);

	$GLOBALS['__hpcsched_db_rows'] = ['SELECT COUNT(*) FROM plugin_hpcsched_maint_link AS existing' => [['c' => 0]]];

	// Create failure at ownership link insert must roll back and return 0.
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_fail'] = ['INSERT INTO plugin_hpcsched_maint_link'];

	expect($repo->createSchedule($action, 'hpcsched:1:n01 (down)'))->toBe(0);
	$createSqls = array_column($GLOBALS['__hpcsched_db_exec'], 'sql');
	expect($createSqls)->toContain('BEGIN')
		->and(implode("\n", $createSqls))->toContain('INSERT INTO plugin_hpcsched_maint_link')
		->and(implode("\n", $createSqls))->not->toContain('ON DUPLICATE KEY UPDATE')
		->and($createSqls)->toContain('ROLLBACK')
		->and($createSqls)->not->toContain('COMMIT');

	$GLOBALS['__hpcsched_db_rows'] = [
		'SELECT l.cluster_id, l.node_name, l.host_id' => hpcsched_owned_windows(),
		'FROM plugin_hpcsched_maint_link' => [[
			'node_name' => 'n01', 'host_id' => 10, 'schedule_id' => 500,
			'start_time' => $action->startTime, 'end_time' => $action->endTime,
		]],
	];

	// Remove failure at plugin_maint_hosts must roll back and NOT delete ownership link.
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_fail'] = ['DELETE FROM plugin_maint_hosts'];

	expect($repo->removeSchedule($action))->toBeFalse();
	$removeSqls = array_column($GLOBALS['__hpcsched_db_exec'], 'sql');
	expect($removeSqls)->toContain('BEGIN')
		->and(implode("\n", $removeSqls))->toContain('DELETE FROM plugin_maint_hosts')
		->and($removeSqls)->toContain('ROLLBACK')
		->and(implode("\n", $removeSqls))->not->toContain('DELETE FROM plugin_hpcsched_maint_link');

	$GLOBALS['__hpcsched_db_fail'] = [];
});
