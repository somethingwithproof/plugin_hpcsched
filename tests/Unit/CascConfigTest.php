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
use Somethingwithproof\Hpcsched\ConfigCodec;
use Somethingwithproof\Hpcsched\ConfigException;
use Somethingwithproof\Hpcsched\ConfigRepository;
use Somethingwithproof\Hpcsched\ConfigService;
use Somethingwithproof\Hpcsched\FixedClock;
use Somethingwithproof\Hpcsched\SettingsRepository;

function hpcsched_seed_casc_db(): void {
	$now = 1800000000;

	$GLOBALS['__hpcsched_db_exec']  = [];
	$GLOBALS['__hpcsched_db_reads'] = [];
	$GLOBALS['__hpcsched_db_rows']  = [
		'FROM settings WHERE name IN'  => [
			['name' => 'hpcsched_data_parser', 'value' => 'v0.0.44'],
			['name' => 'hpcsched_call_timeout', 'value' => '20'],
		],
		'FROM plugin_hpcsched_cluster' => [[
			'id'                   => 1,
			'name'                 => 'prod-slurm',
			'poller_id'            => 1,
			'host_id'              => 42,
			'admin_state'          => 'enabled',
			'transport'            => 'rest',
			'collect_interval'     => 60,
			'slurm_conf'           => '',
			'rest_url'             => 'https://slurm.example.org:6820',
			'rest_user'            => 'cacti',
			'token_file'           => '/etc/cacti/hpcsched/prod.jwt',
			'collect_reservations' => 1,
			'collect_shares'       => 1,
			'created_at'           => $now - 3600,
			'updated_at'           => $now - 60,
		]],
	];
}

function hpcsched_casc_service(): ConfigService {
	$clock = new FixedClock(1800000000);

	return new ConfigService(
		new SettingsRepository(false),
		new ClusterRepository(false, $clock),
		new ConfigRepository(false),
	);
}

it('exports YAML and XML with token_file redacted and round-trips cleanly', function () {
	hpcsched_seed_casc_db();
	$service = hpcsched_casc_service();

	$yaml = $service->export(ConfigCodec::YAML);
	$xml  = $service->export(ConfigCodec::XML);

	expect($yaml)->not->toContain('/etc/cacti/hpcsched/prod.jwt')
		->and($yaml)->toContain(ConfigService::REDACTED)
		->and($xml)->not->toContain('/etc/cacti/hpcsched/prod.jwt')
		->and($xml)->toContain(ConfigService::REDACTED);

	$fromYaml = ConfigCodec::parse(ConfigCodec::YAML, $yaml);
	$fromXml  = ConfigCodec::parse(ConfigCodec::XML, $xml);

	expect($service->validate($fromYaml))->toBe([])
		->and($service->validate($fromXml))->toBe([])
		->and($service->plan($fromYaml)->isEmpty())->toBeTrue()
		->and($service->plan($fromXml)->isEmpty())->toBeTrue();
});

it('rejects XML with DOCTYPE/XXE declarations and inline credentials in YAML', function () {
	hpcsched_seed_casc_db();
	$service = hpcsched_casc_service();

	$xxe = '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><hpcsched schema_version="1"/>';

	expect(fn () => ConfigCodec::parse(ConfigCodec::XML, $xxe))->toThrow(ConfigException::class);

	$badYaml = "schema_version: 1\nclusters:\n  - name: evil\n    transport: rest\n    rest_url: https://slurm.example.org:6820\n    jwt: secret-value\n";
	$errors  = $service->validate(ConfigCodec::parse(ConfigCodec::YAML, $badYaml));

	expect(implode("\n", $errors))->toContain('inline credentials are forbidden');
});

it('computes a deterministic plan hash and gates apply behind confirmation hash matching', function () {
	hpcsched_seed_casc_db();
	$service = hpcsched_casc_service();

	$yaml = "schema_version: 1\nsettings:\n  hpcsched_call_timeout: 45\nclusters:\n  - name: prod-slurm\n    poller_id: 2\n    admin_state: enabled\n    transport: rest\n    collect_interval: 120\n    rest_url: https://slurm.example.org:6820\n    rest_user: cacti\n    token_file: \"[REDACTED]\"\n    collect_reservations: true\n    collect_shares: true\n";
	$tree = ConfigCodec::parse(ConfigCodec::YAML, $yaml);

	$plan1 = $service->plan($tree);
	$plan2 = $service->plan($tree);

	expect($plan1->hasErrors())->toBeFalse()
		->and($plan1->isEmpty())->toBeFalse()
		->and($plan1->id())->toBe($plan2->id())
		->and(strlen($plan1->id()))->toBe(16);

	$wrong = $service->apply($tree, 'deadbeefdeadbeef');
	expect($wrong)->not->toBeEmpty()
		->and($GLOBALS['__hpcsched_db_exec'])->toBe([]);

	$ok = $service->apply($tree, $plan1->id());
	expect($ok)->toBe([])
		->and($GLOBALS['__hpcsched_db_exec'])->not->toBeEmpty();
});

it('reports a failed retarget and accepts a cluster save that also releases multiple mappings', function () {
	hpcsched_seed_casc_db();
	$service = hpcsched_casc_service();
	$yaml = "schema_version: 1\nclusters:\n  - name: prod-slurm\n    poller_id: 2\n    transport: commands\n";
	$tree = ConfigCodec::parse(ConfigCodec::YAML, $yaml);
	$hash = $service->plan($tree)->id();

	try {
		$GLOBALS['__hpcsched_db_fail'] = ['plugin_hpcsched_node_map'];
		expect($service->apply($tree, $hash))->toBe(['Failed to update cluster prod-slurm']);

		$GLOBALS['__hpcsched_db_fail'] = [];
		$GLOBALS['__hpcsched_affected'] = 3;
		expect($service->apply($tree, $hash))->toBe([]);
	} finally {
		$GLOBALS['__hpcsched_db_fail'] = [];
		$GLOBALS['__hpcsched_affected'] = 1;
	}
});

