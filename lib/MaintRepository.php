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
 * Database boundary for Cacti Maint schedules and hpcsched's ownership link
 * table (plugin_hpcsched_maint_link). Never modifies or deletes a Maint
 * schedule that is not owned by a plugin_hpcsched_maint_link row.
 */
final class MaintRepository {
	/**
	 * Construct a new MaintRepository instance.
	 *
	 * @param \PDO|false $connection
	 * @param Clock $clock
	 */
	public function __construct(private readonly \PDO|false $connection, private readonly Clock $clock) {
	}

	/**
	 * Read the controller, records and scheduler rows from one publication
	 * even if the server normally uses READ COMMITTED.
	 *
	 * @param \Closure(): MaintSyncPlan $read
	 */
	public function readPlan(\Closure $read): ?MaintSyncPlan {
		if (db_execute_prepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', [], true, $this->connection) === false
			|| !db_begin_transaction($this->connection)) {
			return null;
		}

		try {
			$plan = $read();
		} catch (DatabaseError) {
			return null;
		} finally {
			$complete = $this->inTransaction() && db_rollback_transaction($this->connection);
		}

		return $complete ? $plan : null;
	}

	/** A deadlock can end the transaction before the next statement. */
	private function inTransaction(): bool {
		return (int) db_fetch_cell_prepared('SELECT @@in_transaction', [], '', true, $this->connection) === 1;
	}

	/**
	 * Each action already has its own transaction. Lock the controller
	 * and publication records until commit, rejecting superseded plans.
	 * Pass log=false on writes so Cacti cannot retry a deadlocked
	 * statement after InnoDB releases the confirmation lock.
	 */
	private function beginChange(MaintAction $action): bool {
		if (!db_begin_transaction($this->connection)) {
			return false;
		}

		$ready = false;

		try {
			$ready = $this->snapshotCurrent($action) && $this->inTransaction();
		} catch (DatabaseError) {
			return false;
		} finally {
			if (!$ready && $this->inTransaction()) {
				db_rollback_transaction($this->connection);
			}
		}

		return $ready;
	}

	/** Compare the locked rows with the records used to build the plan. */
	private function snapshotCurrent(MaintAction $action): bool {
		$snapshot = $action->snapshot;
		if ($snapshot === null) {
			// Direct repository callers have no scheduler plan.
			return true;
		}

		$row = Row::one(db_fetch_row_prepared(
			'SELECT * FROM plugin_hpcsched_cluster WHERE id = ? FOR UPDATE',
			[$action->clusterId], true, $this->connection,
		));
		$cluster = $row === null ? null : Cluster::fromRow($row);

		if ($cluster === null || !$cluster->enabled() || $cluster->updatedAt !== $snapshot['updatedAt']) {
			return false;
		}

		$sections  = (new SeriesRepository($this->connection))->sections($action->clusterId, true);
		$evaluator = new FreshnessEvaluator($this->clock);

		foreach ($snapshot['sections'] as $name => $record) {
			if (($sections[$name] ?? null) != $record
				|| !ClusterValues::usable($cluster, $sections, $record->section, $evaluator, $snapshot['interval'])) {
				return false;
			}
		}

		// Keep confirmation and the target device stable through the write.
		// A removal can refer to the previous host after a confirmed remap.
		$sql = "SELECT COUNT(*) FROM plugin_hpcsched_node_map AS m
			INNER JOIN host AS h ON h.id = m.host_id AND h.deleted = ''
				AND LOWER(h.hostname) NOT REGEXP '[.]hpcsched[.]invalid[.]*[[:space:]]*$'
			WHERE m.cluster_id = ? AND m.node_name = ? AND m.match_state = ?";
		$params = [$action->clusterId, $action->nodeName, NodeMatchState::Confirmed->value];

		if ($action->operation !== 'remove') {
			$sql .= ' AND m.host_id = ?';
			$params[] = $action->hostId;
		}

		return Row::count(db_fetch_cell_prepared($sql . ' FOR UPDATE', $params, '', true, $this->connection)) === 1;
	}

	/**
	 * Whether the Cacti Maint plugin tables exist in this database.
	 */
	public function maintTablesAvailable(): bool {
		$count = Row::count(db_fetch_cell_prepared(
			"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('plugin_maint_schedules', 'plugin_maint_hosts')",
			[],
			'',
			true,
			$this->connection,
		));

		return $count === 2;
	}

	/**
	 * Load all hpcsched-owned Maint schedule links for a cluster.
	 *
	 * @return array<string, array{node_name: string, host_id: int, schedule_id: int, reason_kind: string, source_ref: string, start_time: int, end_time: int}>
	 */
	public function linksForCluster(int $clusterId): array {
		$out = [];

		foreach (Row::rows(db_fetch_assoc_prepared('SELECT node_name, host_id, schedule_id, reason_kind, source_ref, start_time, end_time FROM plugin_hpcsched_maint_link WHERE cluster_id = ? ORDER BY node_name', [$clusterId], true, $this->connection)) as $row) {
			$name = Row::string($row, 'node_name');

			if ($name !== '') {
				$out[$name] = [
					'node_name'   => $name,
					'host_id'     => Row::int($row, 'host_id', 0, 1),
					'schedule_id' => Row::int($row, 'schedule_id', 0, 1),
					'reason_kind' => Row::string($row, 'reason_kind'),
					'source_ref'  => Row::string($row, 'source_ref'),
					'start_time'  => Row::int($row, 'start_time', 0, 0),
					'end_time'    => Row::int($row, 'end_time', 0, 0),
				];
			}
		}

		return $out;
	}

