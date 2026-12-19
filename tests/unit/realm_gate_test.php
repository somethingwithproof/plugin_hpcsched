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

require_once dirname(__DIR__) . '/support/Scratch.php';
require_once dirname(__DIR__) . '/support/CactiDeviceStubs.php';

use Somethingwithproof\Hpcsched\CactiObjectRepository;
use Somethingwithproof\Hpcsched\Cluster;
use Somethingwithproof\Hpcsched\ClusterRepository;
use Somethingwithproof\Hpcsched\ClustersPage;
use Somethingwithproof\Hpcsched\DeviceAccess;
use Somethingwithproof\Hpcsched\DeviceProvisioner;
use Somethingwithproof\Hpcsched\FixedClock;
use Somethingwithproof\Hpcsched\FreshnessEvaluator;
use Somethingwithproof\Hpcsched\HealthPage;
use Somethingwithproof\Hpcsched\PollerRepository;
use Somethingwithproof\Hpcsched\RunRepository;
use Somethingwithproof\Hpcsched\SeriesRepository;
use Somethingwithproof\Hpcsched\Settings;
use Somethingwithproof\Hpcsched\TemplateInstaller;
use Somethingwithproof\Hpcsched\Tests\Scratch;
use Somethingwithproof\Hpcsched\ViewRepository;

/*
 * Creating or mapping a Cacti device, and adding its missing graphs, add the
 * plugin's data query to a device and create graphs, so they need Cacti's
 * own Devices (host.php) and New Graphs (graphs_new.php) permissions, and
 * installing templates needs Cacti's Import Templates permission
 * (templates_import.php), on top of the plugin's Admin realm. A device the
 * creating user's device permissions would hide is removed again.
 */

covers(DeviceProvisioner::class, ClustersPage::class, HealthPage::class);

const HPCSCHED_GATE_NEW_HOST = 55;

const HPCSCHED_GATE_MAPPED_HOST = 77;

defined('MESSAGE_LEVEL_INFO') || define('MESSAGE_LEVEL_INFO', 1);

/**
 * Lookups the provisioner and the pages make: one unmapped cluster, and the
 * device template and data query installed, so provisioning is not refused.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function hpcsched_gate_rows(): array {
	return [
		'FROM plugin_hpcsched_cluster' => [['id' => 1, 'name' => 'demo', 'poller_id' => 1, 'host_id' => 0, 'admin_state' => 'enabled', 'transport' => 'commands', 'collect_interval' => 60, 'updated_at' => 5]],
		'FROM `host_template`'         => [['id' => 7]],
		'FROM `snmp_query`'            => [['id' => 9]],
	];
}

/**
 * The same lookups with the cluster mapped to device 77, which exists.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function hpcsched_gate_mapped_rows(): array {
	$rows = hpcsched_gate_rows();

	$rows['FROM plugin_hpcsched_cluster'][0]['host_id'] = HPCSCHED_GATE_MAPPED_HOST;

	return $rows + ['FROM host WHERE' => [['id' => HPCSCHED_GATE_MAPPED_HOST, 'description' => 'existing', 'poller_id' => 1]]];
}

/**
 * An unmapped cluster, with device 77 present to map it to.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function hpcsched_gate_unmapped_rows(): array {
	return hpcsched_gate_rows() + ['FROM host WHERE' => [['id' => HPCSCHED_GATE_MAPPED_HOST, 'description' => 'existing', 'poller_id' => 1]]];
}

/**
 * Run a plugin page script in a child process under a stand-in Cacti root
 * (tests/support/page-auth.php) and return what it did.
 *
 * @param array<string, string> $request
 * @param list<string>          $realms  Cacti realm files the user holds
 * @param list<int>             $devices devices Cacti allows the user
 * @param array<string, list<array<string, mixed>>>|null $rows    lookups; hpcsched_gate_rows() when null
 *
 * @return array{calls: list<array{0: string, 1: mixed}>, messages: list<array{id: string, text: string, level: int}>, options: array<string, string>, log: list<string>}
 */
