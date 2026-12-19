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

require_once dirname(__DIR__) . '/support/Scratch.php';
require_once dirname(__DIR__) . '/support/StubHttp.php';

use Somethingwithproof\Hpcsched\AdminState;
use Somethingwithproof\Hpcsched\Cluster;
use Somethingwithproof\Hpcsched\ClusterRun;
use Somethingwithproof\Hpcsched\ClusterRepository;
use Somethingwithproof\Hpcsched\CommandRunner;
use Somethingwithproof\Hpcsched\ErrorClass;
use Somethingwithproof\Hpcsched\FixedClock;
use Somethingwithproof\Hpcsched\DatabaseError;
use Somethingwithproof\Hpcsched\HttpResponse;
use Somethingwithproof\Hpcsched\Reader;
use Somethingwithproof\Hpcsched\RunOutcome;
use Somethingwithproof\Hpcsched\RunRepository;
use Somethingwithproof\Hpcsched\Scheduler;
use Somethingwithproof\Hpcsched\SectionOutcome;
use Somethingwithproof\Hpcsched\Settings;
use Somethingwithproof\Hpcsched\SlurmParser;
use Somethingwithproof\Hpcsched\Snapshot;
use Somethingwithproof\Hpcsched\SnapshotRepository;
use Somethingwithproof\Hpcsched\Tests\Scratch;
use Somethingwithproof\Hpcsched\Tests\StubHttp;
use Somethingwithproof\Hpcsched\Transport;
use Somethingwithproof\Hpcsched\Transports;

/*
 * The reader against the unit database stubs: statements are recorded, the
 * lease answers from $GLOBALS['__hpcsched_db_rows'].
 */

const HPCSCHED_LEASE = 'FROM plugin_hpcsched_run WHERE cluster_id = ? AND holder';
const HPCSCHED_PUBLICATION = 'FROM plugin_hpcsched_cluster AS c';
const HPCSCHED_NODE_COUNT = 'SELECT COUNT(*) FROM plugin_hpcsched_node WHERE cluster_id';

beforeEach(function () {
	$this->scratch = new Scratch();
	$GLOBALS['__hpcsched_log']     = [];
	$GLOBALS['__hpcsched_db_reads'] = [];
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_rows'] = [
		HPCSCHED_LEASE => [['c' => 1]],
		HPCSCHED_PUBLICATION => [['updated_at' => 0]],
		HPCSCHED_NODE_COUNT => [['c' => 8]],
	];
	$GLOBALS['__hpcsched_in_tx']   = [];
});

afterEach(function () {
	$this->scratch->remove();
	$GLOBALS['__hpcsched_db_rows'] = [];
	$GLOBALS['__hpcsched_in_tx']   = [];
});

function hpcsched_rest_cluster(Scratch $scratch): Cluster {
	return new Cluster(1, 'demo', 1, AdminState::Enabled, Transport::Rest, 60, restUrl: 'https://slurm.example.org', tokenFile: $scratch->file('token', 'opaque', 0600), reservations: true, shares: true);
}

/**
 * @param array<string, HttpResponse> $responses
 */
function hpcsched_reader_for(array $responses, FixedClock $clock): Reader {
	// Discovery's first ping, for the newest parser, answers unless a test
	// says otherwise.
	$responses += ['/ping/' => new HttpResponse(200, [], '{}')];

	return new Reader(new RunRepository(false, $clock), new SnapshotRepository(false), new Transports(Settings::fromRow(['hpcsched_token_dirs' => sys_get_temp_dir()]), new CommandRunner(), new StubHttp($responses)), $clock, 'test');
}

/**
 * @return array<string, HttpResponse>
 */
function hpcsched_fixture_responses(): array {
	$out = [];

	foreach (['jobs' => '/jobs/', 'nodes' => '/nodes/', 'partitions' => '/partitions/', 'reservations' => '/reservations/', 'shares' => '/shares'] as $section => $suffix) {
		$out[$suffix] = new HttpResponse(200, [], (string) file_get_contents(dirname(__DIR__) . "/fixtures/slurm/26.05/$section.json"));
	}

	return $out;
}

/**
 * @return list<string>
 */
function hpcsched_sql(): array {
	return array_map(fn (array $s): string => (string) preg_replace('/\s+/', ' ', $s['sql']), $GLOBALS['__hpcsched_db_exec']);
}

