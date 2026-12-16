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
 * Persistence and read queries for Slurm node-to-Cacti-host mappings
 * (plugin_hpcsched_node_map) and snapshot node/reservation reads.
 *
 * @phpstan-import-type ExpiredLink from NodeMappingPlan
 */
final class NodeMapRepository {
	/** @var array<int, array{hostname: string, description: string}> */
	private array $beforeSave = [];

	/**
	 * Construct a new NodeMapRepository instance.
	 *
	 * @param \PDO|false $connection
	 * @param Clock $clock
	 */
	public function __construct(private readonly \PDO|false $connection, private readonly Clock $clock) {
	}

	/**
	 * Load Cacti hosts eligible for compute-node matching.
	 *
	 * @return list<array{id: int, hostname: string, description: string}>
	 */
	public function cactiHosts(): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared("SELECT id, hostname, description FROM host WHERE deleted = '' ORDER BY id", [], true, $this->connection)) as $row) {
			$id       = Row::int($row, 'id', 0, 1);
			$hostname = Row::string($row, 'hostname');

			// DeviceProvisioner creates cluster graph placeholders, not compute nodes.
			if ($id > 0 && !str_ends_with(NodeMatcher::norm($hostname), '.hpcsched.invalid')) {
				$out[] = [
					'id'          => $id,
					'hostname'    => $hostname,
					'description' => Row::string($row, 'description'),
				];
			}
		}

		return $out;
	}

	/**
	 * A failed collection retains its old rows. Use the section records
	 * shared with the graph inputs to decide whether those rows are usable.
	 *
	 * @return array<string, SectionRecord>
	 */
	public function sections(int $clusterId): array {
		return (new SeriesRepository($this->connection))->sections($clusterId);
	}

	/**
	 * Load stored snapshot nodes for a cluster.
	 *
	 * @return list<array{name: string, hostname: string, address: string, state: string, raw_state: string, reason: string}>
	 */
	public function clusterNodes(int $clusterId): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared('SELECT name, hostname, address, state, raw_state, reason FROM plugin_hpcsched_node WHERE cluster_id = ? ORDER BY name', [$clusterId], true, $this->connection)) as $row) {
			$out[] = [
				'name'      => Row::string($row, 'name'),
				'hostname'  => Row::string($row, 'hostname'),
				'address'   => Row::string($row, 'address'),
				'state'     => Row::string($row, 'state'),
				'raw_state' => Row::string($row, 'raw_state'),
				'reason'    => Row::string($row, 'reason'),
			];
		}

		return $out;
	}

	/**
	 * Load active or upcoming reservations for a cluster.
	 *
	 * @return list<array{name: string, flags: string, node_list: string, start_time: int, end_time: int}>
	 */
	public function clusterReservations(int $clusterId): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared('SELECT name, flags, node_list, start_time, end_time FROM plugin_hpcsched_reservation WHERE cluster_id = ? ORDER BY name', [$clusterId], true, $this->connection)) as $row) {
			$out[] = [
				'name'       => Row::string($row, 'name'),
				'flags'      => Row::string($row, 'flags'),
				'node_list'  => Row::string($row, 'node_list'),
				'start_time' => Row::int($row, 'start_time', 0, 0),
				'end_time'   => Row::int($row, 'end_time', 0, 0),
			];
		}

		return $out;
	}

	/**
	 * Load saved node-to-host mappings for a cluster.
	 *
	 * @return array<string, array{host_id: int, match_state: string, match_tier: int, source: string}>
	 */
	public function mappings(int $clusterId): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared('SELECT node_name, host_id, match_state, match_tier, source FROM plugin_hpcsched_node_map WHERE cluster_id = ? ORDER BY node_name', [$clusterId], true, $this->connection)) as $row) {
			$name = Row::string($row, 'node_name');

			if ($name !== '') {
				$out[$name] = [
					'host_id'     => Row::int($row, 'host_id', 0, 0),
					'match_state' => Row::string($row, 'match_state'),
					'match_tier'  => Row::int($row, 'match_tier', 0, 0),
					'source'      => Row::string($row, 'source'),
				];
			}
		}

		return $out;
	}

	/**
	 * Let the database compare node names using the mapping key's collation.
	 * Only a byte-for-byte match can refer to the same scheduler identity.
	 *
	 * @return array<string, true>
	 */
	private function savedNameCollisions(int $clusterId): array {
		$sql = 'SELECT n.name AS active_name FROM plugin_hpcsched_node_map AS m
			INNER JOIN plugin_hpcsched_node AS n ON n.cluster_id = m.cluster_id AND n.name = m.node_name
			WHERE m.cluster_id = ? AND CAST(n.name AS BINARY) <> CAST(m.node_name AS BINARY)';
		$collisions = [];

		foreach (Row::rows(db_fetch_assoc_prepared($sql, [$clusterId], true, $this->connection)) as $row) {
			$collisions[Row::string($row, 'active_name')] = true;
		}

		return $collisions;
	}

	/**
	 * Include retained mappings even when their node no longer appears in
	 * a snapshot. Serializable confirmation also locks gaps for new claims.
	 *
	 * @return array<int, list<int>> device ID to other cluster IDs
	 */
	private function otherClaims(int $clusterId): array {
		$sql = 'SELECT DISTINCT host_id, cluster_id FROM plugin_hpcsched_node_map
			WHERE host_id > 0 AND cluster_id <> ? ORDER BY host_id, cluster_id';
		$claims = [];

		foreach (Row::rows(db_fetch_assoc_prepared($sql, [$clusterId], true, $this->connection)) as $row) {
			$claims[Row::int($row, 'host_id')][] = Row::int($row, 'cluster_id');
		}

		return $claims;
	}

	/**
	 * On confirmation, serializable reads hold the link, schedule and host
	 * attachment through commit. An expired link alone cannot prove that
	 * Maint's actual window has ended or that it still belongs to this node.
	 *
	 * @return ExpiredLink|null
	 */
	private function expiredLink(int $clusterId, string $name, int $mappedHost): ?array {
		$links = Row::rows(db_fetch_assoc_prepared(
			'SELECT node_name, schedule_id FROM plugin_hpcsched_maint_link
				WHERE cluster_id = ? AND node_name = ?',
			[$clusterId, $name], true, $this->connection,
		));
		if ($links === []) {
			return null;
		}

		$maint = new MaintRepository($this->connection, $this->clock);
		if (count($links) !== 1 || ($links[0]['node_name'] ?? null) !== $name || !$maint->maintTablesAvailable()) {
			throw new \RuntimeException('The node still owns an active or unverified schedule. Review sync-maint before retiring its mapping.');
		}

		$owned = $maint->ownedSchedule(Row::int($links[0], 'schedule_id'), $clusterId, $name);
		if ($owned === null || ($mappedHost !== 0 && $mappedHost !== $owned['host_id']) || $owned['end_time'] >= $this->clock->now()) {
			throw new \RuntimeException('Cannot verify the expired Maint schedule and its ownership. Review it before retiring the mapping.');
		}

		return $owned;
	}

	/**
	 * Rebuild the preview on confirmation. Serializable reads keep the
	 * cluster, nodes, device candidates and existing mappings stable until
	 * commit, including new devices that would turn a match ambiguous.
	 */
	public function mapNodes(int $clusterId, int $pollerInterval, ?string $confirm = null, ?string $retire = null): NodeMappingPlan {
		$isolation = $confirm === null ? 'REPEATABLE READ' : 'SERIALIZABLE';

		if (!db_execute_prepared("SET TRANSACTION ISOLATION LEVEL $isolation", [], true, $this->connection)
			|| !db_begin_transaction($this->connection)) {
			throw new DatabaseError('Cannot start node mapping transaction.');
		}

		$committed = false;

		try {
			$cluster = (new ClusterRepository($this->connection, $this->clock))->get($clusterId);

			if ($cluster === null || !$cluster->enabled()) {
				throw new \RuntimeException('Cluster does not exist or is disabled.');
			}

			$sections  = $this->sections($clusterId);
			$record    = $sections['nodes'] ?? null;
			$nodes     = $this->clusterNodes($clusterId);
			$evaluator = new FreshnessEvaluator($this->clock);

			if ($record === null || $record->records !== count($nodes) || $record->observedAt <= $cluster->updatedAt
				|| !ClusterValues::usable($cluster, $sections, Section::Nodes, $evaluator, $pollerInterval)) {
				throw new \RuntimeException('A complete, current node snapshot is required.');
			}

			$saved = $this->mappings($clusterId);
			$plan  = NodeMappingPlan::build(
				$cluster, $nodes, $this->cactiHosts(), $saved,
				$this->savedNameCollisions($clusterId), $this->otherClaims($clusterId),
			);

			if ($retire !== null) {
				$target = $saved[$retire] ?? null;
				if ($target === null || !(($target['source'] === 'cli' && $target['match_state'] === 'confirmed')
					|| ($target['source'] === 'auto' && $target['match_state'] === 'unmatched' && $target['host_id'] === 0))) {
					throw new \RuntimeException('Only CLI confirmations and empty automatic mappings can be retired.');
				}

				$plan = $plan->retirement($retire, $this->expiredLink($clusterId, $retire, $target['host_id']));
			}

			if (!$this->inTransaction()) {
				throw new DatabaseError('Node mapping transaction ended during preview.');
			}

			if ($confirm === null) {
				return $plan;
			}

			if (!hash_equals($plan->id, $confirm)) {
				throw new \RuntimeException('The mapping plan changed or the hash is incorrect. Preview again.');
			}

			foreach ($plan->mappings as $row) {
				if ($row['state'] === 'retire') {
					if (isset($row['expired_link'])) {
						// Leave Maint's schedule and attachment intact as history.
						$link = $row['expired_link'];
						$sql = 'DELETE FROM plugin_hpcsched_maint_link WHERE cluster_id = ? AND node_name = ? AND host_id = ?
							AND schedule_id = ? AND start_time = ? AND end_time = ?';
						$params = [$clusterId, $row['node_name'], $link['host_id'], $link['schedule_id'], $link['start_time'], $link['end_time']];
						if (!db_execute_prepared($sql, $params, false, $this->connection) || db_affected_rows($this->connection) !== 1) {
							throw new DatabaseError('Cannot retire the expired schedule link. Preview again.');
						}
					}

					$target = $saved[$row['node_name']];
					$sql = 'DELETE FROM plugin_hpcsched_node_map WHERE cluster_id = ? AND node_name = ? AND host_id = ?
						AND source = ? AND match_state = ?';
					$params = [$clusterId, $row['node_name'], $target['host_id'], $target['source'], $target['match_state']];

					if (!db_execute_prepared($sql, $params, false, $this->connection) || db_affected_rows($this->connection) !== 1) {
						throw new DatabaseError('Cannot retire the mapping. Preview again.');
					}

					continue;
				}

				if ($row['state'] !== 'proposed') {
					continue;
				}

				// Disable automatic retries: Cacti can retry a deadlocked
				// statement outside the transaction that validated the plan.
				$values = [$row['host_id'], 'confirmed', $row['tier'], 'cli', $this->clock->now()];
				$key    = [$clusterId, $row['node_name']];

				if (isset($saved[$row['node_name']])) {
					$sql = "UPDATE plugin_hpcsched_node_map SET host_id = ?, match_state = ?, match_tier = ?, source = ?, updated_at = ?
						WHERE cluster_id = ? AND node_name = ? AND source = 'auto' AND match_state <> 'confirmed'";
					$params = array_merge($values, $key);
				} else {
					$sql = 'INSERT INTO plugin_hpcsched_node_map (cluster_id, node_name, host_id, match_state, match_tier, source, updated_at)
						VALUES (?, ?, ?, ?, ?, ?, ?)';
					$params = array_merge($key, $values);
				}

				if (!db_execute_prepared($sql, $params, false, $this->connection) || db_affected_rows($this->connection) !== 1) {
					throw new DatabaseError('Cannot save the node mappings. Preview again.');
				}
			}

			// Cacti 1.2.31 checks the default connection even when passed a PDO.
			$committed = $this->inTransaction()
				&& ClusterValues::usable($cluster, $sections, Section::Nodes, new FreshnessEvaluator($this->clock), $pollerInterval)
				&& ($this->connection === false ? db_commit_transaction() : $this->connection->commit());

			if (!$committed) {
				throw new DatabaseError('Cannot commit the node mappings. Preview again.');
			}

			return $plan;
		} finally {
			if (!$committed && $this->inTransaction()) {
				db_rollback_transaction($this->connection);
			}
		}
	}

	/**
	 * A deadlock can end a transaction during a read.
	 *
	 * @phpstan-impure
	 */
	private function inTransaction(): bool {
		return (int) db_fetch_cell_prepared('SELECT @@in_transaction', [], '', true, $this->connection) === 1;
	}

	/**
	 * Save mapping.
	 *
	 * @param int $clusterId
	 * @param NodeMatch $match
	 * @param string $source
	 * @return bool
	 */
	public function saveMapping(int $clusterId, NodeMatch $match, string $source = 'auto'): bool {
		return db_execute_prepared(
			'INSERT INTO plugin_hpcsched_node_map (cluster_id, node_name, host_id, match_state, match_tier, source, updated_at)
			VALUES (?, ?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE host_id = VALUES(host_id), match_state = VALUES(match_state), match_tier = VALUES(match_tier), source = VALUES(source), updated_at = VALUES(updated_at)',
			[$clusterId, $match->nodeName, $match->hostId ?? 0, $match->state->value, $match->tier ?? 0, $source, $this->clock->now()],
			true,
			$this->connection,
		) !== false;
	}

	/**
	 * Compare persisted names because other hooks may change the save payload.
	 *
	 * @return array{hostname: string, description: string}|null
	 */
	private function deviceNames(int $hostId): ?array {
		$row = db_fetch_row_prepared('SELECT hostname, description FROM host WHERE id = ?', [$hostId], true, $this->connection);

		if (!is_array($row)) {
			Log::error(sprintf('Cannot check device %d for renamed node mappings', $hostId));

			return null;
		}

		return $row === [] ? null : [
			'hostname'    => NodeMatcher::norm(Row::string($row, 'hostname')),
			'description' => NodeMatcher::norm(Row::string($row, 'description')),
		];
	}

	/** A retry replaces any previous snapshot left by a failed save. */
	public function rememberDevice(int $hostId): void {
		if ($hostId > 0) {
			unset($this->beforeSave[$hostId]);
			$names = $this->deviceNames($hostId);

			if ($names !== null) {
				$this->beforeSave[$hostId] = $names;
			}
		}
	}

	/** Keep the row so an absent node's expired Maint link can still be retired. */
	public function releaseRenamedDevice(int $hostId): void {
		$before = $this->beforeSave[$hostId] ?? null;
		unset($this->beforeSave[$hostId]);

		if ($before === null) {
			return;
		}

		$after = $this->deviceNames($hostId);

		if ($after === null || $after === $before) {
			return;
		}

		$sql = "UPDATE plugin_hpcsched_node_map
			SET host_id = 0, match_tier = 0, match_state = 'unmatched', source = 'auto', updated_at = ?
			WHERE host_id = ? AND match_state = 'confirmed'";
		$params = [$this->clock->now(), $hostId];

		if ($before['hostname'] === $after['hostname']) {
			$sql .= ' AND match_tier = ?';
			$params[] = NodeMatcher::TIER_DESCRIPTION;
		}

		if (!db_execute_prepared($sql, $params, true, $this->connection)) {
			Log::error(sprintf('Cannot clear node mappings for renamed device %d', $hostId));
		}
	}

	/**
	 * Clear mappings pointing to deleted Cacti hosts.
	 *
	 * @param list<int> $hostIds
	 */
	public function unmapHosts(array $hostIds): void {
		$hostIds = array_values(array_filter($hostIds, static fn (int $id): bool => $id > 0));

		if ($hostIds === []) {
			return;
		}

		$placeholders = implode(', ', array_fill(0, count($hostIds), '?'));
		db_execute_prepared("DELETE FROM plugin_hpcsched_node_map WHERE host_id IN ($placeholders)", $hostIds, true, $this->connection);
	}
}