function hpcsched_run_page(string $page, array $request, array $realms, array $devices, ?array $rows = null): array {
	$scratch = new Scratch();
	$root    = dirname(__DIR__, 2);

	try {
		$scratch->file('include/auth.php', "<?php\nrequire " . var_export($root . '/tests/support/page-auth.php', true) . ";\n");

		// A real plugins/hpcsched directory, so the page's chdir('../../')
		// lands in the stand-in root; its files link to the plugin's own.
		mkdir($scratch->dir . '/plugins/hpcsched', 0700, true);

		foreach ([$page, 'setup.php', 'include', 'lib', 'templates', 'resource'] as $entry) {
			symlink($root . '/' . $entry, $scratch->dir . '/plugins/hpcsched/' . $entry);
		}

		foreach (['api_automation_tools', 'api_data_source', 'api_graph', 'api_tree', 'api_device', 'data_query', 'template', 'utility', 'poller'] as $lib) {
			$scratch->file('lib/' . $lib . '.php', "<?php\n");
		}

		$log   = $scratch->dir . '/page.json';
		$setup = json_encode(['base_path' => $scratch->dir, 'rows' => $rows ?? hpcsched_gate_rows(), 'new_host' => HPCSCHED_GATE_NEW_HOST, 'request' => $request, 'realms' => $realms, 'devices' => $devices], JSON_THROW_ON_ERROR);
		$proc  = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $page], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $scratch->dir . '/plugins/hpcsched', ['HPCSCHED_PAGE_SETUP' => $setup, 'HPCSCHED_PAGE_LOG' => $log, 'PATH' => (string) getenv('PATH')]);

		expect($proc)->toBeResource();

		stream_get_contents($pipes[1]);
		$errors = (string) stream_get_contents($pipes[2]);
		$status = proc_close($proc);

		expect($errors)->toBe('', $page . ' wrote to stderr')
			->and($status)->toBe(0, $page . ' exited with ' . $status)
			->and(is_file($log))->toBeTrue($page . ' left no record');

		return json_decode((string) file_get_contents($log), true, 16, JSON_THROW_ON_ERROR);
	} finally {
		$scratch->remove();
	}
}

/**
 * @param array{calls: list<array{0: string, 1: mixed}>} $result
 *
 * @return list<string>
 */
function hpcsched_called(array $result): array {
	return array_column($result['calls'], 0);
}

beforeEach(function () {
	$GLOBALS['__hpcsched_db_rows']     = hpcsched_gate_rows();
	$GLOBALS['__hpcsched_db_exec']     = [];
	$GLOBALS['__hpcsched_cacti_calls'] = [];
	$GLOBALS['__hpcsched_new_host']    = HPCSCHED_GATE_NEW_HOST;
	$GLOBALS['__hpcsched_affected']    = 1;
	$this->scratch                     = new Scratch();

	foreach (['api_automation_tools', 'api_data_source', 'api_graph', 'api_tree', 'api_device', 'data_query', 'template', 'utility', 'poller'] as $lib) {
		$this->scratch->file('lib/' . $lib . '.php', "<?php\n");
	}

	$clusters          = new ClusterRepository(false, new FixedClock(100000));
	$this->clusters    = $clusters;
	$this->provisioner = new DeviceProvisioner($clusters, new SeriesRepository(false), new CactiObjectRepository(false), $this->scratch->dir);
});

afterEach(function () {
	$this->scratch->remove();
	$GLOBALS['__hpcsched_db_rows']     = [];
	$GLOBALS['__hpcsched_cacti_calls'] = [];
	$GLOBALS['__hpcsched_affected']    = 1;
});