it('writes a whole snapshot in one transaction and records the run', function () {
	$clock = new FixedClock(100000);
	$run   = hpcsched_reader_for(hpcsched_fixture_responses(), $clock)->run(hpcsched_rest_cluster($this->scratch), 60);
	$sql   = hpcsched_sql();
	$begin = array_search('BEGIN', $sql, true);

	expect($run->outcome)->toBe(RunOutcome::Completed)
		->and($run->release)->toBe('26.05.0')
		// One discovery ping and five sections.
		->and($run->calls)->toBe(6)
		->and($run->lastSuccess)->toBe(100000)
		->and(array_count_values($sql)['BEGIN'])->toBe(1)
		->and(array_count_values($sql)['COMMIT'])->toBe(1)
		->and(in_array('ROLLBACK', $sql, true))->toBeFalse()
		->and(array_search('COMMIT', $sql, true))->toBeGreaterThan($begin);

	$counts = [];

	foreach ($GLOBALS['__hpcsched_db_exec'] as $statement) {
		if (str_starts_with($statement['sql'], 'INSERT INTO plugin_hpcsched_job_count')) {
			foreach (array_chunk($statement['params'], 8) as $row) {
				$counts[$row[1] . '/' . $row[2] . '/' . $row[3]] = $row[4];
			}
		}
	}

	expect($counts['/state/pending'])->toBe(63)
		->and($counts['/state/held'])->toBe(1)
		->and($counts['/family/assoc'])->toBe(50)
		->and($counts['batch/state/pending'])->toBe(62);

	// observed, ingested, and interval on every cached row (REQ-STATE-004).
	foreach ($GLOBALS['__hpcsched_db_exec'] as $statement) {
		if (preg_match('/^INSERT INTO plugin_hpcsched_(job_count|node|partition|reservation|share) /', $statement['sql']) === 1) {
			expect($statement['sql'])->toContain('observed_at, ingested_at, collect_interval)')
				->and(array_slice($statement['params'], -3))->toBe([100000, 100000, 60]);
		}
	}
});

it('rejects results from a delayed reader after the controller was edited', function () {
	$clock   = new FixedClock(100000);
	$cluster = new Cluster(1, 'old', 1, AdminState::Enabled, Transport::Rest, 60, restUrl: 'https://old.example.org',
		tokenFile: $this->scratch->file('token', 'opaque', 0600), updatedAt: 99990);
	// A save in the same second advances updated_at by one. The old
	// controller's collection starts later than both revisions.
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_PUBLICATION] = [['updated_at' => '99991']];
	$run = hpcsched_reader_for(hpcsched_fixture_responses(), $clock)->run($cluster, 60);

	expect($run->calls)->toBe(4)
		->and($run->outcome)->toBe(RunOutcome::Failed)
		->and($run->lastSuccess)->toBe(0)
		->and(hpcsched_sql())->toContain('ROLLBACK')
		->and(implode(' ', hpcsched_sql()))->not->toContain('COMMIT', 'DELETE FROM', 'plugin_hpcsched_section');
});

it('does not mistake a missing publication lock for the initial revision', function () {
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_PUBLICATION] = [];
	$run = hpcsched_reader_for(hpcsched_fixture_responses(), new FixedClock(100000))->run(hpcsched_rest_cluster($this->scratch), 60);

	expect($run->outcome)->toBe(RunOutcome::Failed)
		->and(hpcsched_sql())->toContain('ROLLBACK')
		->and(implode(' ', hpcsched_sql()))->not->toContain('COMMIT', 'DELETE FROM');
});

it('requires direct publishers to supply a nonzero cluster revision', function () {
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_NODE_COUNT] = [['c' => 0]];
	$repo = new SnapshotRepository(false);
	$snapshot = new Snapshot(99999, 100000, 'slurm', Transport::Commands, '', '', ['nodes' => SectionOutcome::completed(0)]);

	expect($repo->apply(1, 'test', 100000, 60, $snapshot))->toBeTrue();

	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_PUBLICATION] = [['updated_at' => 99950]];
	expect($repo->apply(1, 'test', 100000, 60, $snapshot))->toBeFalse()
		->and($repo->apply(1, 'test', 100000, 60, $snapshot, 99950))->toBeTrue();
});

