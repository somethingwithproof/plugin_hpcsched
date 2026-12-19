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

use Somethingwithproof\Hpcsched\AbilitiesProvider;
use Somethingwithproof\Hpcsched\CascProvider;
use Somethingwithproof\Hpcsched\Cluster;
use Somethingwithproof\Hpcsched\ClusterRepository;
use Somethingwithproof\Hpcsched\ConfigCodec;
use Somethingwithproof\Hpcsched\ConfigRepository;
use Somethingwithproof\Hpcsched\ConfigService;
use Somethingwithproof\Hpcsched\DoctorProvider;
use Somethingwithproof\Hpcsched\FixedClock;
use Somethingwithproof\Hpcsched\FreshnessEvaluator;
use Somethingwithproof\Hpcsched\HealthEvaluator;
use Somethingwithproof\Hpcsched\MaintRepository;
use Somethingwithproof\Hpcsched\RunRepository;
use Somethingwithproof\Hpcsched\Schema;
use Somethingwithproof\Hpcsched\Settings;
use Somethingwithproof\Hpcsched\SettingsRepository;
use Somethingwithproof\Hpcsched\ShareRepository;
use Somethingwithproof\Hpcsched\ViewRepository;

function hpcsched_seed_triad_db(): void {
	$now = 1800000000;

	$GLOBALS['__hpcsched_db_exec']  = [];
	$GLOBALS['__hpcsched_db_reads'] = [];
	$GLOBALS['__hpcsched_db_rows']  = [
		'SELECT value FROM settings WHERE name = ?' => [['value' => (string) Schema::VERSION]],
		'FROM settings WHERE name IN'               => [],
		'FROM plugin_hpcsched_cluster'              => [[
			'id'                   => 1,
			'name'                 => 'prod',
			'poller_id'            => 1,
			'host_id'              => 10,
			'admin_state'          => 'enabled',
			'transport'            => 'rest',
			'collect_interval'     => 60,
			'slurm_conf'           => '',
			'rest_url'             => 'https://slurm.example.org:6820',
			'rest_user'            => 'cacti',
			'token_file'           => '/etc/cacti/hpcsched/secret.jwt',
			'collect_reservations' => 1,
			'collect_shares'       => 1,
			'created_at'           => $now - 3600,
			'updated_at'           => $now - 30,
		]],
		'FROM plugin_hpcsched_run' => [[
			'cluster_id'     => 1,
			'holder'         => '',
			'lease_expires'  => 0,
			'started_at'     => $now - 20,
			'finished_at'    => $now - 18,
			'duration'       => 2.0,
			'outcome'        => 'completed',
			'error_class'    => '',
			'slurm_release'  => '25.11.2',
			'transport'      => 'rest',
			'data_parser'    => 'v0.0.44',
			'calls'          => 5,
			'last_success'   => $now - 18,
			'last_failure'   => 0,
			'backoff_until'  => 0,
			'backoff_step'   => 0,
			'overran'        => 0,
			'memory_limited' => 1,
			'token_state'    => 'ok',
			'token_expires'  => $now + 86400,
		]],
		'FROM plugin_hpcsched_section' => [[
			'cluster_id'       => 1,
			'section'          => 'jobs',
			'state'            => 'completed',
			'error_class'      => '',
			'attempted_at'     => $now - 18,
			'records'          => 14,
			'observed_at'      => $now - 18,
			'ingested_at'      => $now - 18,
			'collect_interval' => 60,
		]],
		'FROM plugin_hpcsched_job_count' => [[
			'cluster_id'       => 1,
			'partition_name'   => '',
			'kind'             => 'state',
			'name'             => 'running',
			'jobs'             => 14,
			'observed_at'      => $now - 18,
			'ingested_at'      => $now - 18,
			'collect_interval' => 60,
		]],
		'FROM plugin_hpcsched_node_count' => [[
			'cluster_id'       => 1,
			'partition_name'   => '',
			'name'             => 'idle',
			'value'            => 8,
			'observed_at'      => $now - 18,
			'ingested_at'      => $now - 18,
			'collect_interval' => 60,
		]],
		'FROM plugin_hpcsched_share' => [[
			'account'          => 'physics',
			'partition_name'   => 'batch',
			'parent'           => 'root',
			'usage_raw'        => 1200.0,
			'usage_normalized' => 0.5,
			'effective_usage'  => 0.4,
			'fairshare_factor' => 0.85,
			'fairshare_level'  => 0.9,
		]],
		'information_schema.TABLES'       => [['c' => 2]],
		'FROM plugin_hpcsched_maint_link' => [['c' => 1]],
	];
}