	/**
	 * Total links.
	 *
	 * @return int
	 */
	public function totalLinks(): int {
		return Row::count(db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_hpcsched_maint_link', [], '', true, $this->connection));
	}

	/**
	 * Count hpcsched-owned Maint schedule links belonging to the given clusters.
	 *
	 * @param list<int> $clusterIds
	 * @return int
	 */
	public function totalLinksForClusters(array $clusterIds): int {
		$ids = array_values(array_unique(array_filter($clusterIds, static fn (int $id): bool => $id > 0)));

		if ($ids === []) {
			return 0;
		}

		$placeholders = implode(', ', array_fill(0, count($ids), '?'));

		return Row::count(db_fetch_cell_prepared(
			"SELECT COUNT(*) FROM plugin_hpcsched_maint_link WHERE cluster_id IN ($placeholders)",
			$ids,
			'',
			true,
			$this->connection,
		));
	}

	/**
	 * Create a one-time Maint schedule, attach the host, and record ownership
	 * in plugin_hpcsched_maint_link atomically.
	 *
	 * @param MaintAction $action
	 * @param string      $scheduleName
	 * @return int
	 */
	public function createSchedule(MaintAction $action, string $scheduleName): int {
		if (!$this->beginChange($action)) {
			return 0;
		}

		$ok = db_execute_prepared(
			"INSERT INTO plugin_maint_schedules (enabled, name, mtype, stime, etime, minterval) VALUES ('on', ?, 1, ?, ?, 0)",
			[substr($scheduleName, 0, 128), $action->startTime, $action->endTime],
			false,
			$this->connection,
		) !== false;

		$scheduleId = $ok ? (int) db_fetch_insert_id($this->connection) : 0;
		$ok         = $ok && $scheduleId >= 1;

		if ($ok) {
			$ok = db_execute_prepared(
				'INSERT INTO plugin_maint_hosts (type, host, schedule) VALUES (1, ?, ?)',
				[$action->hostId, $scheduleId],
				false,
				$this->connection,
			) !== false;
		}

		if ($ok) {
			$ok = db_execute_prepared(
				'INSERT INTO plugin_hpcsched_maint_link (cluster_id, node_name, host_id, schedule_id, reason_kind, source_ref, start_time, end_time, synced_at)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE host_id = VALUES(host_id), schedule_id = VALUES(schedule_id), reason_kind = VALUES(reason_kind), source_ref = VALUES(source_ref), start_time = VALUES(start_time), end_time = VALUES(end_time), synced_at = VALUES(synced_at)',
				[$action->clusterId, $action->nodeName, $action->hostId, $scheduleId, $action->reasonKind, $action->sourceRef, $action->startTime, $action->endTime, $this->clock->now()],
				false,
				$this->connection,
			) !== false;
		}

		if ($ok && db_commit_transaction($this->connection)) {
			return $scheduleId;
		}

		if ($this->inTransaction()) {
			db_rollback_transaction($this->connection);
		}

		return 0;
	}

	/**
	 * Update schedule window, host attachment, and ownership metadata atomically.
	 *
	 * @param MaintAction $action
	 * @return bool
	 */
	public function updateSchedule(MaintAction $action): bool {
		if ($action->scheduleId < 1) {
			return false;
		}

		if (!$this->beginChange($action)) {
			return false;
		}

		$ok = db_execute_prepared(
			'UPDATE plugin_maint_schedules SET stime = ?, etime = ? WHERE id = ?',
			[$action->startTime, $action->endTime, $action->scheduleId],
			false,
			$this->connection,
		) !== false;

		if ($ok) {
			$ok = db_execute_prepared(
				'UPDATE plugin_maint_hosts SET host = ? WHERE type = 1 AND schedule = ?',
				[$action->hostId, $action->scheduleId],
				false,
				$this->connection,
			) !== false;
		}

		if ($ok) {
			$ok = db_execute_prepared(
				'UPDATE plugin_hpcsched_maint_link SET host_id = ?, reason_kind = ?, source_ref = ?, start_time = ?, end_time = ?, synced_at = ? WHERE cluster_id = ? AND node_name = ?',
				[$action->hostId, $action->reasonKind, $action->sourceRef, $action->startTime, $action->endTime, $this->clock->now(), $action->clusterId, $action->nodeName],
				false,
				$this->connection,
			) !== false;
		}

		if ($ok && db_commit_transaction($this->connection)) {
			return true;
		}

		if ($this->inTransaction()) {
			db_rollback_transaction($this->connection);
		}

		return false;
	}

	/**
	 * Safely remove ONLY a plugin-owned Maint schedule and its link row atomically,
	 * retaining the ownership link if Maint cleanup fails.
	 *
	 * @param MaintAction $action
	 * @return bool
	 */
	public function removeSchedule(MaintAction $action): bool {
		if (!$this->beginChange($action)) {
			return false;
		}

		$ok = true;

		if ($action->scheduleId > 0) {
			$ok = db_execute_prepared(
				'DELETE FROM plugin_maint_hosts WHERE type = 1 AND host = ? AND schedule = ?',
				[$action->hostId, $action->scheduleId],
				false,
				$this->connection,
			) !== false;

			if ($ok) {
				$ok = db_execute_prepared(
					'DELETE FROM plugin_maint_schedules WHERE id = ?',
					[$action->scheduleId],
					false,
					$this->connection,
				) !== false;
			}
		}

		if ($ok) {
			$ok = db_execute_prepared(
				'DELETE FROM plugin_hpcsched_maint_link WHERE cluster_id = ? AND node_name = ?',
				[$action->clusterId, $action->nodeName],
				false,
				$this->connection,
			) !== false;
		}

		if ($ok && db_commit_transaction($this->connection)) {
			return true;
		}

		if ($this->inTransaction()) {
			db_rollback_transaction($this->connection);
		}

		return false;
	}
}