it('records the persisted node and reservation counts after duplicate names collapse', function () {
	$responses = hpcsched_fixture_responses();

	foreach (['nodes', 'reservations'] as $section) {
		$path = "/$section/";
		$body = json_decode($responses[$path]->body, true, 512, JSON_THROW_ON_ERROR);
		$body[$section][] = $body[$section][0];
		$responses[$path] = new HttpResponse(200, [], json_encode($body, JSON_THROW_ON_ERROR));
	}

	// The unique keys keep one row for each name, including the repeated ones.
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_NODE_COUNT] = [['c' => '8']];
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_reservation WHERE cluster_id'] = [['c' => '2']];
	$run = hpcsched_reader_for($responses, new FixedClock(100000))->run(hpcsched_rest_cluster($this->scratch), 60);
	$counts = [];

	foreach ($GLOBALS['__hpcsched_db_exec'] as $statement) {
		if (str_starts_with($statement['sql'], 'INSERT INTO plugin_hpcsched_section')) {
			$counts[$statement['params'][1]] = $statement['params'][4];
		}
	}

	expect($run->outcome)->toBe(RunOutcome::Completed)
		->and($counts)->toBe(['jobs' => 67, 'nodes' => 8, 'partitions' => 2, 'reservations' => 2, 'shares' => 3]);
});

it('tallies the node spellings retained by the database with their complete partition lists', function (int $stored) {
	// The node table clips the partition list at 1,024 characters.
	$parts = array_map(static fn (int $i): string => 'partition' . $i, range(1, 100));
	$nodes = SlurmParser::nodes(['nodes' => [
		['name' => 'n01', 'state' => ['DOWN', 'DRAIN'], 'partitions' => ['old'], 'cpus' => 32],
		['name' => 'N01', 'state' => ['IDLE'], 'partitions' => $parts, 'cpus' => 16],
	]]);
	$snapshot = new Snapshot(99999, 100000, 'slurm', Transport::Commands, '', '', ['nodes' => SectionOutcome::completed(2)], nodes: $nodes);
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_NODE_COUNT] = [['c' => $stored]];
	$GLOBALS['__hpcsched_db_rows']['SELECT name FROM plugin_hpcsched_node WHERE cluster_id'] = [['name' => 'N01']];

	expect((new SnapshotRepository(false))->apply(1, 'test', 100000, 60, $snapshot))->toBeTrue();
	$counts = [];

	foreach ($GLOBALS['__hpcsched_db_exec'] as $statement) {
		if (str_starts_with($statement['sql'], 'INSERT INTO plugin_hpcsched_node_count ')) {
			foreach (array_chunk($statement['params'], 7) as $row) {
				$counts[$row[1]][$row[2]] = $row[3];
			}
		}
	}

	expect($counts['']['nodes_total'])->toBe($stored)
		->and($counts['']['n_idle'])->toBe(1)
		->and($counts['']['n_down'] ?? 0)->toBe($stored - 1)
		->and($counts['']['cpus_total'])->toBe($stored === 1 ? 16 : 48)
		->and($counts['old']['nodes_total'] ?? 0)->toBe($stored - 1)
		->and($counts['partition100']['n_idle'])->toBe(1);
})->with(['case insensitive' => [1], 'case sensitive' => [2]]);

it('rolls back when it cannot identify the retained nodes', function (array|false $rows) {
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_NODE_COUNT] = [['c' => 1]];
	$GLOBALS['__hpcsched_db_rows']['SELECT name FROM plugin_hpcsched_node WHERE cluster_id'] = $rows;
	$nodes = SlurmParser::nodes(['nodes' => [
		['name' => 'n01', 'state' => ['DOWN']],
		['name' => 'N01', 'state' => ['IDLE']],
	]]);
	$snapshot = new Snapshot(99999, 100000, 'slurm', Transport::Commands, '', '', ['nodes' => SectionOutcome::completed(2)], nodes: $nodes);

	expect((new SnapshotRepository(false))->apply(1, 'test', 100000, 60, $snapshot))->toBeFalse()
		->and(hpcsched_sql())->toContain('ROLLBACK')
		->and(hpcsched_sql())->not->toContain('COMMIT');
})->with(['failed read' => [false], 'incomplete read' => [[]], 'unknown name' => [[['name' => 'other']]]]);

