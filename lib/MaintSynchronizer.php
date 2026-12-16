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
 * Idempotent, opt-in Cacti Maint maintenance window synchronizer for Slurm
 * compute nodes in DRAIN, DOWN, or active MAINT reservation state (issue #13).
 *
 * Only schedules tracked in plugin_hpcsched_maint_link are ever updated or
 * removed, so administrator-created Maint schedules remain untouched.
 */
final class MaintSynchronizer {
	/** Existing jobs without --states maintain both kinds of node window. */
	public const DEFAULT_STATES = 'drain,down';
	/** Default drain horizon. */
	public const DEFAULT_DRAIN_HORIZON = 3600;
	/** Renew margin constant for MaintSynchronizer. */
	public const RENEW_MARGIN          = 600;

	/**
	 * Construct a new MaintSynchronizer instance.
	 *
	 * @param ClusterRepository $clusters
	 * @param NodeMapRepository $nodeMaps
	 * @param MaintRepository $maint
	 * @param NodeMatcher $matcher Retained for existing constructor callers. Only map-nodes proposes matches.
	 * @param Clock $clock
	 * @param int $drainHorizon
	 * @param int $pollerInterval
	 * @param string|null $states Null preserves the legacy policy when --states is omitted.
	 */
	public function __construct(
		private readonly ClusterRepository $clusters,
		private readonly NodeMapRepository $nodeMaps,
		private readonly MaintRepository $maint,
		NodeMatcher $matcher,
		private readonly Clock $clock,
		private readonly int $drainHorizon = self::DEFAULT_DRAIN_HORIZON,
		private readonly int $pollerInterval = 0,
		private readonly ?string $states = null,
	) {
		if ($states !== null && !in_array($states, ['drain', 'down', self::DEFAULT_STATES, 'none'], true)) {
			throw new \InvalidArgumentException('--states must be one of "drain", "down", "drain,down", "none"');
		}

		unset($matcher); // Keep named arguments compatible without inferring maintenance targets.
	}

	/**
	 * Build a dry-run maintenance synchronization plan across one or all
	 * enabled clusters.
	 */
	public function plan(?int $clusterId = null): MaintSyncPlan {
		$available = $this->maint->maintTablesAvailable();

		return $this->maint->readPlan(fn (): MaintSyncPlan => $this->buildPlan($clusterId, $available))
			?? new MaintSyncPlan(false, [], ['Cannot read a consistent scheduler snapshot. Retry synchronization.']);
	}

	/** Use the same read transaction for clusters, section metadata and scheduler rows. */
	private function buildPlan(?int $clusterId, bool $available): MaintSyncPlan {
		$warnings = [];

		if (!$available) {
			$warnings[] = 'Cacti Maint plugin tables (plugin_maint_schedules, plugin_maint_hosts) are not installed; apply will be refused.';
		}

		$clusters = $clusterId !== null
			? array_values(array_filter([$this->clusters->get($clusterId)]))
			: $this->clusters->all();

		$now       = $this->clock->now();
		$evaluator = new FreshnessEvaluator($this->clock);
		$actions   = [];

		foreach ($clusters as $cluster) {
			if (!$cluster->enabled()) {
				continue;
			}

			// A failed read leaves the old rows in place. Check the full
			// sections before filtering, including empty and unchanged reads.
			$sections     = $this->nodeMaps->sections($cluster->id);
			$nodes        = $this->nodeMaps->clusterNodes($cluster->id);
			$reservations = $cluster->reservations ? $this->nodeMaps->clusterReservations($cluster->id) : [];
			$required     = $cluster->reservations ? [Section::Nodes, Section::Reservations] : [Section::Nodes];

			$snapshot = ['updatedAt' => $cluster->updatedAt, 'interval' => $this->pollerInterval, 'sections' => []];

			foreach ($required as $section) {
				$record = $sections[$section->value] ?? null;
				$count  = $section === Section::Nodes ? count($nodes) : count($reservations);

				// Like SlurmBackend, require a read after the last controller
				// edit. An uncertain snapshot cannot renew or remove a window.
				if ($record === null || $record->records !== $count || $record->observedAt <= $cluster->updatedAt
					|| !ClusterValues::usable($cluster, $sections, $section, $evaluator, $this->pollerInterval)) {
					$warnings[] = sprintf(
						'Skipping cluster %s. The %s section is stale, unavailable or incomplete.',
						$cluster->name, $section->value,
					);

					continue 2;
				}

				$snapshot['sections'][$section->value] = $record;
			}

			$savedMaps    = $this->nodeMaps->mappings($cluster->id);
			$ownedLinks   = $this->maint->linksForCluster($cluster->id);

			// Index active maintenance reservations by node name.
			/** @var array<string, array{name: string, start: int, end: int}> $reservedNodes */
			$reservedNodes         = [];
			$incompleteReservation = false;
			$needsRenewal          = false;

			foreach ($reservations as $res) {
				if (!self::isMaintReservation($res['flags'])) {
					continue;
				}

				if ($res['end_time'] > 0 && $res['end_time'] <= $now) {
					continue;
				}

				if ($res['start_time'] > $now) {
					continue;
				}

				$start     = $res['start_time'] > 0 ? $res['start_time'] : $now;
				$end       = $res['end_time'] > $start ? $res['end_time'] : ($now + $this->drainHorizon);
				$expansion = HostList::expandChecked($res['node_list']);

				if (!$expansion['complete']) {
					$incompleteReservation = true;
					$warnings[]            = sprintf(
						'Cluster %s reservation %s hostlist expansion exceeded limit (%d) or was malformed; skipping maintenance changes for this cluster.',
						$cluster->name,
						$res['name'],
						HostList::MAX_EXPANSION,
					);

					continue;
				}

				$needsRenewal = $needsRenewal || $end > $now + $this->drainHorizon;

				foreach ($expansion['nodes'] as $nodeName) {
					if (!isset($reservedNodes[$nodeName]) || $end > $reservedNodes[$nodeName]['end']) {
						$reservedNodes[$nodeName] = ['name' => $res['name'], 'start' => $start, 'end' => $end];
					}
				}
			}

			if ($incompleteReservation) {
				continue;
			}

			if ($needsRenewal) {
				$warnings[] = sprintf(
					'Cluster %s has a reservation longer than %d seconds. '
					. 'Repeat sync-maint --apply --cluster=%d%s before expiry. '
					. 'Collection alone does not renew maintenance.',
					$cluster->name, $this->drainHorizon, $cluster->id,
					$this->states === null ? '' : ' --states=' . $this->states,
				);
			}

			$confirmed = [];
			$skipped   = [];

			foreach ($savedMaps as $nodeName => $map) {
				if ($map['match_state'] === NodeMatchState::Confirmed->value && $map['host_id'] > 0) {
					$confirmed[$nodeName] = $map['host_id'];
				}
			}

			$presentNodes = [];

			foreach ($nodes as $node) {
				$name                = $node['name'];
				$presentNodes[$name] = true;
				$desired             = $this->desiredWindow($node, $reservedNodes[$name] ?? null, $now);

				if (!isset($confirmed[$name])) {
					if ($desired !== null || isset($ownedLinks[$name])) {
						$skipped[$name] = true;
					}

					continue;
				}

				if ($desired === null) {
					// The node no longer qualifies under the selected policy or a reservation.
					if (isset($ownedLinks[$name])) {
						$link      = $ownedLinks[$name];
						$actions[] = new MaintAction(
							operation: 'remove',
							clusterId: $cluster->id,
							snapshot: $snapshot,
							nodeName: $name,
							hostId: $link['host_id'],
							reasonKind: $link['reason_kind'],
							sourceRef: $link['source_ref'],
							startTime: $link['start_time'],
							endTime: $link['end_time'],
							scheduleId: $link['schedule_id'],
						);
					}

					continue;
				}

				$hostId = $confirmed[$name];

				if (!isset($ownedLinks[$name])) {
					$actions[] = new MaintAction(
						operation: 'create',
						clusterId: $cluster->id,
						snapshot: $snapshot,
						nodeName: $name,
						hostId: $hostId,
						reasonKind: $desired['kind'],
						sourceRef: $desired['ref'],
						startTime: $desired['start'],
						endTime: $desired['end'],
					);
				} else {
					$link = $ownedLinks[$name];
					// A renewal margin must never extend a window or hide
					// a shortened window, even when the change is small.
					$reserved = $desired['kind'] === 'reservation';
					$start    = $reserved ? $desired['start'] : min($link['start_time'], $desired['start']);
					$end      = $desired['end'];
					$changed  = $link['host_id'] !== $hostId
						|| $link['reason_kind'] !== $desired['kind']
						|| $link['source_ref'] !== $desired['ref']
						|| ($reserved && ($link['start_time'] !== $start || $link['end_time'] > $end))
						|| abs($link['end_time'] - $end) > self::RENEW_MARGIN
						|| ($link['end_time'] < $now + self::RENEW_MARGIN && $end > $link['end_time']);

					if ($changed) {
						$actions[] = new MaintAction(
							operation: 'update',
							clusterId: $cluster->id,
							snapshot: $snapshot,
							nodeName: $name,
							hostId: $hostId,
							reasonKind: $desired['kind'],
							sourceRef: $desired['ref'],
							startTime: $start,
							endTime: $end,
							scheduleId: $link['schedule_id'],
						);
					}
				}
			}

			// Without confirmation the existing end time stands, even if
			// the node disappeared or the device was unmapped.
			foreach ($ownedLinks as $name => $link) {
				if (!isset($confirmed[$name])) {
					$skipped[$name] = true;

					continue;
				}

				if (!isset($presentNodes[$name])) {
					$actions[] = new MaintAction(
						operation: 'remove',
						clusterId: $cluster->id,
						snapshot: $snapshot,
						nodeName: (string) $name,
						hostId: $link['host_id'],
						reasonKind: $link['reason_kind'],
						sourceRef: $link['source_ref'],
						startTime: $link['start_time'],
						endTime: $link['end_time'],
						scheduleId: $link['schedule_id'],
					);
				}
			}

			if ($skipped !== []) {
				$warnings[] = sprintf(
					'Skipped %d nodes without confirmed mappings. Existing schedules will expire. '
					. 'Review map-nodes --cluster=%d before the next sync.',
					count($skipped), $cluster->id,
				);
			}
		}

		return new MaintSyncPlan($available, $actions, $warnings);
	}

	/**
	 * Apply a maintenance synchronization plan idempotently.
	 *
	 * @return array{applied: int, errors: list<string>, plan: MaintSyncPlan}
	 */
	public function apply(?int $clusterId = null): array {
		$plan = $this->plan($clusterId);

		if (!$plan->maintAvailable) {
			return ['applied' => 0, 'errors' => [$plan->warnings[0]], 'plan' => $plan];
		}

		$applied = 0;
		$errors  = [];

		foreach ($plan->actions as $action) {
			if ($action->operation === 'create') {
				$name = sprintf('hpcsched:%d:%s (%s)', $action->clusterId, $action->nodeName, $action->reasonKind);

				if ($this->maint->createSchedule($action, $name) > 0) {
					$applied++;
				} else {
					$errors[] = sprintf('Failed to create Maint schedule for node %s (host %d)', $action->nodeName, $action->hostId);
				}
			} elseif ($action->operation === 'update') {
				if ($this->maint->updateSchedule($action)) {
					$applied++;
				} else {
					$errors[] = sprintf('Failed to update Maint schedule %d for node %s', $action->scheduleId, $action->nodeName);
				}
			} elseif ($action->operation === 'remove') {
				if ($this->maint->removeSchedule($action)) {
					$applied++;
				} else {
					$errors[] = sprintf('Failed to remove Maint schedule %d for node %s', $action->scheduleId, $action->nodeName);
				}
			}
		}

		return ['applied' => $applied, 'errors' => $errors, 'plan' => $plan];
	}

	/**
	 * @param array{name: string, hostname: string, address: string, state: string, raw_state: string, reason: string} $node
	 * @param array{name: string, start: int, end: int}|null                                                           $reservation
	 *
	 * @return array{kind: string, ref: string, start: int, end: int}|null
	 */
	private function desiredWindow(array $node, ?array $reservation, int $now): ?array {
		if ($reservation !== null) {
			return [
				'kind'  => 'reservation',
				'ref'   => $reservation['name'],
				'start' => $reservation['start'],
				'end'   => min($reservation['end'], $now + $this->drainHorizon),
			];
		}

		$flags = NodeState::normalize(explode('+', $node['raw_state']));
		$state = NodeState::tryFrom($node['state']);

		$policy = $this->states ?? self::DEFAULT_STATES;

		if ($state === NodeState::Down || in_array('DOWN', $flags, true)) {
			// DOWN+DRAIN must never fall through to a drain-only policy.
			if ($policy !== 'down' && $policy !== self::DEFAULT_STATES) {
				return null;
			}

			return [
				'kind'  => 'down',
				'ref'   => 'slurm:down',
				'start' => $now,
				'end'   => $now + $this->drainHorizon,
			];
		}

		// The display state also groups FAIL with drained nodes. Only
		// jobs without --states use that classification for maintenance.
		$legacyDrain = $this->states === null && ($state === NodeState::Drained || $state === NodeState::Draining);

		if (($policy === 'drain' || $policy === self::DEFAULT_STATES)
			&& ($legacyDrain || in_array('DRAIN', $flags, true))) {
			return [
				'kind'  => 'drain',
				'ref'   => 'slurm:drain',
				'start' => $now,
				'end'   => $now + $this->drainHorizon,
			];
		}

		return null;
	}

	/** Floating reservations have no fixed window. Keep the documented MAINTENANCE alias. */
	private static function isMaintReservation(string $flags): bool {
		$tokens = ReservationRecord::storedFlags($flags);

		return !in_array('TIME_FLOAT', $tokens, true)
			&& (in_array('MAINT', $tokens, true) || in_array('MAINTENANCE', $tokens, true));
	}
}
