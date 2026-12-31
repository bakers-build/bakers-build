# Runner JSON:API Contract (Phase 3)

Auth: `simple_oauth` in production, with one Drupal user per runner node. The node role needs `register bakers conductor`, `claim bakers tickets`, and read access to bakers.build tickets/runs. Functional tests use `basic_auth`, which only test instances install; the server-side access and guard logic is auth-transport independent.

| Logical operation (`03-control-plane.md` §1) | HTTP |
|---|---|
| `heartbeat_conductor()` | `POST /jsonapi/bakers/heartbeat` with the full registration: `conductor_id` (`<machine_id>-<project>-<variant>`), `host_key` (the machine's `machine_id`), optional `machine_label` (names a new machine), optional `ssh_user` (the local user the runner works as; only a new machine takes it as its *SSH user*, and `root`, an invalid name or none gives `bakers`), `label` (names a new runner), `conductor_name` (the variant), `project`, `states`, `workspace_root`, `executor` (the plugin id of the runner's executor, for example `herdr-core`; any id is accepted). Each heartbeat replaces the stored `executor`, and one without it clears the value: `null` means unknown, as for a runner on an older CLI. The number of tickets the machine takes on (`max_parallel`) is never sent: a new machine starts with 5 and only the machine form changes it. A payload without `conductor_id` or `host_key` gets `422` naming `bakers init`. An unknown `conductor_id` for a machine, project and variant that already have a runner gets `409`, naming that runner and creating nothing; resend with `adopt` (its UUID) to move it to the new id, or with `create_new: true` to register another. Registration omits `current_load` so a startup ping cannot overwrite a live process's reported load; a later heartbeat supplies load. `project` is looked up among the projects the owner can see, inside `workspace`/`workspace_id` when given; an unknown workspace gets the same 422 as an unknown project, and a name shared by several such projects is refused as ambiguous. The `conductor_id` is not a credential: a new id another user already holds gets `409` (`belongs to another user`). To recover, remove `machine_id` from `~/.bakers/machine.config.js` and run `bakers init`, which gives the machine a fresh id; a site administrator can also delete the runner that holds the id. Every heartbeat requires the owner's own Contributor or Admin rank in the project's workspace; a refusal is the same 422 as for an unknown project. A runner moved to another project keeps that binding while its owner may still register there. Returns the runner document (`data.id` is the UUID). |
| `offline_conductor()` | `POST /jsonapi/bb_conductor/{uuid}/offline`. No body values. Requires entity update plus ownership (or instance admin). Sets offline, lease expiry to now, reported load 0, and recomputes the machine aggregate. Idempotent; does not create. Older generic registration upsert and status PATCH callers fail once server-maintained fields are protected; ship a compatible CLI with that restriction. |
| `claim_next_ticket()` | `POST /jsonapi/bakers/claim-next` with `{data:{attributes:{conductor_id,lease_seconds}}}`; `conductor_id` is required, and `machine_id` is accepted in its place as a legacy alias. Optional `exclude_tickets` lists ticket and thread UUIDs not to claim. With `accepts_threads: true` a waiting thread of the runner is claimed before any ticket; without it the runner gets tickets only. A thread with labels is claimed only with `accepts_thread_labels: true` as well; otherwise it keeps waiting, because the runner would ignore its labels. `accepts_thread_worktrees: true` says that the runner can give a thread its own worktree; without it such a thread ends with the reason to update the runner. That holds with labels too, when `accepts_thread_labels` is missing. `accepts_thread_resume: true` says that the runner can open an earlier conversation; without it a resumed thread ends with the reason to update the runner. `accepts_thread_context: true` says that the runner passes a thread's `context` to its agent; without it a new thread that has one ends with the reason to update the runner. Returns `201` with a `bb_run--ticket` or, for a thread, a `bb_run--thread` document, `200` with `meta.claim.reason` `machine_capacity` when the machine is full, or `204` when nothing is eligible or the runner is inactive. A `204` can name a number in the header `X-Bakers-Last`; sent back as the optional attribute `last`, it limits the next search to what changed since. Leave it out at least once a minute, because not every reason for a claim is in that log; without it, or with one the server cannot use, everything is searched. A missing or unknown id gets `404`; a runner of another user, or one whose project you can no longer register runners for, gets `403`. |
| `fetch_matching_tickets()` | `GET /jsonapi/bb_ticket/bb_ticket?...` for candidates, board, observability, and reconcile reads. This is not the primary dispatch path. |
| `claim_ticket()` | `POST /jsonapi/bb_ticket/{ticket_uuid}/claim` with the same `conductor_id` and `lease_seconds` as `claim_next_ticket()`, and the same `404` and `403`. Returns `201` with a `bb_run--ticket` document or `409 claim_conflict`, also for an inactive runner. |
| `renew_run()` | `PATCH /jsonapi/bb_run/ticket/{uuid}` for `claim_expires_at` and optional active `state`. Expired leases cannot be renewed. |
| `release_run()` | `PATCH /jsonapi/bb_run/ticket/{uuid}` with terminal `state` (`released`, `succeeded`, `failed`) and optional observability fields. A thread's run takes both calls at `/jsonapi/bb_run/thread/{uuid}`, from the runner's owner only; ending it ends the thread. There `worktree_path` holds the worktree of the thread, and `worktree_kept` why the runner did not remove it. |
| `record_run_plugins()` | `PATCH /jsonapi/bb_run/ticket/{uuid}` or `/jsonapi/bb_run/thread/{uuid}` with `executor` and `runtime`, the plugin ids of where the run works. The runner sends both in one request of their own once it has chosen the runtime, before the agent starts; a refusal does not stop the run. A run on the host has the runtime `host`. The claim does not set them. `null` means unknown: an older CLI, an earlier run, or one that ended before the choice. |
| `fetch_ticket_states_by_ids()` | `GET /jsonapi/bb_ticket/bb_ticket?filter[id][condition][path]=id&filter[id][condition][operator]=IN&filter[id][condition][value][]=...` |