function hpcsched_triad_evaluator(): HealthEvaluator {
	$clock = new FixedClock(1800000000);

	return new HealthEvaluator(
		new ClusterRepository(false, $clock),
		new RunRepository(false, $clock),
		new ViewRepository(false),
		new ShareRepository(false),
		new MaintRepository(false, $clock),
		Settings::fromRow([]),
		new FreshnessEvaluator($clock),
		$clock,
		new Schema(false),
		60,
	);
}

it('registers three read-only View-realm gated abilities with strict closed schemas', function () {
	hpcsched_seed_triad_db();

	$registered = [];
	$categories = [];
	$registrar  = new class ($registered, $categories) {
		/**
		 * @param array<string, array<string, mixed>> $registered
		 * @param array<string, string>               $categories
		 */
		public function __construct(public array &$registered, public array &$categories) {
		}

		public function registerCategory(string $id, string $label): void {
			$this->categories[$id] = $label;
		}

		/**
		 * @param array<string, mixed> $spec
		 */
		public function register(string $id, array $spec): void {
			$this->registered[$id] = $spec;
		}
	};

	$provider = new AbilitiesProvider(
		hpcsched_triad_evaluator(),
		static fn (int $userId): bool => $userId === 10,
		static fn (int $userId, Cluster $cluster): bool => $userId === 10,
	);
	$provider->register($registrar);

	expect($categories)->toBe(['hpcsched' => 'HPC Scheduler'])
		->and(array_keys($registered))->toBe(['hpcsched-list-clusters', 'hpcsched-get-queue-summary', 'hpcsched-get-health']);

	foreach ($registered as $id => $spec) {
		expect(array_keys($spec))->toEqualCanonicalizing(['label', 'description', 'category', 'input_schema', 'output_schema', 'annotations', 'permission', 'execute'])
			->and($spec['annotations'])->toBe(['readOnly' => true, 'destructive' => false, 'idempotent' => true])
			->and($spec['input_schema']['additionalProperties'])->toBeFalse($id)
			->and($spec['output_schema']['additionalProperties'])->toBeFalse($id)
			->and(($spec['permission'])(10))->toBeTrue($id)
			->and(($spec['permission'])(99))->toBeFalse($id);
	}

	$clusters = ($registered['hpcsched-list-clusters']['execute'])(10, new \stdClass());
	$queues   = ($registered['hpcsched-get-queue-summary']['execute'])(10, new \stdClass());
	$health   = ($registered['hpcsched-get-health']['execute'])(10, new \stdClass());

	expect($clusters['clusters'])->toHaveCount(1)
		->and(json_encode($clusters))->not->toContain('secret.jwt')
		->and($queues['summaries'])->toHaveCount(1)
		->and($queues['summaries'][0]['shareAccounts'])->toBe(1)
		->and($health['schemaCurrent'])->toBeTrue()
		->and($health['maintAvailable'])->toBeTrue();
});