describe('DeviceProvisioner::create()', function () {
	it('removes the new device again when the user\'s device permissions hide it', function () {
		$cluster = $this->clusters->get(1);
		$hidden  = new DeviceAccess(static fn (int $id): bool => false);

		expect($this->provisioner->create($cluster, false, $hidden))->toBe(0)
			->and($GLOBALS['__hpcsched_cacti_calls'])->toBe([['api_device_save', 'HPC cluster demo'], ['api_device_remove', HPCSCHED_GATE_NEW_HOST]])
			->and(array_column($GLOBALS['__hpcsched_db_exec'], 'sql'))->each->not->toContain('UPDATE plugin_hpcsched_cluster SET host_id');
	});

	it('maps and attaches a device the user may see', function () {
		$cluster = $this->clusters->get(1);
		$allowed = new DeviceAccess(static fn (int $id): bool => $id === HPCSCHED_GATE_NEW_HOST);

		expect($this->provisioner->create($cluster, false, $allowed))->toBe(HPCSCHED_GATE_NEW_HOST)
			->and(hpcsched_called(['calls' => $GLOBALS['__hpcsched_cacti_calls']]))->toBe(['api_device_save', 'api_device_dq_add', 'push_out_host'])
			->and($GLOBALS['__hpcsched_db_exec'][0]['params'][0])->toBe(HPCSCHED_GATE_NEW_HOST);
	});

	it('removes the new device again when another request mapped the cluster first', function () {
		$GLOBALS['__hpcsched_affected'] = 0;
		$allowed = new DeviceAccess(static fn (int $id): bool => true);

		expect($this->provisioner->create($this->clusters->get(1), false, $allowed))->toBe(0)
			->and($GLOBALS['__hpcsched_cacti_calls'])->toBe([['api_device_save', 'HPC cluster demo'], ['api_device_remove', HPCSCHED_GATE_NEW_HOST]]);
	});

	it('maps nothing and asks no permission when Cacti refuses the device', function () {
		$GLOBALS['__hpcsched_new_host'] = 0;
		$asked  = [];
		$access = new DeviceAccess(static function (int $id) use (&$asked): bool {
			$asked[] = $id;

			return true;
		});

		expect($this->provisioner->create($this->clusters->get(1), false, $access))->toBe(0)
			->and($GLOBALS['__hpcsched_cacti_calls'])->toBe([['api_device_save', 'HPC cluster demo']])
			->and($asked)->toBe([])
			->and($GLOBALS['__hpcsched_db_exec'])->toBe([]);
	});

	it('creates no device when :case', function (array $rows) {
		$GLOBALS['__hpcsched_db_rows'] = $rows + hpcsched_gate_rows();
		$cluster                       = $this->clusters->get(1);

		expect($this->provisioner->create($cluster, false, new DeviceAccess(static fn (int $id): bool => true)))->toBe(0)
			->and($GLOBALS['__hpcsched_cacti_calls'])->toBe([])
			->and($GLOBALS['__hpcsched_db_exec'])->toBe([]);
	})->with([
		'the device template is not installed'       => [['FROM `host_template`' => []]],
		'the cluster\'s mapped device still exists' => [[
			'FROM plugin_hpcsched_cluster' => [['id' => 1, 'name' => 'demo', 'poller_id' => 1, 'host_id' => 77, 'admin_state' => 'enabled', 'transport' => 'commands', 'collect_interval' => 60, 'updated_at' => 5]],
			'FROM host WHERE'              => [['id' => 77, 'description' => 'existing', 'poller_id' => 1]],
		]],
	]);
});

describe('DeviceProvisioner::reindexIfChanged()', function () {
	it('runs only Cacti\'s reindex, and only for changed partitions', function (array $partitions, bool $ran) {
		$GLOBALS['__hpcsched_db_rows'] = hpcsched_gate_mapped_rows() + [
			'FROM host_snmp_query'           => [['n' => 1]],
			'FROM host_snmp_cache'           => [['snmp_index' => 'batch']],
			'FROM plugin_hpcsched_partition' => $partitions,
		];

		expect($this->provisioner->reindexIfChanged($this->clusters->get(1)))->toBe($ran)
			->and($GLOBALS['__hpcsched_cacti_calls'])->toBe($ran ? [['run_data_query', [HPCSCHED_GATE_MAPPED_HOST, 9]]] : []);
	})->with([
		'changed'   => [[['name' => 'batch'], ['name' => 'gpu']], true],
		'unchanged' => [[['name' => 'batch']], false],
	]);
});