it('binds token_file into the confirmation hash while keeping plan preview redacted', function () {
	hpcsched_seed_casc_db();
	$service = hpcsched_casc_service();

	$yamlA = "schema_version: 1\nclusters:\n  - name: prod-slurm\n    transport: rest\n    rest_url: https://slurm.example.org:6820\n    rest_user: cacti\n    token_file: /etc/cacti/hpcsched/a.jwt\n";
	$yamlB = "schema_version: 1\nclusters:\n  - name: prod-slurm\n    transport: rest\n    rest_url: https://slurm.example.org:6820\n    rest_user: cacti\n    token_file: /etc/cacti/hpcsched/b.jwt\n";

	$treeA = ConfigCodec::parse(ConfigCodec::YAML, $yamlA);
	$treeB = ConfigCodec::parse(ConfigCodec::YAML, $yamlB);
	$planA = $service->plan($treeA);
	$planB = $service->plan($treeB);

	expect($planA->hasErrors())->toBeFalse()
		->and($planB->hasErrors())->toBeFalse()
		->and($planA->id())->not->toBe($planB->id())
		->and(implode("\n", $planA->lines()))->not->toContain('a.jwt')
		->and(implode("\n", $planB->lines()))->not->toContain('b.jwt')
		->and($service->apply($treeB, $planA->id()))->not->toBeEmpty();
});

it('rejects mistyped cluster fields, invalid rest_url, and normalizes allowlist settings', function () {
	hpcsched_seed_casc_db();
	$GLOBALS['__hpcsched_db_rows']['FROM settings WHERE name IN'][] = [
		'name'  => 'hpcsched_rest_hosts',
		'value' => 'slurm.example.org:6820',
	];
	$GLOBALS['__hpcsched_db_rows']['FROM settings WHERE name IN'][] = [
		'name'  => 'hpcsched_token_dirs',
		'value' => '/etc/cacti/hpcsched',
	];
	$service = hpcsched_casc_service();

	// Wrong types for supplied cluster fields must be rejected, never defaulted.
	$badTypes = "schema_version: 1\nclusters:\n"
		. "  - name: bad-poller\n    transport: commands\n    poller_id: \"2\"\n"
		. "  - name: bad-state\n    transport: commands\n    admin_state: false\n"
		. "  - name: bad-interval\n    transport: commands\n    collect_interval: \"60\"\n"
		. "  - name: bad-flag\n    transport: commands\n    collect_shares: \"true\"\n"
		. "  - name: bad-url\n    transport: rest\n    rest_url: not-a-url\n"
		. "  - name: disallowed-host\n    transport: rest\n    rest_url: https://other.example.org:6820\n";

	$errors = $service->validate(ConfigCodec::parse(ConfigCodec::YAML, $badTypes));
	$joined = implode("\n", $errors);

	expect($joined)->toContain('poller_id must be an integer')
		->and($joined)->toContain('invalid admin_state')
		->and($joined)->toContain('collect_interval must be an integer')
		->and($joined)->toContain('collect_shares must be a boolean')
		->and($joined)->toContain('invalid rest_url')
		->and($joined)->toContain('rest_url host is not permitted');

	// Non-canonical allowlist casing/trailing slash normalizes to match current settings cleanly.
	$canonicalYaml = "schema_version: 1\nsettings:\n  hpcsched_rest_hosts: \"SLURM.EXAMPLE.ORG:6820\"\n  hpcsched_token_dirs: \"/etc/cacti/hpcsched/\"\n";
	$canonicalPlan = $service->plan(ConfigCodec::parse(ConfigCodec::YAML, $canonicalYaml));

	expect($canonicalPlan->hasErrors())->toBeFalse()
		->and($canonicalPlan->isEmpty())->toBeTrue();
});

it('rejects duplicate XML sections and invalid XML boolean values', function () {
	$dupSettings = '<?xml version="1.0"?><hpcsched-config schema_version="1"><settings><setting name="hpcsched_call_timeout" type="int">20</setting></settings><settings><setting name="hpcsched_max_output" type="int">64</setting></settings></hpcsched-config>';
	$dupClusters = '<?xml version="1.0"?><hpcsched-config schema_version="1"><clusters><cluster name="a" transport="commands"/></clusters><clusters><cluster name="b" transport="commands"/></clusters></hpcsched-config>';
	$badAttrBool = '<?xml version="1.0"?><hpcsched-config schema_version="1"><clusters><cluster name="a" transport="commands" collect_shares="tru"/></clusters></hpcsched-config>';
	$badSetBool  = '<?xml version="1.0"?><hpcsched-config schema_version="1"><settings><setting name="hpcsched_uninstall_keep_tables" type="bool">tru</setting></settings></hpcsched-config>';

	expect(fn () => ConfigCodec::parse(ConfigCodec::XML, $dupSettings))->toThrow(ConfigException::class)
		->and(fn () => ConfigCodec::parse(ConfigCodec::XML, $dupClusters))->toThrow(ConfigException::class)
		->and(fn () => ConfigCodec::parse(ConfigCodec::XML, $badAttrBool))->toThrow(ConfigException::class)
		->and(fn () => ConfigCodec::parse(ConfigCodec::XML, $badSetBool))->toThrow(ConfigException::class);
});