it('rolls back a snapshot when the stored node count cannot be read', function () {
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_NODE_COUNT] = [['c' => false]];
	$run = hpcsched_reader_for(hpcsched_fixture_responses(), new FixedClock(100000))->run(hpcsched_rest_cluster($this->scratch), 60);

	expect($run->outcome)->toBe(RunOutcome::Failed)
		->and(hpcsched_sql())->toContain('ROLLBACK')
		->and(hpcsched_sql())->not->toContain('COMMIT');
});

it('keeps a failed section\'s previous rows and marks it failed', function (string $section, int $status, string $body, ErrorClass $error) {
	$responses = hpcsched_fixture_responses();
	$responses["/$section/"] = new HttpResponse($status, [], $body);
	$run = hpcsched_reader_for($responses, new FixedClock(100000))->run(hpcsched_rest_cluster($this->scratch), 60);
	$sql = hpcsched_sql();
	$table = $section === 'nodes' ? 'node' : 'reservation';

	expect($run->outcome)->toBe(RunOutcome::Partial)
		->and($run->error)->toBe($error)
		->and($run->lastSuccess)->toBe(0)
		->and($run->lastFailure)->toBe(100000)
		->and($sql)->not->toContain("DELETE FROM plugin_hpcsched_$table WHERE cluster_id = ?")
		->and(in_array('DELETE FROM plugin_hpcsched_job_count WHERE cluster_id = ?', $sql, true))->toBeTrue();

	$failed = array_values(array_filter($GLOBALS['__hpcsched_db_exec'], fn (array $s): bool => str_starts_with($s['sql'], 'INSERT INTO plugin_hpcsched_section') && $s['params'][1] === $section));

	expect($failed[0]['params'])->toBe([1, $section, 'failed', $error->value, 100000])
		->and($failed[0]['sql'])->not->toContain('observed_at');
})->with([
	'HTTP failure' => ['nodes', 500, '', ErrorClass::Failed],
	'empty object' => ['nodes', 200, '{"nodes":{}}', ErrorClass::Malformed],
	'empty objects' => ['reservations', 200, '{"reservations":{}, "errors":{}}', ErrorClass::Malformed],
	'reported error' => ['nodes', 200, '{"nodes":{},"errors":[{"error":"Access/permission denied"}]}', ErrorClass::Access],
	'numeric keys' => ['reservations', 200, '{"reservations":{"0":{"name":"other"}}}', ErrorClass::Malformed],
	'null row' => ['reservations', 200, '{"reservations":[null]}', ErrorClass::Malformed],
	'partial list' => ['nodes', 200, '{"nodes":[{"name":"n01","state":["IDLE"]},false]}', ErrorClass::Malformed],
]);

it('publishes genuinely empty lists so Maint can end windows for removed nodes and reservations', function () {
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_NODE_COUNT] = [['c' => 0]];
	$responses = hpcsched_fixture_responses();
	$responses['/nodes/'] = new HttpResponse(200, [], '{"nodes":[],"reservations":{}}');
	$responses['/reservations/'] = new HttpResponse(200, [], '{"reservations":[]}');
	$run = hpcsched_reader_for($responses, new FixedClock(100000))->run(hpcsched_rest_cluster($this->scratch), 60);

	expect($run->outcome)->toBe(RunOutcome::Completed)
		->and(hpcsched_sql())->toContain('DELETE FROM plugin_hpcsched_node WHERE cluster_id = ?', 'DELETE FROM plugin_hpcsched_reservation WHERE cluster_id = ?');
});

it('writes nothing when the transaction ends part way, leaving the previous snapshot (REQ-READ-003)', function () {
	$GLOBALS['__hpcsched_in_tx'] = [1, 1, 0];

	$run = hpcsched_reader_for(hpcsched_fixture_responses(), new FixedClock(100000))->run(hpcsched_rest_cluster($this->scratch), 60);
	$sql = hpcsched_sql();

	expect(in_array('COMMIT', $sql, true))->toBeFalse()
		->and($run->outcome)->toBe(RunOutcome::Failed)
		->and($run->error)->toBe(ErrorClass::Failed);
});