describe('page buttons', function () {
	it('offers Create Device and Map Device only to users with Cacti\'s Devices permission', function (bool $create, bool $shown) {
		$GLOBALS['__hpcsched_db_rows'] += ['FROM host WHERE' => [['id' => HPCSCHED_GATE_MAPPED_HOST, 'description' => 'existing', 'poller_id' => 1]]];
		$page = new ClustersPage($this->clusters, new PollerRepository(false), new DeviceAccess(static fn (int $id): bool => true), new CactiObjectRepository(false), $this->provisioner, $create, true);

		ob_start();
		$page->renderDevice($this->clusters->get(1));
		$html = (string) ob_get_clean();

		expect(str_contains($html, 'value="create_device"'))->toBe($shown)
			->and(str_contains($html, 'value="map_device"'))->toBe($shown)
			->and(str_contains($html, 'permission to change devices'))->toBe(!$shown);
	})->with([
		'with host.php'    => [true, true],
		'without host.php' => [false, false],
	]);

	it('offers Create Device and Map Device only to users with Cacti\'s New Graphs permission', function (bool $graphs) {
		$GLOBALS['__hpcsched_db_rows'] += ['FROM host WHERE' => [['id' => HPCSCHED_GATE_MAPPED_HOST, 'description' => 'existing', 'poller_id' => 1]]];
		$page = new ClustersPage($this->clusters, new PollerRepository(false), new DeviceAccess(static fn (int $id): bool => true), new CactiObjectRepository(false), $this->provisioner, true, $graphs);

		ob_start();
		$page->renderDevice($this->clusters->get(1));
		$html = (string) ob_get_clean();

		expect(str_contains($html, 'value="create_device"'))->toBe($graphs)
			->and(str_contains($html, 'value="map_device"'))->toBe($graphs)
			->and(str_contains($html, 'permission to create graphs'))->toBe(!$graphs);
	})->with([
		'with graphs_new.php'    => [true],
		'without graphs_new.php' => [false],
	]);

	it('offers Add Missing Graphs only to users with Cacti\'s Devices and New Graphs permissions', function (bool $devices, bool $graphs) {
		$GLOBALS['__hpcsched_db_rows'] = hpcsched_gate_mapped_rows();
		$page                          = new ClustersPage($this->clusters, new PollerRepository(false), new DeviceAccess(static fn (int $id): bool => true), new CactiObjectRepository(false), $this->provisioner, $devices, $graphs);

		ob_start();
		$page->renderDevice($this->clusters->get(1));
		$html = (string) ob_get_clean();

		expect(str_contains($html, 'value="attach_device"'))->toBe($devices && $graphs)
			->and(str_contains($html, 'value="unmap_device"'))->toBeTrue()
			->and(str_contains($html, 'permission to create graphs'))->toBe(!$graphs)
			->and(str_contains($html, 'permission to change devices'))->toBe(!$devices);
	})->with([
		'with both'              => [true, true],
		'without host.php'       => [false, true],
		'without graphs_new.php' => [true, false],
		'with neither'           => [false, false],
	]);

	it('offers Reindex Partitions only to users with Cacti\'s Devices or New Graphs permission', function (bool $devices, bool $graphs) {
		$GLOBALS['__hpcsched_db_rows'] = hpcsched_gate_mapped_rows();
		$page                          = new ClustersPage($this->clusters, new PollerRepository(false), new DeviceAccess(static fn (int $id): bool => true), new CactiObjectRepository(false), $this->provisioner, $devices, $graphs);

		ob_start();
		$page->renderDevice($this->clusters->get(1));
		$html = (string) ob_get_clean();

		expect(str_contains($html, 'value="reindex_device"'))->toBe($devices || $graphs)
			->and(str_contains($html, 'value="unmap_device"'))->toBeTrue();
	})->with([
		'with host.php only'       => [true, false],
		'with graphs_new.php only' => [false, true],
		'with neither'             => [false, false],
	]);

	it('offers Install Templates only to users with Cacti\'s Import Templates permission', function (bool $import, bool $shown) {
		$clock = new FixedClock(100000);
		$page  = new HealthPage(new ClusterRepository(false, $clock), new RunRepository(false, $clock), new ViewRepository(false), Settings::fromRow([]), new FreshnessEvaluator($clock), $clock, 60, new DeviceAccess(static fn (int $id): bool => true), new TemplateInstaller('/nonexistent', '/nonexistent', new CactiObjectRepository(false)), $import);

		ob_start();
		$page->render();
		$html = (string) ob_get_clean();

		expect(str_contains($html, 'value="install_templates"'))->toBe($shown)
			->and(str_contains($html, 'permission to import templates'))->toBe(!$shown);
	})->with([
		'with templates_import.php'    => [true, true],
		'without templates_import.php' => [false, false],
	]);
});