it('exposes four read-only Doctor diagnostic checks and a CasC provider descriptor', function () {
	hpcsched_seed_triad_db();

	$doctor = new DoctorProvider(hpcsched_triad_evaluator());
	$checks = $doctor->checks();

	expect(array_column($checks, 'id'))->toBe([
		'hpcsched.schema',
		'hpcsched.cluster_freshness',
		'hpcsched.token_health',
		'hpcsched.maint_sync',
	]);

	foreach ($checks as $check) {
		expect($check)->toHaveKeys(['id', 'plugin', 'category', 'title', 'status', 'message', 'details', 'remediation'])
			->and($check['plugin'])->toBe('hpcsched')
			->and($check['category'])->toBe('hpcsched')
			->and(['ok', 'warn', 'fail', 'info'])->toContain($check['status'])
			->and($check['message'])->not->toBe('');
	}

	expect($checks[0]['status'])->toBe('ok');

	$hookChecks = hpcsched_doctor_register_checks(['mode' => 'run', 'plugin' => 'hpcsched']);
	expect(array_is_list($hookChecks))->toBeTrue()
		->and(array_key_exists('mode', $hookChecks))->toBeFalse()
		->and(array_column($hookChecks, 'id'))->toBe([
			'hpcsched.schema',
			'hpcsched.cluster_freshness',
			'hpcsched.token_health',
			'hpcsched.maint_sync',
		]);

	$clock = new FixedClock(1800000000);
	$casc  = (new CascProvider(new ConfigService(new SettingsRepository(false), new ClusterRepository(false, $clock), new ConfigRepository(false))))->descriptor();

	expect($casc['slug'])->toBe('hpcsched')
		->and($casc['schemaVersion'])->toBe('1.0')
		->and($casc['redacted_fields'])->toContain('token_file');

	$exported = ($casc['export'])([]);
	expect($exported)->toHaveKeys(['config', 'reference'])
		->and(json_encode($exported))->not->toContain('secret.jwt')
		->and(($casc['validate'])($exported['config']))->toBe([])
		->and(($casc['validate'])($exported))->toBe([])
		->and(($casc['validate'])(['schema_version' => 999]))->not->toBeEmpty()
		->and(($casc['plan'])($exported['config'], []))->toBe([]);

	$desired = $exported['config'];
	$desired['settings']['hpcsched_call_timeout'] = 45;
	expect(($casc['plan'])($desired, []))->toHaveCount(1)
		->and(($casc['plan'])(['schema_version' => 999], [])[0]['operation'])->toBe('error')
		->and(($casc['apply'])($desired, 'wrong-hash', [])['ok'])->toBeFalse();

	$cascReg = new class {
		/** @var list<array<string, mixed>> */
		public array $registered = [];

		/** @param array<string, mixed> $descriptor */
		public function register(array $descriptor): void {
			$this->registered[] = $descriptor;
		}
	};
	expect(hpcsched_casc_register_providers($cascReg))->toBe($cascReg)
		->and($cascReg->registered)->toHaveCount(1)
		->and($cascReg->registered[0]['slug'])->toBe('hpcsched')
		->and(hpcsched_casc_register_providers(null)['slug'])->toBe('hpcsched');
});