it('records a failed run and rethrows when a database read fails mid-run', function () {
	$clock = new FixedClock(100000);
	// The previous section rows cannot be read.
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section WHERE cluster_id'] = false;

	expect(fn () => hpcsched_reader_for(hpcsched_fixture_responses(), $clock)->run(hpcsched_rest_cluster($this->scratch), 60))
		->toThrow(DatabaseError::class);

	$finish = array_values(array_filter($GLOBALS['__hpcsched_db_exec'], fn (array $s): bool => str_contains($s['sql'], 'SET finished_at')));

	expect($finish)->toHaveCount(1)
		->and($finish[0]['params'])->toContain('failed')
		->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->toContain('UPDATE plugin_hpcsched_run SET lease_expires = 0 WHERE cluster_id = ? AND holder = ?');
});

it('refuses a run while another holds the lease', function () {
	$GLOBALS['__hpcsched_db_rows'] = [HPCSCHED_LEASE => [['c' => 0]]];

	hpcsched_reader_for(hpcsched_fixture_responses(), new FixedClock(100000))->run(hpcsched_rest_cluster($this->scratch), 60);

	expect(in_array('BEGIN', hpcsched_sql(), true))->toBeFalse();
});

it('backs off after a rate limit, doubling up to ten minutes', function () {
	$responses = ['/jobs/' => new HttpResponse(429, [], '')];
	$run       = hpcsched_reader_for($responses, new FixedClock(100000))->run(hpcsched_rest_cluster($this->scratch), 60);

	expect($run->backoffStep)->toBe(1)
		->and($run->backoffUntil)->toBe(100060)
		->and($run->outcome)->toBe(RunOutcome::Failed);

	$GLOBALS['__hpcsched_db_rows']['SELECT * FROM plugin_hpcsched_run WHERE cluster_id'] = [['cluster_id' => 1, 'backoff_step' => 9]];
	$run = hpcsched_reader_for($responses, new FixedClock(200000))->run(hpcsched_rest_cluster($this->scratch), 60);

	expect($run->backoffStep)->toBe(10)
		->and($run->backoffUntil)->toBe(200000 + Reader::BACKOFF_MAX);
});

it('refuses a slurmrestd host that is not on the host list and contacts nobody', function () {
	$http    = new StubHttp(hpcsched_fixture_responses());
	$clock   = new FixedClock(100000);
	$settings = Settings::fromRow(['hpcsched_token_dirs' => sys_get_temp_dir(), 'hpcsched_rest_hosts' => 'other.example.org']);
	$run      = (new Reader(new RunRepository(false, $clock), new SnapshotRepository(false), new Transports($settings, new CommandRunner(), $http), $clock, 'test'))->run(hpcsched_rest_cluster($this->scratch), 60);

	expect($http->requests)->toBe([])
		->and($run->outcome)->toBe(RunOutcome::Failed)
		->and($run->error)->toBe(ErrorClass::Config);
});

it('records a refused token file and contacts nobody', function () {
	$cluster = new Cluster(1, 'demo', 1, AdminState::Enabled, Transport::Rest, 60, restUrl: 'https://slurm.example.org', tokenFile: $this->scratch->file('token', 'x', 0666));
	$http    = new StubHttp([]);
	$clock   = new FixedClock(100000);
	$run     = (new Reader(new RunRepository(false, $clock), new SnapshotRepository(false), new Transports(Settings::fromRow(['hpcsched_token_dirs' => sys_get_temp_dir()]), new CommandRunner(), $http), $clock, 'test'))->run($cluster, 60);

	expect($http->requests)->toBe([])
		->and($run->error)->toBe(ErrorClass::Credential)
		->and($run->tokenState->value)->toBe('refused');
});

