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

namespace Somethingwithproof\Hpcsched;

/**
 * One reservation. The node list stays a Slurm hostlist expression; the
 * plugin never expands hostlists in PHP.
 */
final readonly class ReservationRecord {
	/**
	 * @param list<string> $flags
	 */
	public function __construct(
		public string $name,
		public array $flags,
		public string $nodeList,
		public int $start,
		public int $end,
	) {
	}

	/**
	 * SnapshotRepository stores reservation flags as comma-separated tokens.
	 *
	 * @return list<string>
	 */
	public static function storedFlags(string $flags): array {
		return array_map('trim', explode(',', strtoupper($flags)));
	}

	/**
	 * Active at.
	 *
	 * @param int $time
	 * @return bool
	 */
	public function activeAt(int $time): bool {
		return $this->start <= $time && ($this->end === 0 || $time < $this->end);
	}
}