describe('page actions', function () {
	it('refuses create_device without Cacti\'s Devices permission', function () {
		$result = hpcsched_run_page('hpcsched_clusters.php', ['action' => 'create_device', 'id' => '1'], ['hpcsched_clusters.php', 'graphs_new.php'], [HPCSCHED_GATE_NEW_HOST]);

		// The text tells this refusal apart from the New Graphs and the
		// missing-templates refusals, which are errors on the same message id.
		expect($result['calls'])->toBe([])
			->and($result['messages'])->toBe([[
				'id'    => 'hpcsched_device',
				'text'  => 'The device was not created: you do not have Cacti\'s permission to create devices (Devices).',
				'level' => MESSAGE_LEVEL_ERROR,
			]]);
	});

	it('creates the device with Cacti\'s Devices permission', function () {
		$result = hpcsched_run_page('hpcsched_clusters.php', ['action' => 'create_device', 'id' => '1'], ['hpcsched_clusters.php', 'host.php', 'graphs_new.php'], [HPCSCHED_GATE_NEW_HOST]);

		expect(hpcsched_called($result))->toBe(['api_device_save', 'api_device_dq_add', 'push_out_host'])
			->and($result['messages'][0]['level'])->toBe(MESSAGE_LEVEL_INFO);
	});

	it('removes a created device that the user\'s device permissions hide', function () {
		$result = hpcsched_run_page('hpcsched_clusters.php', ['action' => 'create_device', 'id' => '1'], ['hpcsched_clusters.php', 'host.php', 'graphs_new.php'], []);

		expect(hpcsched_called($result))->toBe(['api_device_save', 'api_device_remove'])
			->and($result['messages'][0]['level'])->toBe(MESSAGE_LEVEL_ERROR);
	});

	it('refuses :action without Cacti\'s New Graphs permission', function (string $action, array $realms, bool $mapped) {
		$result = hpcsched_run_page('hpcsched_clusters.php', ['action' => $action, 'id' => '1', 'host_id' => (string) HPCSCHED_GATE_MAPPED_HOST], $realms, [HPCSCHED_GATE_NEW_HOST, HPCSCHED_GATE_MAPPED_HOST], $mapped ? hpcsched_gate_mapped_rows() : hpcsched_gate_unmapped_rows());

		expect($result['calls'])->toBe([])
			->and($result['messages'])->toHaveCount(1)
			->and($result['messages'][0]['level'])->toBe(MESSAGE_LEVEL_ERROR)
			->and($result['messages'][0]['text'])->toContain('New Graphs');
	})->with([
		'create_device' => ['create_device', ['hpcsched_clusters.php', 'host.php'], false],
		'map_device'    => ['map_device', ['hpcsched_clusters.php'], false],
		'attach_device' => ['attach_device', ['hpcsched_clusters.php'], true],
	]);

	// Adding a data query to an existing device is a Devices action in
	// Cacti (host.php), and both actions add the plugin's query.
	it('refuses :action without Cacti\'s Devices permission', function (string $action, bool $mapped) {
		$result = hpcsched_run_page('hpcsched_clusters.php', ['action' => $action, 'id' => '1', 'host_id' => (string) HPCSCHED_GATE_MAPPED_HOST], ['hpcsched_clusters.php', 'graphs_new.php'], [HPCSCHED_GATE_MAPPED_HOST], $mapped ? hpcsched_gate_mapped_rows() : hpcsched_gate_unmapped_rows());

		expect($result['calls'])->toBe([])
			->and($result['messages'])->toBe([[
				'id'    => 'hpcsched_device',
				'text'  => 'Nothing was changed: mapping a device or adding its graphs needs Cacti\'s permission to change devices (Devices).',
				'level' => MESSAGE_LEVEL_ERROR,
			]]);
	})->with([
		'map_device'    => ['map_device', false],
		'attach_device' => ['attach_device', true],
	]);

	it('runs :action with Cacti\'s Devices and New Graphs permissions', function (string $action, bool $mapped) {
		$result = hpcsched_run_page('hpcsched_clusters.php', ['action' => $action, 'id' => '1', 'host_id' => (string) HPCSCHED_GATE_MAPPED_HOST], ['hpcsched_clusters.php', 'host.php', 'graphs_new.php'], [HPCSCHED_GATE_MAPPED_HOST], $mapped ? hpcsched_gate_mapped_rows() : hpcsched_gate_unmapped_rows());

		expect(hpcsched_called($result))->toBe(['api_device_dq_add', 'push_out_host'])
			->and($result['messages'][0]['level'])->toBe(MESSAGE_LEVEL_INFO);
	})->with([
		'map_device'    => ['map_device', false],
		'attach_device' => ['attach_device', true],
	]);

	/*
	 * Cacti offers Re-Index on host.php (Devices) and graphs_new.php (New
	 * Graphs), and every reindex applies the automation graph rules an
	 * administrator enabled. The plugin asks for either permission, and then
	 * only calls run_data_query() with the device and its query.
	 */
	it('refuses reindex_device without Cacti\'s Devices or New Graphs permission', function () {
		$result = hpcsched_run_page('hpcsched_clusters.php', ['action' => 'reindex_device', 'id' => '1'], ['hpcsched_clusters.php'], [HPCSCHED_GATE_MAPPED_HOST], hpcsched_gate_mapped_rows());

		expect($result['calls'])->toBe([])
			->and($result['messages'])->toBe([[
				'id'    => 'hpcsched_device',
				'text'  => 'The partitions were not reindexed: reindexing needs Cacti\'s Devices or New Graphs permission.',
				'level' => MESSAGE_LEVEL_ERROR,
			]]);
	});

	it('reindexes with Cacti\'s :realm permission and creates no graph itself', function (string $realm) {
		$result = hpcsched_run_page('hpcsched_clusters.php', ['action' => 'reindex_device', 'id' => '1'], ['hpcsched_clusters.php', $realm], [HPCSCHED_GATE_MAPPED_HOST], hpcsched_gate_mapped_rows());

		expect($result['calls'])->toBe([['run_data_query', [HPCSCHED_GATE_MAPPED_HOST, 9]]])
			->and($result['messages'][0]['level'])->toBe(MESSAGE_LEVEL_INFO);
	})->with([
		'host.php'       => ['host.php'],
		'graphs_new.php' => ['graphs_new.php'],
	]);

	it('refuses install_templates without Cacti\'s Import Templates permission', function () {
		$result = hpcsched_run_page('hpcsched_health.php', ['action' => 'install_templates'], ['hpcsched_clusters.php'], []);

		expect($result['options'])->not->toHaveKey(TemplateInstaller::FAILURE_SETTING)
			->and($result['log'])->toBe([])
			->and($result['messages'])->toHaveCount(1)
			->and($result['messages'][0]['level'])->toBe(MESSAGE_LEVEL_ERROR);
	});

	it('runs the template install with Cacti\'s Import Templates permission', function () {
		$result = hpcsched_run_page('hpcsched_health.php', ['action' => 'install_templates'], ['hpcsched_clusters.php', 'templates_import.php'], []);

		// The stand-in root has no resource directory, so the install is
		// attempted and records why it failed.
		expect($result['options'])->toHaveKey(TemplateInstaller::FAILURE_SETTING)
			->and($result['messages'][0]['id'])->toBe('hpcsched_templates');
	});
});
