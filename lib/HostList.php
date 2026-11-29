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
 * Bounded Slurm hostlist expression expander (for example "c[01-04,08]" or
 * "gpu01,gpu02") used to determine which compute nodes are covered by a
 * maintenance reservation.
 */
final class HostList {
	/** Maximum expansion. */
	public const MAX_EXPANSION = 10000;

	/**
	 * Expand a Slurm hostlist expression up to $limit entries.
	 *
	 * @param string $expression
	 * @param int    $limit
	 * @return list<string>
	 */
	public static function expand(string $expression, int $limit = self::MAX_EXPANSION): array {
		return self::expandChecked($expression, $limit)['nodes'];
	}

	/**
	 * Expand a Slurm hostlist expression and report whether the expansion was
	 * complete. When any token or range exceeds $limit or is malformed, complete
	 * is false so callers can avoid destructive reconciliation actions.
	 *
	 * @param string $expression
	 * @param int    $limit
	 * @return array{nodes: list<string>, complete: bool}
	 */
	public static function expandChecked(string $expression, int $limit = self::MAX_EXPANSION): array {
		$expression = trim($expression);

		if ($expression === '') {
			return ['nodes' => [], 'complete' => true];
		}

		$tokens   = self::splitTopLevel($expression);
		$out      = [];
		$complete = true;

		if ($limit < 1) {
			return ['nodes' => [], 'complete' => $tokens === []];
		}

		foreach ($tokens as $token) {
			$remaining = $limit - count($out);

			if ($remaining <= 0) {
				$complete = false;

				break;
			}

			foreach (self::expandToken($token, $remaining, $complete) as $name) {
				if (count($out) >= $limit) {
					$complete = false;

					return ['nodes' => array_values(array_unique($out)), 'complete' => false];
				}

				$out[] = $name;
			}
		}

		return ['nodes' => array_values(array_unique($out)), 'complete' => $complete];
	}

	/**
	 * Split comma-separated tokens while keeping bracketed ranges intact.
	 *
	 * @return list<string>
	 */
	private static function splitTopLevel(string $expr): array {
		$parts = [];
		$buf   = '';
		$depth = 0;
		$len   = strlen($expr);

		for ($i = 0; $i < $len; $i++) {
			$c = $expr[$i];

			if ($c === '[') {
				$depth++;
				$buf .= $c;
			} elseif ($c === ']') {
				$depth = max(0, $depth - 1);
				$buf  .= $c;
			} elseif ($c === ',' && $depth === 0) {
				if (trim($buf) !== '') {
					$parts[] = trim($buf);
				}

				$buf = '';
			} else {
				$buf .= $c;
			}
		}

		if (trim($buf) !== '') {
			$parts[] = trim($buf);
		}

		return $parts;
	}

	/**
	 * Expand a single hostlist token while tracking completeness against $remaining.
	 *
	 * @param string $token
	 * @param int    $remaining
	 * @param bool   $complete
	 * @return list<string>
	 */
	private static function expandToken(string $token, int $remaining, bool &$complete): array {
		if ($remaining <= 0) {
			$complete = false;

			return [];
		}

		$open  = strpos($token, '[');
		$close = $open !== false ? strpos($token, ']', $open) : false;

		if ($open === false) {
			if (str_contains($token, ']')) {
				$complete = false;

				return [];
			}

			return [$token];
		}

		if ($close === false) {
			$complete = false;

			return [];
		}

		$prefix = substr($token, 0, $open);
		$inner  = substr($token, $open + 1, $close - $open - 1);
		$suffix = substr($token, $close + 1);
		$values = [];

		foreach (explode(',', $inner) as $part) {
			$part = trim($part);

			if ($part === '') {
				$complete = false;

				continue;
			}

			if (preg_match('/^([0-9]+)-([0-9]+)$/', $part, $m) === 1) {
				if (strlen($m[1]) > 15 || strlen($m[2]) > 15) {
					$complete = false;

					continue;
				}

				$start = (int) $m[1];
				$end   = (int) $m[2];
				$width = strlen($m[1]);

				if ($end < $start || ($end - $start + 1) > ($remaining - count($values))) {
					$complete = false;

					continue;
				}

				for ($n = $start; $n <= $end; $n++) {
					$values[] = str_pad((string) $n, $width, '0', STR_PAD_LEFT);
				}
			} elseif (preg_match('/^[A-Za-z0-9_-]+$/', $part) === 1) {
				if (count($values) >= $remaining) {
					$complete = false;

					continue;
				}

				$values[] = $part;
			} else {
				$complete = false;
			}
		}

		$out = [];

		foreach ($values as $val) {
			$left = $remaining - count($out);

			if ($left <= 0) {
				$complete = false;

				break;
			}

			foreach (self::expandToken($prefix . $val . $suffix, $left, $complete) as $expanded) {
				if (count($out) >= $remaining) {
					$complete = false;

					return $out;
				}

				$out[] = $expanded;
			}
		}

		return $out;
	}
}
