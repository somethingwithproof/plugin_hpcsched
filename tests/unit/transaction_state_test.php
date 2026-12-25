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

use Somethingwithproof\Hpcsched\TransactionStateRepository;

beforeEach(function () {
	$GLOBALS['__hpcsched_db_exec'] = [];
	$GLOBALS['__hpcsched_db_fail'] = [];
});

afterEach(function () {
	$GLOBALS['__hpcsched_in_tx'] = [];
	$GLOBALS['__hpcsched_db_fail'] = [];
});

function hpcsched_state_sql(): array {
	return array_column($GLOBALS['__hpcsched_db_exec'], 'sql');
}

it('commits only the transaction it began', function () {
	expect(TransactionStateRepository::begin(false))->toBeTrue()
		->and(TransactionStateRepository::held(false))->toBeTrue()
		->and(TransactionStateRepository::commit(false))->toBeTrue()
		->and(hpcsched_state_sql())->toBe(['BEGIN', 'COMMIT']);

	// After a deadlock the savepoint is gone, even when a repeated statement
	// has opened another transaction.
	TransactionStateRepository::begin(false);
	$GLOBALS['__hpcsched_in_tx'] = [0];
	expect(TransactionStateRepository::commit(false))->toBeFalse()
		->and(array_count_values(hpcsched_state_sql())['COMMIT'])->toBe(1);
});

it('runs a write without the retry that Cacti ties to its logging', function () {
	expect(TransactionStateRepository::write('DELETE FROM t WHERE id = ?', [1], false))->toBeTrue()
		->and($GLOBALS['__hpcsched_db_log'])->toBeFalse();

	$GLOBALS['__hpcsched_db_fail'] = ['DELETE FROM t'];
	expect(TransactionStateRepository::write('DELETE FROM t WHERE id = ?', [1], false))->toBeFalse()
		->and(hpcsched_state_sql())->toHaveCount(2);
});

it('rolls back in SQL, and through Cacti only when that fails', function () {
	// Two entries in the second case: the refused statement and Cacti's call.
	expect(TransactionStateRepository::rollback(false))->toBeTrue()
		->and(hpcsched_state_sql())->toBe(['ROLLBACK']);

	$GLOBALS['__hpcsched_db_fail'] = ['ROLLBACK'];
	expect(TransactionStateRepository::rollback(false))->toBeTrue()
		->and(hpcsched_state_sql())->toBe(['ROLLBACK', 'ROLLBACK', 'ROLLBACK']);
});

it('sees a transaction of the caller on MariaDB', function () {
	$GLOBALS['__hpcsched_in_tx'] = [1, 0];

	expect(TransactionStateRepository::active(false))->toBeTrue()
		->and(TransactionStateRepository::active(false))->toBeFalse()
		->and(hpcsched_state_sql())->toBe([]);
});

it('sees a transaction of the caller on MySQL, which refuses the query', function (mixed $refused) {
	$GLOBALS['__hpcsched_tx_open'] = false;
	$GLOBALS['__hpcsched_in_tx']   = [$refused];
	expect(TransactionStateRepository::active(false))->toBeFalse();

	db_begin_transaction();
	$GLOBALS['__hpcsched_in_tx'] = [$refused];
	expect(TransactionStateRepository::active(false))->toBeTrue()
		->and(array_slice(hpcsched_state_sql(), -2))->toBe(['SAVEPOINT plugin_hpcsched_state', 'RELEASE SAVEPOINT plugin_hpcsched_state']);

	db_rollback_transaction();
})->with(['null' => [null], 'false' => [false], 'empty' => ['']]);