it('schedules only enabled clusters of its own poller that are due (REQ-READ-002)', function () {
	$clock = new FixedClock(100000);

	$GLOBALS['__hpcsched_db_rows'] = [
		'FROM plugin_hpcsched_cluster' => [
			['id' => 1, 'name' => 'a', 'poller_id' => 1, 'admin_state' => 'enabled', 'transport' => 'commands', 'collect_interval' => 60],
			['id' => 2, 'name' => 'b', 'poller_id' => 2, 'admin_state' => 'enabled', 'transport' => 'commands', 'collect_interval' => 60],
			['id' => 3, 'name' => 'c', 'poller_id' => 1, 'admin_state' => 'disabled', 'transport' => 'commands', 'collect_interval' => 60],
			['id' => 4, 'name' => 'd', 'poller_id' => 1, 'admin_state' => 'enabled', 'transport' => 'commands', 'collect_interval' => 600],
			['id' => 5, 'name' => 'e', 'poller_id' => 1, 'admin_state' => 'enabled', 'transport' => 'commands', 'collect_interval' => 60],
			['id' => 6, 'name' => 'f', 'poller_id' => 1, 'admin_state' => 'enabled', 'transport' => 'commands', 'collect_interval' => 60],
		],
		'FROM plugin_hpcsched_run ORDER BY' => [
			['cluster_id' => 4, 'started_at' => 100000 - 300],
			['cluster_id' => 5, 'started_at' => 100000 - 60, 'backoff_until' => 100100],
			['cluster_id' => 6, 'started_at' => 100000 - 30, 'lease_expires' => 100050],
		],
	];

	expect((new Scheduler(new ClusterRepository(false, $clock), new RunRepository(false, $clock), $clock))->due(1, 60))->toBe([1])
		->and(Scheduler::dueAfter(60))->toBe(54)
		->and(Scheduler::dueAfter(600))->toBe(570);
});

it('collects a 10,000 node, 100,000 job snapshot within the time budget (REQ-READ-006)', function () {
	$jobs = [];

	for ($i = 0; $i < 100000; $i++) {
		$jobs[] = match ($i % 4) {
			0       => ['job_state' => ['RUNNING'], 'state_reason' => 'None', 'partition' => 'p' . ($i % 8)],
			1       => ['job_state' => ['PENDING'], 'state_reason' => 'Priority', 'partition' => 'p' . ($i % 8) . ',p' . (($i + 1) % 8)],
			2       => ['job_state' => ['PENDING'], 'state_reason' => 'Resources', 'partition' => 'p' . ($i % 8), 'array_task_string' => '0-9'],
			default => ['job_state' => ['PENDING'], 'state_reason' => 'JobHeldUser', 'partition' => 'p' . ($i % 8)],
		};
	}

	$nodes = [];

	for ($i = 0; $i < 10000; $i++) {
		$nodes[] = ['name' => sprintf('n%05d', $i), 'hostname' => sprintf('n%05d', $i), 'address' => '10.1.' . intdiv($i, 250) . '.' . ($i % 250), 'state' => $i % 50 === 0 ? ['DOWN', 'DRAIN'] : ['MIXED'], 'reason' => '', 'partitions' => ['p' . ($i % 8)], 'cpus' => 128, 'alloc_cpus' => 64];
	}

	$partitions = array_map(fn (int $p): array => ['name' => "p$p", 'partition' => ['state' => ['UP']], 'nodes' => ['total' => 1250], 'cpus' => ['total' => 160000]], range(0, 7));
	$meta       = ['meta' => ['slurm' => ['release' => '25.11.2']], 'errors' => []];
	$responses  = [
		'/jobs/'       => new HttpResponse(200, [], (string) json_encode(['jobs' => $jobs] + $meta)),
		'/nodes/'      => new HttpResponse(200, [], (string) json_encode(['nodes' => $nodes] + $meta)),
		'/partitions/' => new HttpResponse(200, [], (string) json_encode(['partitions' => $partitions] + $meta)),
	];
	unset($jobs, $nodes);
	$GLOBALS['__hpcsched_db_rows'][HPCSCHED_NODE_COUNT] = [['c' => 10000]];

	$cluster = new Cluster(1, 'big', 1, AdminState::Enabled, Transport::Rest, 60, restUrl: 'https://slurm.example.org', tokenFile: $this->scratch->file('token', 'opaque', 0600));
	$run     = hpcsched_reader_for($responses, new FixedClock(100000))->run($cluster, 60);

	$nodeRows = 0;

	foreach ($GLOBALS['__hpcsched_db_exec'] as $statement) {
		if (str_starts_with($statement['sql'], 'INSERT INTO plugin_hpcsched_node ')) {
			$nodeRows += intdiv(count($statement['params']), 14);
		}
	}

	expect($run->outcome)->toBe(RunOutcome::Completed)
		->and($run->calls)->toBe(4)
		->and($run->overran)->toBeFalse()
		->and($run->duration)->toBeLessThan((float) $cluster->budget(60))
		->and($nodeRows)->toBe(10000)
		->and(implode(' ', $GLOBALS['__hpcsched_db_reads']))->not->toContain('SELECT name FROM plugin_hpcsched_node ');
});

