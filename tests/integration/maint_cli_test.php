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

it('rejects an invalid node state policy before sync-maint can apply the default', function (array $options) {
	$cacti = rtrim((string) getenv('CACTI_PATH'), '/');
	$command = [PHP_BINARY, $cacti . '/plugins/hpcsched/cli/hpcsched.php', 'sync-maint', '--cluster=1', '--apply', '--format=json', ...$options];
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cacti);
	expect(is_resource($process))->toBeTrue();
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(2)
		->and($stdout)->toBe('')
		->and($stderr)->toContain('ERROR:', '--states');
})->with([
	'missing value' => [['--states']],
	'empty value' => [['--states=']],
	'unknown value' => [['--states=all']],
	'repeated state' => [['--states=drain,drain']],
	'conflicting options' => [['--states=none', '--states=down']],
	'repeated option' => [['--states=down', '--states=down']],
	'misspelled option' => [['--state=drain']],
]);