it('registers decoupled doctor_register_debug_info and api_register_resources hooks and ships a valid Config/State schema', function () {
	hpcsched_seed_triad_db();

	// doctor_register_debug_info returns a plain list and never echoes $context.
	$debugInfo = hpcsched_doctor_register_debug_info(['plugin' => 'hpcsched']);
	expect(array_is_list($debugInfo))->toBeTrue()
		->and(array_key_exists('plugin', $debugInfo))->toBeFalse()
		->and($debugInfo)->toHaveCount(1)
		->and($debugInfo[0]['id'])->toBe('hpcsched.overview')
		->and($debugInfo[0]['plugin'])->toBe('hpcsched')
		->and($debugInfo[0]['label'])->toBe('HPC Scheduler')
		->and(json_encode($debugInfo))->not->toContain('secret.jwt')
		->and($debugInfo[0]['fields'])->toHaveKeys([
			'schema_version',
			'health_status',
			'clusters_configured',
			'cluster_freshness',
			'maint_sync',
			'token_redaction',
		])
		->and($debugInfo[0]['fields']['token_redaction']['private'])->toBeTrue();

	// Google AIP resource descriptors (canonical lowerCamelCase collections, realm_read, handlers).
	$resources = hpcsched_api_register_resources([]);
	expect(array_is_list($resources))->toBeTrue()
		->and(array_column($resources, 'collection'))->toBe(['hpcschedClusters']);

	foreach ($resources as $descriptor) {
		expect($descriptor['plugin'])->toBe('hpcsched')
			->and($descriptor['collection'])->toMatch('/^[a-z][A-Za-z0-9]{2,63}$/')
			->and($descriptor['realm_read'])->toBe('hpcsched.php')
			->and($descriptor['read_only'])->toBeTrue()
			->and(array_keys($descriptor['handlers']))->toBe(['list', 'get'])
			->and(json_encode($descriptor))->not->toContain('token_file');
	}

	// Direct ApiResourceProvider handler execution (permitted and denied users).
	$apiProvider = new Somethingwithproof\Hpcsched\ApiResourceProvider(
		hpcsched_triad_evaluator(),
		static fn (int $u): bool => $u === 10,
	);
	$directResources = $apiProvider->resources();
	$list            = ($directResources[0]['handlers']['list'])(['user_id' => 10]);

	expect($list)->toHaveCount(1)
		->and($list[0]['name'])->toBe('hpcschedClusters/1')
		->and($list[0]['display_name'])->toBe('prod')
		->and(json_encode($list))->not->toContain('secret.jwt')
		->and(($directResources[0]['handlers']['get'])('hpcschedClusters/1', ['user_id' => 10])['display_name'])->toBe('prod')
		->and(($directResources[0]['handlers']['get'])('999', ['user_id' => 10]))->toBeNull()
		->and(($directResources[0]['handlers']['get'])('bad', ['user_id' => 10]))->toBeNull()
		->and(($directResources[0]['handlers']['list'])(['user_id' => 99]))->toBe([])
		->and(($directResources[0]['handlers']['get'])('1', ['user_id' => 99]))->toBeNull();

	$mergedApi = hpcsched_api_register_resources([['plugin' => 'other', 'collection' => 'otherItems']]);
	expect($mergedApi)->toHaveCount(2)
		->and($mergedApi[1]['collection'])->toBe('hpcschedClusters');

	// Static Drupal-style Config vs. State schema parses cleanly and covers all settings and tables.
	$schemaFile = dirname(__DIR__, 2) . '/schema/hpcsched.schema.yaml';
	expect(is_file($schemaFile))->toBeTrue();

	$tree = Somethingwithproof\Hpcsched\YamlReader::parse((string) file_get_contents($schemaFile))->data;
	expect($tree['plugin'])->toBe('hpcsched')
		->and($tree['storage_separation'])->toBe('strict')
		->and($tree['config']['casc_managed'])->toBeTrue()
		->and($tree['state']['casc_managed'])->toBeFalse()
		->and(array_keys($tree['config']['settings']))->toEqualCanonicalizing(Settings::NAMES);

	$configTables = $tree['config']['tables'];
	$stateTables  = $tree['state']['tables'];
	$allSchema    = array_merge($configTables, $stateTables);

	expect(array_intersect($configTables, $stateTables))->toBe([])
		->and($allSchema)->toEqualCanonicalizing(array_keys(Schema::tables()));
});