describe('discovered parser and conditional reads (REQ-REST-002, REQ-REST-005)', function () {
	it('reads nodes unconditionally after the REST endpoint changes', function (int $editedAt) {
		$clock = new FixedClock(100000);
		$GLOBALS['__hpcsched_db_rows'][HPCSCHED_PUBLICATION] = [['updated_at' => (string) $editedAt]];
		$GLOBALS['__hpcsched_db_rows']['SELECT * FROM plugin_hpcsched_run WHERE cluster_id'] = [['cluster_id' => 1, 'outcome' => 'completed', 'transport' => 'rest', 'data_parser' => 'v0.0.45', 'slurm_release' => '26.05.3']];
		$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section WHERE cluster_id'] = [
			['cluster_id' => 1, 'section' => 'nodes', 'state' => 'completed', 'observed_at' => 99940, 'ingested_at' => 99970, 'records' => 8, 'collect_interval' => 60],
		];
		$cluster = new Cluster(1, 'edited', 1, AdminState::Enabled, Transport::Rest, 60, restUrl: 'https://new-slurm.example.org', tokenFile: $this->scratch->file('token', 'opaque', 0600), updatedAt: $editedAt);
		$http = new StubHttp(hpcsched_fixture_responses());
		$reader = new Reader(new RunRepository(false, $clock), new SnapshotRepository(false), new Transports(Settings::fromRow(['hpcsched_token_dirs' => sys_get_temp_dir()]), new CommandRunner(), $http), $clock, 'test');
		$run = $reader->run($cluster, 60);
		$nodes = array_values(array_filter($http->requests, static fn ($r): bool => str_ends_with($r->path, '/nodes/')));

		expect($run->outcome)->toBe(RunOutcome::Completed)
			->and($nodes[0]->query)->toBe([])
			->and($nodes[0]->endpoint->host)->toBe('new-slurm.example.org')
			->and(hpcsched_sql())->toContain('DELETE FROM plugin_hpcsched_node WHERE cluster_id = ?');
	})->with([99940, 99950, 99980]);

	it('trusts the parser of the last completed slurmrestd run only while its release ships no newer one', function () {
		$run = static fn (string $parser, string $release, RunOutcome $outcome = RunOutcome::Completed, string $transport = 'rest'): ClusterRun => new ClusterRun(1, outcome: $outcome, release: $release, transport: $transport, dataParser: $parser);

		expect(Transports::cachedParser(null))->toBe('')
			->and(Transports::cachedParser($run('v0.0.45', '26.05.5')))->toBe('v0.0.45')
			->and(Transports::cachedParser($run('v0.0.44', '25.11.8')))->toBe('v0.0.44')
			->and(Transports::cachedParser($run('v0.0.43', '25.05.4')))->toBe('v0.0.43')
			// Upgraded to a release that ships a newer parser: discover again.
			->and(Transports::cachedParser($run('v0.0.44', '26.05.5')))->toBe('')
			// A run that did not complete, a 404 among the causes: discover again.
			->and(Transports::cachedParser($run('v0.0.45', '26.05.5', RunOutcome::Partial)))->toBe('')
			->and(Transports::cachedParser($run('v0.0.45', '26.05.5', RunOutcome::Failed)))->toBe('')
			->and(Transports::cachedParser($run('v0.0.43', '26.05.5', transport: 'commands')))->toBe('')
			->and(Transports::cachedParser($run('v0.0.42', '25.11.8')))->toBe('')
			// A release the plugin does not know keeps the parser that worked.
			->and(Transports::cachedParser($run('v0.0.45', '27.05.0')))->toBe('v0.0.45');
	});

	it('requests fresh node rows after a clock rollback (REQ-FAIL-003)', function (int $observed, int $ingested, int $status) {
		$clock = new FixedClock(100000);
		$GLOBALS['__hpcsched_db_rows']['SELECT * FROM plugin_hpcsched_run WHERE cluster_id'] = [['cluster_id' => 1, 'outcome' => 'completed', 'transport' => 'rest', 'data_parser' => 'v0.0.45', 'slurm_release' => '26.05.3']];
		$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section WHERE cluster_id'] = [
			['cluster_id' => 1, 'section' => 'nodes', 'state' => 'completed', 'records' => 8, 'observed_at' => $observed, 'ingested_at' => $ingested, 'collect_interval' => 60],
		];
		$responses = hpcsched_fixture_responses();

		if ($status === 304) {
			$responses['/nodes/'] = new HttpResponse(304, [], '');
		}

		$http   = new StubHttp($responses);
		$reader = new Reader(new RunRepository(false, $clock), new SnapshotRepository(false), new Transports(Settings::fromRow(['hpcsched_token_dirs' => sys_get_temp_dir()]), new CommandRunner(), $http), $clock, 'test');
		$run    = $reader->run(hpcsched_rest_cluster($this->scratch), 60);
		$nodes  = array_values(array_filter($http->requests, static fn ($r): bool => str_ends_with($r->path, '/nodes/')));

		expect($run->outcome)->toBe($status === 304 ? RunOutcome::Partial : RunOutcome::Completed)
			->and($run->error)->toBe($status === 304 ? ErrorClass::NotModified : null)
			->and($nodes[0]->query)->toBe([])
			->and(in_array('DELETE FROM plugin_hpcsched_node WHERE cluster_id = ?', hpcsched_sql(), true))->toBe($status === 200);
	})->with([
		'future observation after a prior 304' => [100121, 99940, 200],
		'future ingestion'                     => [100119, 100121, 200],
		'304 cannot renew skewed rows'         => [100121, 100121, 304],
	]);

	it('keeps the node rows on a 304 to a conditional read and counts the section as read now', function (int $previous) {
		$clock = new FixedClock(100000);
		$GLOBALS['__hpcsched_db_rows']['SELECT * FROM plugin_hpcsched_run WHERE cluster_id'] = [['cluster_id' => 1, 'outcome' => 'completed', 'transport' => 'rest', 'data_parser' => 'v0.0.45', 'slurm_release' => '26.05.3']];
		$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section WHERE cluster_id'] = [
			['cluster_id' => 1, 'section' => 'nodes', 'state' => 'completed', 'attempted_at' => $previous, 'records' => 8, 'observed_at' => $previous, 'ingested_at' => $previous, 'collect_interval' => 60],
		];
		$responses          = hpcsched_fixture_responses();
		$responses['/nodes/'] = new HttpResponse(304, [], '');
		$http               = new StubHttp($responses);
		$reader             = new Reader(new RunRepository(false, $clock), new SnapshotRepository(false), new Transports(Settings::fromRow(['hpcsched_token_dirs' => sys_get_temp_dir()]), new CommandRunner(), $http), $clock, 'test');
		$run                = $reader->run(hpcsched_rest_cluster($this->scratch), 60);
		$sql                = hpcsched_sql();
		$nodes              = array_values(array_filter($http->requests, static fn ($r): bool => str_ends_with($r->path, '/nodes/')));
		$update             = array_values(array_filter($GLOBALS['__hpcsched_db_exec'], static fn (array $st): bool => str_starts_with($st['sql'], 'UPDATE plugin_hpcsched_section SET state')));

		expect($run->outcome)->toBe(RunOutcome::Completed)
			->and($run->dataParser)->toBe('v0.0.45')
			// The cached parser: no ping.
			->and(array_filter($http->requests, static fn ($r): bool => str_ends_with($r->path, '/ping/')))->toBe([])
			->and($nodes[0]->path)->toBe('/slurm/v0.0.45/nodes/')
			->and($nodes[0]->query)->toBe(['update_time' => $previous - 120])
			->and($run->calls)->toBe(5)
			// The node rows and their counts are not touched; the other sections are replaced.
			->and(array_filter($sql, static fn (string $q): bool => str_contains($q, 'plugin_hpcsched_node ') || str_contains($q, 'plugin_hpcsched_node_count')))->toBe([])
			->and(in_array('DELETE FROM plugin_hpcsched_job_count WHERE cluster_id = ?', $sql, true))->toBeTrue()
			->and($update)->toHaveCount(1)
			->and($update[0]['sql'])->not->toContain('records')
			->and($update[0]['params'])->toBe(['completed', 100000, 100000, 60, 1, 'nodes']);
	})->with(['previous interval' => [99940], 'at the skew allowance' => [100120]]);
});
