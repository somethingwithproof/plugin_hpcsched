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
 * Only fresh, unambiguous proposals can be confirmed. Existing mappings
 * reserve their devices even when their scheduler node is absent.
 *
 * @phpstan-type ExpiredLink array{schedule_id: int, schedule_name: string, host_id: int, start_time: int, end_time: int}
 */
final readonly class NodeMappingPlan {
	/**
	 * @param list<array{node_name: string, hostname: string, address: string, state: string, host_id: ?int, device_hostname: string, description: string, tier: ?int, claimed_by_clusters: list<int>, expired_link?: ExpiredLink}> $mappings
	 */
	private function __construct(public string $id, public array $mappings) {
	}

	/**
	 * @param list<array{name: string, hostname: string, address: string}> $nodes
	 * @param list<array{id: int, hostname: string, description: string}> $hosts
	 * @param array<string, array{host_id: int, match_state: string, match_tier: int, source: string}> $saved
	 * @param array<string, true> $collisions active names colliding with a different saved spelling
	 * @param array<int, list<int>> $otherClaims device ID to other cluster IDs
	 */
	public static function build(
		Cluster $cluster, array $nodes, array $hosts, array $saved,
		array $collisions = [], array $otherClaims = [],
	): self {
		$matches = (new NodeMatcher())->match($nodes, $hosts);
		$devices = array_column($hosts, null, 'id');
		$claims  = [];

		foreach ($saved as $name => $map) {
			if ($map['host_id'] > 0) {
				$claims[$map['host_id']][] = (string) $name;
			}
			if (!isset($matches[$name])) {
				$nodes[] = ['name' => (string) $name, 'hostname' => '', 'address' => ''];
			}
		}

		$rows = [];

		foreach ($nodes as $node) {
			$name  = $node['name'];
			$match = $matches[$name] ?? null;
			$map   = $saved[$name] ?? null;
			$id    = $match?->hostId;
			$tier  = $match?->tier;
			$state = $match?->state->value ?? 'absent';

			if ($match === null || ($map !== null && $map['match_state'] === 'confirmed')) {
				$state = $match === null ? 'absent' : 'confirmed';
				$id    = $map['host_id'] ?? null;
				$tier  = $map['match_tier'] ?? null;

				// Do not offer a missing or soft-deleted device as a live mapping.
				if ($id === null || !isset($devices[$id])) {
					$state = $match === null ? 'absent' : 'conflict';
					$id    = null;
					$tier  = null;
				}
			} elseif (isset($collisions[$name])) {
				$state = 'conflict';
			} elseif ($id !== null && isset($otherClaims[$id])) {
				$state = 'ambiguous';
			} elseif ($id !== null && (
				($map !== null && ($map['source'] !== 'auto' || ($map['host_id'] !== 0 && $map['host_id'] !== $id)))
				|| (isset($claims[$id]) && $claims[$id] !== [$name])
			)) {
				$state = 'conflict';
			}

			$rows[] = [
				'node_name'       => $name,
				'hostname'        => $node['hostname'],
				'address'         => $node['address'],
				'state'           => $state,
				'host_id'         => $id,
				'device_hostname' => $id === null ? '' : $devices[$id]['hostname'],
				'description'     => $id === null ? '' : $devices[$id]['description'],
				'tier'            => $tier,
				'claimed_by_clusters' => $id === null ? [] : ($otherClaims[$id] ?? []),
			];
		}

		// Repository reads are ordered. A refresh of the same identities
		// must not invalidate a review simply because a node changed state.
		$input = [$cluster->id, $cluster->name, $cluster->pollerId, $cluster->updatedAt, $rows, $saved];

		return new self(substr(hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)), 0, 16), $rows);
	}

	/**
	 * Retirement never confirms unrelated proposals or transfers a grant.
	 *
	 * @param ExpiredLink|null $expiredLink
	 */
	public function retirement(string $name, ?array $expiredLink = null): self {
		foreach ($this->mappings as $row) {
			if ($row['node_name'] === $name && $row['state'] === 'absent') {
				$row['state'] = 'retire';

				$input = 'retire:' . $this->id . ':' . $name;
				if ($expiredLink !== null) {
					$row['expired_link'] = $expiredLink;
					$input = json_encode([$input, $expiredLink], JSON_THROW_ON_ERROR);
				}

				return new self(substr(hash('sha256', $input), 0, 16), [$row]);
			}
		}

		throw new \RuntimeException('Only an absent node can be retired.');
	}
}