it('scopes list-clusters, get-health, and API resource handlers to authorized clusters only', function () {
	$now = 1800000000;
	hpcsched_seed_triad_db();

	// Seed every configured section for prod so prod itself is clean ('pass').
	foreach (['nodes', 'partitions', 'reservations', 'shares'] as $sec) {
		$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section'][] = [
			'cluster_id'       => 1,
			'section'          => $sec,
			'state'            => 'completed',
			'error_class'      => '',
			'attempted_at'     => $now - 18,
			'records'          => 1,
			'observed_at'      => $now - 18,
			'ingested_at'      => $now - 18,
			'collect_interval' => 60,
		];
	}

	// Add a second restricted cluster that failed its last run.
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_cluster'][] = [
		'id'                   => 2,
		'name'                 => 'restricted-hpc',
		'poller_id'            => 2,
		'host_id'              => 20,
		'admin_state'          => 'enabled',
		'transport'            => 'rest',
		'collect_interval'     => 60,
		'slurm_conf'           => '',
		'rest_url'             => 'https://restricted.example.org:6820',
		'rest_user'            => 'cacti',
		'token_file'           => '/etc/cacti/hpcsched/restricted.jwt',
		'collect_reservations' => 0,
		'collect_shares'       => 0,
		'created_at'           => $now - 3600,
		'updated_at'           => $now - 30,
	];
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_run'][] = [
		'cluster_id'     => 2,
		'holder'         => '',
		'lease_expires'  => 0,
		'started_at'     => $now - 20,
		'finished_at'    => $now - 18,
		'duration'       => 1.0,
		'outcome'        => 'failed',
		'error_class'    => 'credential',
		'slurm_release'  => '25.11.2',
		'transport'      => 'rest',
		'data_parser'    => 'v0.0.44',
		'calls'          => 1,
		'last_success'   => 0,
		'last_failure'   => $now - 18,
		'backoff_until'  => 0,
		'backoff_step'   => 0,
		'overran'        => 0,
		'memory_limited' => 1,
		'token_state'    => 'missing',
		'token_expires'  => 0,
	];

	$registered = [];
	$registrar  = new class ($registered) {
		/** @param array<string, array<string, mixed>> $registered */
		public function __construct(public array &$registered) {
		}

		/** @param array<string, mixed> $spec */
		public function register(string $id, array $spec): void {
			$this->registered[$id] = $spec;
		}
	};

	$clusterAllowed = static fn (int $userId, Cluster $cluster): bool => $userId === 10 && $cluster->hostId === 10;

	$provider = new AbilitiesProvider(
		hpcsched_triad_evaluator(),
		static fn (int $userId): bool => $userId === 10,
		$clusterAllowed,
	);
	$provider->register($registrar);

	$clusters = ($registered['hpcsched-list-clusters']['execute'])(10, new \stdClass());
	$health   = ($registered['hpcsched-get-health']['execute'])(10, new \stdClass());

	expect($clusters['clusters'])->toHaveCount(1)
		->and($clusters['clusters'][0]['name'])->toBe('prod')
		->and(json_encode($clusters))->not->toContain('restricted-hpc')
		->and($health['clustersTotal'])->toBe(1)
		->and($health['enabledClusters'])->toBe(1)
		->and($health['remoteClusters'])->toBe(0)
		->and($health['failedClusters'])->toBe(0)
		->and($health['status'])->toBe('pass')
		->and($health['schemaCurrent'])->toBeTrue()
		->and(json_encode($health['warnings']))->not->toContain('restricted-hpc');

	$apiProvider = new Somethingwithproof\Hpcsched\ApiResourceProvider(
		hpcsched_triad_evaluator(),
		static fn (int $userId): bool => $userId === 10,
		$clusterAllowed,
	);
	$apiHandlers = $apiProvider->resources()[0]['handlers'];

	expect(($apiHandlers['list'])(['user_id' => 10]))->toHaveCount(1)
		->and(($apiHandlers['get'])('hpcschedClusters/1', ['user_id' => 10])['display_name'])->toBe('prod')
		->and(($apiHandlers['get'])('hpcschedClusters/2', ['user_id' => 10]))->toBeNull();
});

