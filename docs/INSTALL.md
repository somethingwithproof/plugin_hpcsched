# Install and check HPC Scheduler

This is a development build. Start on a staging instance of Cacti 1.2.31
or later with PHP 8.2 or later for the web server, CLI and poller. The
Slurm adapters target 25.05, 25.11 and 26.05. See the
[compatibility table](../README.md#requirements-and-compatibility) for
the differences in test coverage.

## Prepare a package

From a clean plugin checkout, select the intended commit and run these
commands with Git, tar, GNU gettext and Python 3.9 or later. The archive
contains committed files only. Record the commit alongside the archive
because development builds can share the same version in `INFO`.

```sh
revision=$(git rev-parse --verify HEAD)
preview=$(mktemp -d)
git archive --prefix=hpcsched/ -o "$preview/hpcsched.tar" "$revision"
tar -xf "$preview/hpcsched.tar" -C "$preview"
(cd "$preview/hpcsched" && sh locales/build_gettext.sh --check)
```

Continue only if the check reports an up-to-date template and complete
compiled catalogs. On a fresh install, copy the extracted `hpcsched`
directory to `plugins/hpcsched` under the Cacti root on the main server
and each assigned collector. Confirm that `plugins/hpcsched/INFO` exists.
The installer needs to write the partition query to
`resource/script_server/` under the Cacti root.

## Check the installation before connecting Slurm

1. In the Cacti console, open **Configuration > Plugins**, then install
   and enable **HPC Scheduler**. Give the administrator the HPC Scheduler
   Admin realm. See [access roles](../README.md#access-roles) for
   operators and viewers.
2. From the Cacti root, run the following as the poller account.

   ```sh
   php plugins/hpcsched/cli/hpcsched.php health --format=json
   ```

   On a new installation expect `schema_current` to be `true`,
   `summary.clusters` to be `0` and `clusters` to be an empty list.
   The command reads stored state. It does not contact Slurm or open a
   token file. Review `warnings` even on exit 0. A failing report exits 1.
3. Open **Management > HPC Scheduler Health**. Check the template and
   partition query installation separately. If the query could not be
   installed, correct the directory permissions or resolve a conflicting
   file before retrying from the health page.

## Collect the first snapshot

Use a dedicated Slurm identity with no administrator or operator role.
Review [account visibility and token rotation](../README.md#security-least-privilege-and-token-files)
with the Slurm administrator. Private data settings can hide jobs or nodes.

In **Configuration > Settings > HPC Scheduler**, prepare one transport.

- **Client commands.** Install the site's Slurm client package on the
  assigned poller. Set the absolute paths to `squeue` and `scontrol`,
  plus `sshare` if collecting account shares. Check that the poller user
  can run `squeue --all` and `scontrol show partition` for this cluster.
  Supply the absolute `slurm.conf` path when adding the cluster if the
  poller default points elsewhere.
- **slurmrestd.** Use the site's HTTPS endpoint. Allow its host and port
  if a host list is configured. Set **Token File Directories** and place
  the token file in an allowed directory on the poller. Use a regular
  file owned by the poller account with mode `0600` and no symbolic links.
  Enter its absolute path and the endpoint URL on the cluster form.
  Rotate the file atomically before expiry.

In **Management > HPC Clusters**, add one enabled cluster. Choose the
poller with access to the scheduler and the configured transport. Choose
an interval at least as long as the poller cycle. Leave optional
reservations and shares off for the first check.

### Set the token path on a remote REST collector

Skip this step for the main poller or client commands. Replication
creates the remote cluster with an empty token path and preserves local
paths on subsequent updates. Wait for replication and confirm the cluster
and its poller ID in the remote health report.

On the remote collector, check that the CLI uses its local Cacti database
and that **Token File Directories** includes the local token directory.
From the Cacti root, export to a private directory outside the web root.

```sh
config_dir=$(mktemp -d)
file="$config_dir/collector.yaml"
php plugins/hpcsched/cli/hpcsched.php export --file="$file"
```

In that cluster's YAML entry, add `token_file: /etc/cacti/hpcsched/pilot.jwt`
at the same indentation as `rest_url`. Use this collector's absolute path.
If the field already contains `[REDACTED]`, replace it only to change
the local path. Keep token contents out of the export.

```sh
php plugins/hpcsched/cli/hpcsched.php validate --file="$file"
php plugins/hpcsched/cli/hpcsched.php plan --file="$file"
```

Proceed only if validation passes and the plan updates the expected
cluster alone. Replace `PLAN_HASH` with the value printed by that plan.

```sh
php plugins/hpcsched/cli/hpcsched.php apply --file="$file" --confirm=PLAN_HASH
```

Run the local health command again. Confirm that `has_token_file` is
`true` for this cluster. This checks only that a path is set. Remove the
temporary export and its directory after verification.

### Verify collection

Wait for collection or run the reader on that poller as the poller user.
Replace `1` with the cluster's `id` from the health report.

```sh
php plugins/hpcsched/poller_hpcsched.php --cluster=1
php plugins/hpcsched/cli/hpcsched.php health --format=json
```

Check the matching cluster's `poller_id`, `outcome` (`completed`),
`freshness` (`current`) and `last_success` timestamp. The reader can exit
0 for a disabled cluster or a different poller. If no new snapshot appears,
check the assignment and the Cacti log. Compare the queue and partition
counts with the same account's read-only Slurm view before
[creating graphs](../README.md#templates-cluster-devices-and-graph-counting).
Jobs that start and finish between samples can be missed.

On a remote collector, check the local health report again after a
connection outage. In Cacti's `offline` and `recovery` modes, an assigned
cluster with a recent snapshot reports `stale` even if the last reader
run completed. Local collection can continue while Cacti buffers output.
Once online, check the observation age and confirm the graph has caught
up on the main server. The local report cannot confirm delivery.

The [fixture measurements](PLAN.md#performance) cover up to 10,000 nodes,
100,000 jobs and eight partitions. Check the device preview for graph
and data source counts, then measure a poll cycle at your site's load.

## Confirm node mappings before enabling maintenance

**Upgrade change.** A unique device match now needs confirmation before
`sync-maint` can create or renew a schedule. Existing confirmed mappings
remain valid. If a mapping is unconfirmed, the plugin leaves its existing
windows untouched until they expire. Alerts can then resume even if the
node is still drained or reserved.

Run `map-nodes` and `sync-maint` against the primary Cacti database.
Remote pollers receive cluster settings through replication. They do
not receive these confirmations. After a fresh collection, preview one
cluster. Replace `1` with its ID.

```sh
php plugins/hpcsched/cli/hpcsched.php map-nodes --cluster=1 --format=json
```

Review **every** `proposed` pair in `mappings`. Compare the node name,
hostname and address with the Cacti device ID, hostname and description.
The command skips ambiguous, unmatched, conflicting and absent nodes.
Generated cluster devices under `.hpcsched.invalid` cannot be targets.
Check `claimed_by_clusters` for saved device claims in other clusters.
A claim blocks a new proposal. Existing confirmations remain visible.

Confirmation saves all proposed pairs together. If any pair is wrong,
correct the inventory and preview again. Otherwise, replace `PLAN_HASH`
with the 16-character `plan_id` from the reviewed output.

```sh
php plugins/hpcsched/cli/hpcsched.php map-nodes --cluster=1 --confirm=PLAN_HASH --format=json
php plugins/hpcsched/cli/hpcsched.php map-nodes --cluster=1 --format=json
```

Check the applied count and verify that the second preview shows the
expected pairs as `confirmed`. If the plan changes or the snapshot goes
stale, collect fresh data and review a new preview before retrying.
Keep confirmation out of scheduled jobs.

### Review a renamed node or a different controller

Schema 5 records the device hostname for each confirmation. For matches
based on a description it also checks the description. The plugin stores
a digest of these values and ignores case and trailing dots.

**Before upgrading**, pause scheduled maintenance syncs. The upgrade
uses the device names available at upgrade time. It cannot tell whether
a device was previously renamed. Review the confirmed pairs against
your inventory before resuming syncs.

After an upgrade, changing a hostname invalidates the device’s confirmed
associations, including manual confirmations. Changing only the description
affects matches that relied on it. Existing windows keep their expiry
times. Preview and confirm any new matches before the next sync.

If the save hook is interrupted, previews and maintenance writes still
check the saved identity. If the Cacti log reports a mapping update
failure, review the affected cluster with `map-nodes`. Check other
clusters for retained claims before assigning a replacement device.

A missing node retains its mapping. If a new name conflicts with the old
one, verify the rename in Slurm and Cacti, including capitalization. For a
mapping confirmed with this CLI or an empty automatic mapping left by a
controller change or device rename, preview retirement of the absent
name. If it still owns a live window, wait for expiry. Retirement stops
if the plugin cannot verify the schedule and device. Do not retire a
name during a temporary collection outage.

```sh
php plugins/hpcsched/cli/hpcsched.php map-nodes --cluster=1 --retire=n01 --format=json
php plugins/hpcsched/cli/hpcsched.php map-nodes --cluster=1 --retire=n01 --confirm=PLAN_HASH
```

Replace `n01` with the exact old spelling. Check the device ID (empty
for a cleared mapping). If the preview shows `expired_link`, compare its
schedule name and ID, device ID and start and end times with Maint. Use the
retirement preview’s own `plan_id` only if they match. Retirement removes
the mapping and releases any reviewed expired ownership link. It leaves
the Cacti device, Maint schedule and attachment intact. Preview and
confirm the replacement name separately.

Changing the poller, transport, active Slurm configuration path or REST
URL through the primary cluster editor or configuration import requires
fresh collection and review of CLI mappings. The web editor requires
access to every device whose CLI confirmation would be cleared. A
collection using the old configuration cannot publish after the change.
The plugin cannot detect an endpoint change behind an unchanged path
or URL. Pause scheduled applies before making that change and check
every device again.

## Preview and renew maintenance

Neither collection nor confirmation writes Maint schedules. With Maint
installed, preview the target device IDs and times for the same cluster.
For new jobs, use `--states=drain` so an unexpected DOWN event can still
trigger an alert unless an active MAINT reservation covers that node.

```sh
php plugins/hpcsched/cli/hpcsched.php sync-maint --cluster=1 --states=drain --dry-run --format=json
```

With an explicit policy, a FAIL flag alone never counts as DRAIN.
Existing jobs that omit `--states` keep the previous behavior. They cover
DOWN and also treat nodes displayed as drained or draining as eligible,
even when only FAIL is set. Active MAINT reservations take precedence
under every policy, including `none`.

| Option | Eligible node states |
| --- | --- |
| `--states=drain` | DRAIN flag present, excluding any node flagged DOWN |
| `--states=down` | DOWN, including DOWN+DRAIN |
| `--states=drain,down` | Both groups |
| `--states=none` | Reservations only |

Review warnings and removals before applying a narrower policy. With a
fresh complete snapshot and confirmed mapping, apply removes a plugin-owned
window if neither the selected states nor a reservation still covers it.
Unconfirmed windows expire without renewal. Repeat the same `--states`
option on every run, replacing `--dry-run` with `--apply` to opt in.
The command rebuilds the plan from the latest
stored snapshot before each apply. Run one copy at a time, for example
every five minutes after collection. Monitor the exit code, `errors`,
`warnings` and actual end times in Maint. A zero exit code can include a skipped cluster.

The default horizon is one hour, including for multi-day reservations.
A shorter reservation ends at its scheduled time. If collection stops or
the apply job fails to run again, existing windows expire and notifications
can resume during a reservation. Investigate missing or stale sections
before retrying. A row count mismatch after an upgrade can require a
fresh collection because an unchanged response preserves the old count.

### Verify maintenance history

After `sync-maint --apply`, run this query in the primary Cacti database.
Replace `1` and `n01` with the cluster ID and node name you reviewed.

```sql
SELECT id, recorded_at, operation, schedule_id, host_id, reason_kind,
       source_ref, start_time, end_time
FROM plugin_hpcsched_maint_audit
WHERE cluster_id = 1 AND node_name = 'n01'
ORDER BY id DESC LIMIT 20;
```

Each committed schedule change adds one row. Match `host_id` to the Cacti
device and `schedule_id` to Maint. Times are Unix seconds. `recorded_at`
is the time of the change. `create` and `update` show the new window,
device and reason. `remove` preserves the last owned window and reason.
The source is the reservation name, `slurm:drain` or `slurm:down`.
Dry runs, unchanged replays and natural expiry add no rows. An audit write
failure rolls back that schedule change. Other changes in the same run
can commit separately.

History starts at schema 4. The plugin keeps it after cluster removal
and has no automatic purge. Include it in database backups. Uninstall
keeps the table by default. Clearing the option to keep tables also
deletes the history on uninstall.

## Upgrade

1. Pause scheduled `sync-maint` jobs before replacing any files. Existing
   windows can expire during the pause, so alerts may resume.
2. Back up the Cacti database and the previous plugin directory together.
   Record local token paths separately because configuration exports redact
   them. Disable the plugin and let active readers finish.
3. Deploy the same verified revision to each host. Reopen **Plugins** as an
   administrator, enable the plugin and repeat the health, template and
   snapshot checks.
4. On the primary database, [preview mappings](#confirm-node-mappings-before-enabling-maintenance)
   for each cluster. Check confirmed pairs against your inventory, including
   devices renamed before this upgrade. Keep sync paused for any cluster
   with an incorrect pair. Never schedule the confirmation command.
5. [Preview maintenance](#preview-and-renew-maintenance) with the same state
   options as the scheduled job. Check target IDs, expiry times and proposed
   removals before resuming. Existing jobs can omit `--states`. For new
   jobs we recommend `--states=drain`.

### Stored data and rollback

Schema 5 adds `device_identity` to `plugin_hpcsched_node_map`. It stores
a digest of the current hostname for confirmed devices and includes the
description when the match depends on it. The upgrade cannot detect
earlier renames. A retry keeps the first digest. See
[how to review a renamed device](#review-a-renamed-node-or-a-different-controller).

Schema 3 added node mappings and Maint schedule links. Schema 4 added the
maintenance audit table without replaying earlier changes. To roll back
a schema change, restore the matching database and plugin backup together.