## Dispatch

`claim_next_ticket()` is the runner poll operation. The server filters candidates by the runner's `project_id` and — **only when the runner's registered `states` list is non-empty** — by state (an empty/absent list applies no state filter, so the runner serves every claimable state in its project), prefilters by server-managed dispatch fields, sorts by SPEC §10.4 (`priority` null-last, `created`, `identifier`), then applies the full SPEC §10.3 eligibility check (state type, assignee priority, blockers, lease) before creating the run lease.

The stock JSON:API candidate filter may use:

```text
filter[state][condition][path]=state
filter[state][condition][operator]=IN
filter[state][condition][value][]=todo
filter[state][condition][value][]=working
filter[blockers][condition][path]=has_open_blockers
filter[blockers][condition][value]=0
filter[lease-missing][condition][path]=claim_lease_expires_at
filter[lease-missing][condition][operator]=IS NULL
filter[lease-expired][condition][path]=claim_lease_expires_at
filter[lease-expired][condition][operator]=<
filter[lease-expired][condition][value]=<now>
```

That read is intentionally only a candidate read. The assignee priority rule and state-type checks are enforced by the claim endpoints, not trusted from the stock filter.

## Ticket reads

The ticket collection and single ticket (`GET /jsonapi/bb_ticket/bb_ticket`, `…/{uuid}`) send an `ETag`. Repeat the request with `If-None-Match: <etag>` and an unchanged answer comes back as `304 Not Modified` without a body; any change to what you would receive gives `200` with a new `ETag`. The ETag only saves the transfer: the server still builds the answer, and a 304 only ever answers the account whose own answer is unchanged. Rows tied on the sort field (`sort=-changed`) come back in any order, which changes the ETag; add a tie-breaker: `sort=-changed,drupal_internal__id`.

`include=runs` serializes every run of every ticket and is slow on lists. For each ticket's active run use [`bakers_ticket_list`](/cli/tools) with `closed: false` and `sort: -changed`: its `active_run` comes from one query per page.

## Lease Semantics

Every run belongs to one ticket (`bb_run--ticket`, with `ticket_id`) or one thread (`bb_run--thread`, with `thread_id`). A thread takes no place in the machine's `max_parallel`, and bakers.build stores no transcript of its runs, only their error log.

Claim creates a `bb_run` with `state=claimed`, `claim_owner=machine_id`, `claim_expires_at=now+lease_seconds` (default 300 seconds, max 3600), `state_at_start`, `handler_id`, and optional `session_user_id`.

The standard claim path refuses a ticket when a terminal run already exists for
the ticket's current state (`bb_run.state_at_start == bb_ticket.state`).
This prevents an unchanged dispatchable ticket from being claimed again
immediately after a successful run. Continuation turns require an explicit
continuation policy rather than implicit re-claiming through `claim-next`.

Runner accounts may update only their own runner registration and their own run lease/observability fields. Identity fields such as `ticket_id`, `conductor_id`, `claim_owner`, `state_at_start`, `handler_id`, and `session_user_id` are not runner-writable after claim.

Expired leases are not renewable; the ticket must be claimed again. Terminal runs (`released`, `succeeded`, `failed`) cannot be reactivated. The claim service performs a post-save drift check; any remaining sub-request race is handled by reconciliation.

Runner nodes never write ticket content or ticket state. Write-back remains the agent-session path.
