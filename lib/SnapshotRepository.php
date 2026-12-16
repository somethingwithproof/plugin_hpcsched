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
 * Writes one snapshot in one transaction that commits only while the run's
 * lease is held (REQ-READ-005). A completed section replaces that section's
 * rows; a failed or not attempted section keeps its previous rows and their
 * observation times, so its age keeps growing from the last real read and
 * freshness turns it stale; only its section state records the failure. A
 * run killed part way, or one whose transaction InnoDB ended, writes
 * nothing, and the previous snapshot stands (REQ-READ-003).
 *
 * Every value row carries the time it was observed, the time it was
 * written, and the interval it was collected on (REQ-STATE-004).
 */
final class SnapshotRepository {
	/** Batch constant for SnapshotRepository. */
	private const BATCH = 500;

	/**
	 * Construct a new SnapshotRepository instance.
	 *
	 * @param \PDO|false $connection
	 */
	public function __construct(private readonly \PDO|false $connection) {
	}

	/**
	 * Publish only for the configuration loaded before collection. Direct
	 * callers must pass that cluster's updated_at. The five-argument form
	 * works only for rows whose stored revision is zero.
	 *
	 * @param int $clusterId
	 * @param string $holder
	 * @param int $now
	 * @param int $interval
	 * @param Snapshot $snapshot
	 * @param int $clusterUpdatedAt
	 * @return bool
	 */
	public function apply(int $clusterId, string $holder, int $now, int $interval, Snapshot $snapshot, int $clusterUpdatedAt = 0): bool {
		if ($clusterUpdatedAt < 0 || !db_begin_transaction($this->connection)) {
			return false;
		}

		// A delayed reader can start collecting after its controller was
		// replaced. Lock the revision and the lease together through commit.
		$row = db_fetch_row_prepared(
			"SELECT c.updated_at FROM plugin_hpcsched_cluster AS c
			INNER JOIN plugin_hpcsched_run AS r ON r.cluster_id = c.id
			WHERE c.id = ? AND c.admin_state = 'enabled' AND r.holder = ? AND r.lease_expires >= ? FOR UPDATE",
			[$clusterId, $holder, $now], false, $this->connection,
		);
		$ok = is_array($row) && Row::int($row, 'updated_at', -1, 0) === $clusterUpdatedAt && $this->inTransaction();

		$stamps = [$snapshot->startedAt, $now, $interval];

		foreach ($snapshot->outcomes as $name => $outcome) {
			if (!$ok) {
				break;
			}

			$section = Section::from($name);

			if ($outcome->state === SectionState::Completed && !$outcome->unchanged) {
				$ok = $this->replace($clusterId, $section, $snapshot, $stamps) && $this->inTransaction();
			}

			$ok = $ok && $this->section($clusterId, $section, $snapshot, $now, $stamps) && $this->inTransaction();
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
	 * The cluster's stored section records, which the reader passes to the
	 * backend for conditional reads.
	 *
	 * @return array<string, SectionRecord> section value => record
	 */
	public function sections(int $clusterId): array {
		return (new SeriesRepository($this->connection))->sections($clusterId);
	}

	/**
	 * @param array{int, int, int} $stamps observed, ingested, interval
	 */
	private function section(int $clusterId, Section $section, Snapshot $snapshot, int $now, array $stamps): bool {
		$outcome = $snapshot->outcome($section);

		// Nothing changed since the last read: the rows stay, and so do their
		// ingestion time and count, but the data is current as of this run.
		if ($outcome->unchanged) {
			return db_execute_prepared('UPDATE plugin_hpcsched_section SET state = ?, error_class = \'\', attempted_at = ?, observed_at = ?, collect_interval = ? WHERE cluster_id = ? AND section = ?',
				[$outcome->state->value, $now, $stamps[0], $stamps[2], $clusterId, $section->value], false, $this->connection) !== false;
		}

		if ($outcome->state === SectionState::Completed) {
			$records = $outcome->records;

			// Maint compares these counts with stored rows. Let the database
			// resolve duplicate names under the table's own collation.
			if ($section === Section::Nodes || $section === Section::Reservations) {
				$table = $section === Section::Nodes ? 'plugin_hpcsched_node' : 'plugin_hpcsched_reservation';

				try {
					$records = Row::count(db_fetch_cell_prepared("SELECT COUNT(*) FROM $table WHERE cluster_id = ?", [$clusterId], '', false, $this->connection));
				} catch (DatabaseError) {
					return false;
				}

				if (!$this->inTransaction()) {
					return false;
				}
			}

			if ($section === Section::Nodes && !$this->writeNodeCounts($clusterId, $snapshot->nodes ?? [], $records, $stamps)) {
				return false;
			}

			return db_execute_prepared('INSERT INTO plugin_hpcsched_section (cluster_id, section, state, error_class, attempted_at, records, observed_at, ingested_at, collect_interval)
				VALUES (?, ?, ?, \'\', ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE state = VALUES(state), error_class = \'\', attempted_at = VALUES(attempted_at), records = VALUES(records),
					observed_at = VALUES(observed_at), ingested_at = VALUES(ingested_at), collect_interval = VALUES(collect_interval)', array_merge([$clusterId, $section->value, $outcome->state->value, $now, $records], $stamps), false, $this->connection) !== false;
		}

		// The rows and their times stay as the last completed read left them.
		return db_execute_prepared('INSERT INTO plugin_hpcsched_section (cluster_id, section, state, error_class, attempted_at) VALUES (?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE state = VALUES(state), error_class = VALUES(error_class), attempted_at = VALUES(attempted_at)', [$clusterId, $section->value, $outcome->state->value, $outcome->error->value ?? '', $now], false, $this->connection) !== false;
	}

	/**
	 * @param list<NodeRecord> $nodes
	 * @param array{int, int, int} $stamps
	 */
	private function writeNodeCounts(int $clusterId, array $nodes, int $records, array $stamps): bool {
		if (count($nodes) !== $records) {
			if ($records === 0 || $records > count($nodes)) {
				return false;
			}

			// Exact duplicates keep the last record. If the database collapsed
			// other spellings, use its retained names but keep the original
			// partition lists, which may exceed the stored column's length.
			$byName = array_column($nodes, null, 'name');

			if (count($byName) !== $records) {
				$rows = db_fetch_assoc_prepared('SELECT name FROM plugin_hpcsched_node WHERE cluster_id = ?', [$clusterId], false, $this->connection);

				if (!is_array($rows) || !$this->inTransaction() || count($rows) !== $records) {
					return false;
				}

				$byName = array_intersect_key($byName, array_fill_keys(array_column($rows, 'name'), true));

				if (count($byName) !== $records) {
					return false;
				}
			}

			$nodes = array_values($byName);
		}

		return $this->write($clusterId, 'plugin_hpcsched_node_count', ['partition_name', 'name', 'value'], array_map(
			static fn (array $r): array => [$r['partition'], $r['name'], $r['value']],
			NodeTally::rows($nodes)
		), $stamps);
	}

	/**
	 * @param array{int, int, int} $stamps
	 */
	private function replace(int $clusterId, Section $section, Snapshot $snapshot, array $stamps): bool {
		[$table, $columns, $rows] = match ($section) {
			Section::Jobs => ['plugin_hpcsched_job_count', ['partition_name', 'kind', 'name', 'jobs'], array_map(
				static fn (array $r): array => [$r['partition'], $r['kind'], $r['name'], $r['jobs']],
				$snapshot->jobs?->rows() ?? []
			)],
			Section::Nodes => ['plugin_hpcsched_node', ['name', 'hostname', 'address', 'partitions', 'state', 'raw_state', 'reason', 'reason_changed_at', 'cpus', 'alloc_cpus'], array_map(
				static fn (NodeRecord $n): array => [$n->name, $n->hostname, $n->address, mb_substr(implode(',', $n->partitions), 0, 1024, 'UTF-8'), $n->state->value, mb_substr(implode('+', $n->flags), 0, 255, 'UTF-8'), $n->reason, $n->reasonChangedAt, $n->cpus, $n->allocCpus],
				$snapshot->nodes ?? []
			)],
			Section::Partitions => ['plugin_hpcsched_partition', ['name', 'state', 'total_nodes', 'total_cpus'], array_map(
				static fn (PartitionRecord $p): array => [$p->name, $p->state, $p->totalNodes, $p->totalCpus],
				$snapshot->partitions ?? []
			)],
			Section::Reservations => ['plugin_hpcsched_reservation', ['name', 'flags', 'node_list', 'start_time', 'end_time'], array_map(
				static fn (ReservationRecord $r): array => [$r->name, mb_substr(implode(',', $r->flags), 0, 512, 'UTF-8'), $r->nodeList, $r->start, $r->end],
				$snapshot->reservations ?? []
			)],
			Section::Shares => ['plugin_hpcsched_share', ['account', 'partition_name', 'parent', 'usage_raw', 'usage_normalized', 'effective_usage', 'fairshare_factor', 'fairshare_level'], array_map(
				static fn (ShareRecord $s): array => [$s->account, $s->partition, $s->parent, $s->usage, $s->usageNormalized, $s->effectiveUsage, $s->fairshareFactor, $s->fairshareLevel],
				$snapshot->shares ?? []
			)],
		};

		return $this->write($clusterId, $table, $columns, $rows, $stamps);
	}

	/**
	 * Replace every row of a cluster in one table.
	 *
	 * @param list<string>                      $columns
	 * @param list<list<int|string|float|null>> $rows
	 * @param array{int, int, int}              $stamps
	 */
	private function write(int $clusterId, string $table, array $columns, array $rows, array $stamps): bool {
		if (db_execute_prepared("DELETE FROM $table WHERE cluster_id = ?", [$clusterId], false, $this->connection) === false) {
			return false;
		}

		$columns = array_merge(['cluster_id'], $columns, ['observed_at', 'ingested_at', 'collect_interval']);
		$row     = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

		// Duplicate keys in scheduler output (a node listed twice) keep the
		// last record instead of failing the section.
		$sql = "INSERT INTO $table (" . implode(', ', $columns) . ') VALUES ';
		$set = ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => "$c = VALUES($c)", array_slice($columns, 1)));

		foreach (array_chunk($rows, self::BATCH) as $chunk) {
			$params = [];

			foreach ($chunk as $values) {
				array_push($params, $clusterId, ...$values, ...$stamps);
			}

			if (db_execute_prepared($sql . implode(', ', array_fill(0, count($chunk), $row)) . $set, $params, false, $this->connection) === false || !$this->inTransaction()) {
				return false;
			}
		}

		return true;
	}

	/**
	 * InnoDB can end a transaction on a deadlock. Pass log=false in this
	 * transaction so Cacti cannot retry a write after the locks are gone.
	 */
	private function inTransaction(): bool {
		return (int) db_fetch_cell_prepared('SELECT @@in_transaction', [], '', false, $this->connection) === 1;
	}
}