it('reports never-polled clusters, expired stored tokens, and outdated schemas accurately in HealthEvaluator and DoctorProvider', function () {
	$now = 1800000000;

	// Case 1: enabled cluster with no section snapshots yet (Freshness::Never) and expired stored token.
	hpcsched_seed_triad_db();
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_section']          = [];
	$GLOBALS['__hpcsched_db_rows']['FROM plugin_hpcsched_run'][0]['token_expires'] = $now - 300;

	$report = hpcsched_triad_evaluator()->evaluate();
	$checks = (new DoctorProvider(hpcsched_triad_evaluator()))->checks();
	$byId   = [];

	foreach ($checks as $check) {
		$byId[$check['id']] = $check;
	}

	expect($report['summary']['never_polled_clusters'])->toBe(1)
		->and($report['clusters'][0]['token_expired'])->toBeTrue()
		->and($byId['hpcsched.cluster_freshness']['status'])->toBe('warn')
		->and($byId['hpcsched.cluster_freshness']['message'])->not->toContain('All enabled clusters have current')
		->and($byId['hpcsched.token_health']['status'])->toBe('warn');

	// Case 2: outdated schema skips maint link count so schema diagnostic still succeeds.
	hpcsched_seed_triad_db();
	$GLOBALS['__hpcsched_db_rows']['SELECT value FROM settings WHERE name = ?'] = [['value' => '2']];
	$GLOBALS['__hpcsched_db_reads']                                             = [];

	$outdated = hpcsched_triad_evaluator()->evaluate();

	expect($outdated['schema_current'])->toBeFalse()
		->and($outdated['schema_version'])->toBe(2)
		->and($outdated['maint_links'])->toBe(0)
		->and($outdated['status'])->toBe('fail')
		->and(implode("\n", $outdated['warnings']))->toContain('Plugin schema is at version 2')
		->and(implode("\n", $GLOBALS['__hpcsched_db_reads']))->not->toContain('plugin_hpcsched_maint_link');
});

it('reports stale delivery only on the assigned disconnected collector', function (int $local, string $mode, int $assigned, bool $stale) {
	hpcsched_seed_triad_db();
	$rows = &$GLOBALS['__hpcsched_db_rows'];
	$rows['FROM plugin_hpcsched_cluster'][0]['poller_id'] = $assigned;
	$rows['FROM plugin_hpcsched_cluster'][0]['collect_interval'] = 300;
	$rows['FROM plugin_hpcsched_run'][0]['token_expires'] = time() + 604800;
	$section = $rows['FROM plugin_hpcsched_section'][0];
	$section['observed_at'] = time() - 10;
	$rows['FROM plugin_hpcsched_section'] = [];

	foreach (['jobs', 'nodes', 'partitions', 'reservations', 'shares'] as $name) {
		$rows['FROM plugin_hpcsched_section'][] = ['section' => $name] + $section;
	}

	$original = $GLOBALS['config'];

	try {
		$GLOBALS['config']['poller_id'] = $local;
		$GLOBALS['config']['connection'] = $mode;
		$health = hpcsched_health_evaluator();
		$report = $health->evaluate();
		$queue  = $health->queueSummaries(1, static fn (): bool => true);
		$checks = array_column((new DoctorProvider($health))->checks(), 'status', 'id');

		expect($report['clusters'][0]['freshness'])->toBe($stale ? 'stale' : 'current')
			->and($report['clusters'][0]['outcome'])->toBe('completed')
			->and($report['summary']['stale_clusters'])->toBe((int) $stale)
			->and($checks['hpcsched.cluster_freshness'])->toBe($stale ? 'warn' : 'ok')
			->and($queue[0]['freshness'])->toBe($stale ? 'stale' : 'current')
			->and($queue[0]['jobsRunning'])->toBe(14);

		if ($stale) {
			expect($report['clusters'][0]['status'])->toBe('warn')
				->and(implode(' ', $report['warnings']))->toContain('offline or recovering')->not->toContain('graphs and alerts read it as unknown');
			$rows['FROM plugin_hpcsched_run'][0]['outcome'] = 'failed';
			expect($health->evaluate()['clusters'][0]['status'])->toBe('fail');
			$rows['FROM plugin_hpcsched_run'][0]['outcome'] = 'never';
			$rows['FROM plugin_hpcsched_section'] = [];
			expect($health->evaluate()['clusters'][0]['freshness'])->toBe('never');
		}
	} finally {
		$GLOBALS['config'] = $original;
	}
})->with([
	[2, 'offline', 2, true],
	[2, 'recovery', 2, true],
	[2, 'online', 2, false],
	[1, 'offline', 1, false],
	[2, 'offline', 3, false],
]);
