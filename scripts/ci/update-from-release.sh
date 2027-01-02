#!/usr/bin/env bash
# Proves the update path on a real old site: installs the latest release image, seeds content, runs
# the four update steps with this checkout's php image, checks the data survived, then restores the
# backup into an emptied database and finds the seeded content with the release image.
# Only for disposable Docker hosts. `--self-check` tests the version lookup without Docker.
# Env: RELEASE_VERSION (default: newest vX.Y.Z tag), BRANCH_IMAGE_PHP (default: built here),
# UPDATE_REPORT_DIR (default: assets-ai/update-from-release), COMPOSER_AUTH (optional build secret).
set -euo pipefail
repo=${GITHUB_REPOSITORY:-bakers-build/bakers-build}

# Tag names on stdin; prints the highest vX.Y.Z as X.Y.Z.
latest_release() { sed -n 's/^v\([0-9]*\.[0-9]*\.[0-9]*\)$/\1/p' | sort -V | tail -n 1; }

if [ "${1:-}" = --self-check ]; then
  got=$(printf '%s\n' v0.9.0 v0.10.2 v0.10.10 v1.0.0-rc1 main v0.2.0 | latest_release)
  [ "$got" = 0.10.10 ] || { echo "self-check failed: got '$got'" >&2; exit 1; }
  got=$(printf 'main\n' | latest_release)
  [ -z "$got" ] || { echo "self-check failed: no release expected, got '$got'" >&2; exit 1; }
  echo "self-check ok"
  exit 0
fi

cd "$(dirname "$0")/../.."
out=${UPDATE_REPORT_DIR:-assets-ai/update-from-release}
mkdir -p "$out"
exec > >(tee "$out/update-from-release.log") 2>&1
echo "+ bash scripts/ci/update-from-release.sh at $(git rev-parse HEAD)"

version=${RELEASE_VERSION:-$(git ls-remote --tags --refs "https://github.com/$repo.git" | sed 's#.*refs/tags/##' | latest_release)}
[ -n "$version" ] || { echo "no release tag found" >&2; exit 1; }
release_image="ghcr.io/$repo/php:$version"
branch_image=${BRANCH_IMAGE_PHP:-bakers-update/php:branch}
if [ -z "${BRANCH_IMAGE_PHP:-}" ]; then
  secrets=()
  if [ -n "${COMPOSER_AUTH:-}" ]; then secrets+=(--secret id=composer_auth,env=COMPOSER_AUTH); fi
  docker build "${secrets[@]}" --target php -t "$branch_image" .
fi
echo "release $release_image -> branch $branch_image"

export COMPOSE_PROJECT_NAME="update-from-release-${GITHUB_RUN_ID:-$$}" COMPOSE_FILE=docker-compose.yml COMPOSE_PROFILES=
export DOMAIN=nginx DB_NAME=db DB_USER=db DB_PASSWORD=db DB_ROOT_PASSWORD=root
export DRUPAL_HASH_SALT=update-from-release-hash-salt-not-a-secret REGISTRY_IMAGE_NGINX=unused
cleanup() {
  docker compose logs --no-color > "$out/compose.log" 2>&1 || true
  docker compose down -v --remove-orphans || true
}
trap cleanup EXIT
drush() { docker compose run --rm --no-deps --entrypoint /var/www/html/vendor/bin/drush php "$@"; }

export REGISTRY_IMAGE_PHP=$release_image
docker compose up -d --wait db
docker compose run --rm install
# Content as the release stores it: a member, a customer, a project, a billing account, worklogs and a ship ticket.
drush php:eval '
$workspaces = \Drupal::entityTypeManager()->getStorage("bb_workspace")->loadMultiple();
$workspace = reset($workspaces) ?: throw new \RuntimeException("no workspace to join");
$member = \Drupal\user\Entity\User::create(["name" => "update-member", "mail" => "update-member@example.test", "status" => 1]);
$member->save();
\Drupal\og\Og::createMembership($workspace, $member)->save();
$types = \Drupal::entityTypeManager();
$group = $types->getStorage("bb_group")->create(["name" => "Update customer", "workspace_id" => $workspace->id(), "owner_user_id" => $member->id()]);
$group->save();
$project = $types->getStorage("bb_project")->create(["name" => "Update project", "key" => "UPD", "group_id" => $group->id(), "owner_user_id" => $member->id()]);
$project->save();
$types->getStorage("bb_track_account")->create(["name" => "Update account", "project_id" => $project->id()])->save();
$term = function (string $vid, string $name) use ($types, $workspace) {
  $term = $types->getStorage("bb_term")->create(["vid" => $vid, "name" => $name, "workspace_id" => $workspace->id()]);
  $term->save();
  return $term;
};
$ticket = $types->getStorage("bb_ticket")->create(["identifier" => "UPD-1", "title" => "Update shipment", "workflow" => "bb_work", "project_id" => $project->id(),
  "ticket_type" => $term("type", "ship")->id(), "recipe" => $term("recipe", "ship")->id()]);
$ticket->save();
// A failed run as the release stores it: a run has no kind yet.
$types->getStorage("bb_run")->create(["ticket_id" => $ticket->id(), "state" => "failed", "tokens" => 4321])->setErrorLog("update error log")->save();
// Two versions of a plan as the release stores them: nothing says which one is current.
foreach (["first", "second"] as $version) {
  $types->getStorage("bb_comment")->create(["ticket_id" => $ticket->id(), "type" => "plan", "body" => ["value" => "update plan $version", "format" => "bb_rich"]])->save();
}
// Machines: one in the private network, one with a direct address.
foreach (["update-own" => ["vpn_joined" => TRUE], "update-direct" => ["direct_url" => "ssh://user@100.64.0.10:22"]] as $host_key => $address) {
  $types->getStorage("bb_machine")->create(["name" => $host_key, "host_key" => $host_key, "owner_user_id" => $member->id()] + $address)->save();
}
// A runner that never reported its executor.
$types->getStorage("bb_conductor")->create(["conductor_id" => "update-runner", "label" => "Update runner", "project_id" => $project->id(), "owner_user_id" => $member->id()])->save();
// A runner its owner disabled.
$types->getStorage("bb_conductor")->create(["conductor_id" => "update-runner-off", "label" => "Update runner off", "project_id" => $project->id(), "owner_user_id" => $member->id(), "active" => FALSE])->save();
// Webhooks, templates, triggers and accounts switched on, off and without a value, which counts as off.
foreach (["on" => TRUE, "off" => FALSE, "none" => NULL] as $state => $value) {
  $types->getStorage("bb_webhook")->create(["name" => "update-$state", "url" => "https://example.test/hook", "workspace_id" => $workspace->id(), "owner_user_id" => $member->id(), "enabled" => $value])->save();
  $template = $types->getStorage("bb_ticket_template")->create(["name" => "update-$state", "title_pattern" => "Update", "description" => "Update", "workflow" => "bb_work", "project_id" => $project->id(), "owner_user_id" => $member->id(), "enabled" => $value]);
  $template->save();
  $types->getStorage("bb_ticket_trigger")->create(["bundle" => "template", "workspace_id" => $workspace->id(), "template_id" => $template->id(), "last_message" => "update-$state", "enabled" => $value,
    "trigger_type" => ["plugin_id" => "schedule", "plugin_configuration" => ["frequency" => "monthly", "day" => "1", "time" => "09:00", "timezone" => "UTC"]]])->save();
  $types->getStorage("bb_track_account")->create(["name" => "update-$state", "project_id" => $project->id(), "active" => $value])->save();
}
// Worklogs open, in a draft and in a billed sheet, where the release has billing sheets.
$account = $types->getStorage("bb_track_account")->loadByProperties(["name" => "Update account"]);
$account = reset($account);
$log = function (string $date, string $kind, ?object $on = NULL) use ($types, $member, $project, $account) {
  $entry = $types->getStorage("bb_track_worklog")->create(["owner_user_id" => $member->id(), "work_date" => $date, "timezone" => "UTC",
    "duration_seconds" => 3600, "description" => "Update $kind", "project_id" => $project->id(), "account_id" => ($on ?? $account)->id()]);
  $entry->save();
  return $entry;
};
// A service account as the release stores it: no field for the name its creator typed.
$types->getStorage("user")->create(["name" => "service-incident-bot-1a2b3c4d", "status" => 1, "bb_service_workspace" => $workspace->id()])->save();
$log("2026-01-05", "open");
if ($types->hasDefinition("bb_track_billing_sheet")) {
  $draft = $log("2026-01-06", "draft");
  $billed = $log("2026-01-07", "billed");
  $sheets = \Drupal::service("bb_track.billing_sheets");
  $sheets->bill($sheets->create($account, "2026-01-07", "2026-01-07", [$billed->uuid()], NULL), "UPD-INV");
  $sheets->create($account, "2026-01-06", "2026-01-06", [$draft->uuid()], NULL);
  // Fixed-fee accounts: one with its released fee on a billed sheet, one with only a worklog on a draft.
  foreach (["billed", "draft"] as $kind) {
    $fixed = $types->getStorage("bb_track_account")->create(["name" => "Update fee $kind", "project_id" => $project->id(), "billing_type" => "fixed_fee", "fee_kind" => "single", "fixed_fee" => "1500.00"]);
    $fixed->save();
    if ($kind === "billed") {
      // Only a user who may bill releases a fee.
      $switcher = \Drupal::service("account_switcher")->switchTo($types->getStorage("user")->load(1));
      \Drupal::service("bb_track.account_fees")->release($fixed, "single");
      $switcher->switchBack();
    }
    $sheet = $sheets->create($fixed, "2026-01-08", "2026-01-08", [$log("2026-01-08", $kind, $fixed)->uuid()], NULL, $kind === "billed" ? ["single"] : []);
    $kind === "billed" && $sheets->bill($sheet, "UPD-FEE");
  }
}
echo "seeded\n";'

export REGISTRY_IMAGE_PHP=$branch_image
# The four steps of an update (docs/self-hosting/server.md).
docker compose run --rm site backup 2>&1 | tee "$out/backup.log"
backup=$(sed -n 's/.*backup complete: \([^ ]*\) .*/\1/p' "$out/backup.log")
[ -n "$backup" ] || { echo "the log names no backup" >&2; exit 1; }
in_site() { local tool=$1; shift; docker compose run --rm --no-deps -T --entrypoint "$tool" site "$@"; }
modes=$(in_site stat -c '%a %u' /backups "$backup" | tr '\n' ' ')
[ "$modes" = "700 1000 600 1000 " ] || { echo "the backup is readable by others: $modes" >&2; exit 1; }
docker compose down
docker compose up -d php cron
serves() { docker compose exec -T php nc -z 127.0.0.1 9000; }
sleep 15
if serves; then echo "PHP serves before the update" >&2; exit 1; fi
docker compose logs php | grep 'docker compose run --rm site update' >/dev/null || { echo "the log does not name the update command" >&2; exit 1; }
docker compose run --rm site update 2>&1 | tee "$out/update.log"
# A display import that exhausts memory can still leave drush exiting 0 on some paths.
if grep -q 'Allowed memory size' "$out/update.log"; then echo "update ran out of memory" >&2; exit 1; fi
for _ in $(seq 30); do if serves; then break; fi; sleep 2; done
serves || { echo "PHP does not serve after the update" >&2; exit 1; }
drush php:eval '
$types = \Drupal::entityTypeManager();
user_load_by_name("update-member") ?: throw new \RuntimeException("member lost");
// The update derives the typed name and creates the author of deleted accounts.
(string) user_load_by_name("service-incident-bot-1a2b3c4d")->getDisplayName() === "incident-bot" ?: throw new \RuntimeException("service account name not derived");
user_load_by_name("Unknown user")?->isBlocked() ?: throw new \RuntimeException("unknown user missing");
$types->getStorage("bb_project")->loadByProperties(["key" => "UPD"]) ?: throw new \RuntimeException("project lost");
$types->getStorage("bb_track_account")->loadByProperties(["name" => "Update account"]) ?: throw new \RuntimeException("account lost");
// The import removed the displays of the detail pages that no longer exist.
foreach (["bb_track_account.bb_track_account.full", "bb_invite.bb_invite.full", "bb_ticket_trigger.template.default", "consumer.consumer.default"] as $display) {
  \Drupal\Core\Entity\Entity\EntityViewDisplay::load($display) && throw new \RuntimeException("$display not removed");
}
// The released ship ticket keeps its type and recipe (the deployment rename shipped in the release).
$ticket = $types->getStorage("bb_ticket")->loadByProperties(["identifier" => "UPD-1"]);
$ticket = reset($ticket) ?: throw new \RuntimeException("ship ticket lost");
$ticket->get("ticket_type")->entity?->label() === "ship" && $ticket->get("recipe")->entity?->label() === "ship" ?: throw new \RuntimeException("ship ticket lost its type or recipe");
// Every released run is a run of its ticket and keeps its data.
$runs = $types->getStorage("bb_run")->loadByProperties(["ticket_id" => $ticket->id()]);
$run = reset($runs) ?: throw new \RuntimeException("run lost");
$kept = [$run->bundle(), $run->get("state")->value, (int) $run->get("tokens")->value, $run->getErrorLog()];
$kept === ["ticket", "failed", 4321, "update error log"] ?: throw new \RuntimeException("run changed: " . json_encode($kept));
// The update marks no comment as replaced; a new one can replace an old one, but only once.
$comments = $types->getStorage("bb_comment");
$plans = array_values($comments->loadByProperties(["ticket_id" => $ticket->id(), "type" => "plan"]));
foreach ($plans as $plan) {
  $plan->hasField("replaces") ?: throw new \RuntimeException("comment without the field replaces: " . json_encode([
    "schema" => \Drupal::service("update.update_hook_registry")->getInstalledVersion("bb_core"),
    "in code" => isset($plan::baseFieldDefinitions($types->getDefinition("bb_comment"))["replaces"]),
    "installed" => \Drupal::entityDefinitionUpdateManager()->getFieldStorageDefinition("replaces", "bb_comment") !== NULL,
    "known" => array_keys($plan->getFieldDefinitions()),
    "cached" => \Drupal::database()->query("SELECT cid, created FROM {cache_discovery} WHERE cid LIKE :cid", [":cid" => "entity_%field_definitions:bb_comment%"])->fetchAllKeyed(),
    "now" => time(),
  ]));
}
$kept = array_map(fn ($plan) => [$plan->get("body")->value, $plan->get("replaces")->target_id, $plan->isPublished()], $plans);
$kept === [["update plan first", NULL, TRUE], ["update plan second", NULL, TRUE]] ?: throw new \RuntimeException("comments changed: " . json_encode($kept));
isset(\Drupal::entityDefinitionUpdateManager()->getChangeSummary()["bb_comment"]) && throw new \RuntimeException("bb_comment still has a pending schema change");
$successor = fn () => $comments->create(["ticket_id" => $ticket->id(), "type" => "plan", "body" => ["value" => "update plan third", "format" => "bb_rich"], "replaces" => $plans[0]->id()])->save();
$successor();
try {
  $successor();
  $refused = FALSE;
}
catch (\Drupal\Core\Entity\EntityStorageException) {
  $refused = TRUE;
}
$refused ?: throw new \RuntimeException("the database accepts a second successor");
// Neither a released runner nor its runs have an executor or runtime: unknown, not a guess.
$runners = $types->getStorage("bb_conductor")->loadByProperties(["conductor_id" => "update-runner"]);
$runner = reset($runners) ?: throw new \RuntimeException("runner lost");
$unknown = [$runner->get("executor")->value, $run->get("executor")->value, $run->get("runtime")->value];
$unknown === [NULL, NULL, NULL] ?: throw new \RuntimeException("executor or runtime not empty: " . json_encode($unknown));
// Every machine starts enabled, and a runner keeps the state its owner gave it.
foreach (["bb_machine" => ["host_key", ["update-own" => TRUE, "update-direct" => TRUE]], "bb_conductor" => ["conductor_id", ["update-runner" => TRUE, "update-runner-off" => FALSE]]] as $type => [$key, $states]) {
  foreach ($states as $id => $enabled) {
    $entries = $types->getStorage($type)->loadByProperties([$key => $id]);
    $entry = reset($entries) ?: throw new \RuntimeException("$type lost: $id");
    $entry->isPublished() === $enabled ?: throw new \RuntimeException("$type enabled or disabled by the update: $id");
  }
}
// Webhooks, templates, triggers and accounts keep their state; no value is off.
foreach (["bb_webhook" => "name", "bb_ticket_template" => "name", "bb_ticket_trigger" => "last_message", "bb_track_account" => "name"] as $type => $key) {
  foreach (["on" => TRUE, "off" => FALSE, "none" => FALSE] as $state => $enabled) {
    $entries = $types->getStorage($type)->loadByProperties([$key => "update-$state"]);
    $entry = reset($entries) ?: throw new \RuntimeException("$type lost: $state");
    $entry->isPublished() === $enabled ?: throw new \RuntimeException("$type switched by the update: $state");
  }
}
// A thread has a context after the update; the query fails without its column.
$types->getStorage("bb_thread")->getQuery()->accessCheck(FALSE)->condition("context", "x")->execute() === [] ?: throw new \RuntimeException("a thread got a context");
// bakers builds the private network address from the state; the direct one is stored.
foreach (["update-own" => [NULL, TRUE, "ssh://bakers@bb-update-own"], "update-direct" => ["ssh://user@100.64.0.10:22", FALSE, "ssh://user@100.64.0.10:22"]] as $host_key => $expected) {
  $machines = $types->getStorage("bb_machine")->loadByProperties(["host_key" => $host_key]);
  $machine = reset($machines) ?: throw new \RuntimeException("machine lost: $host_key");
  $kept = [$machine->get("direct_url")->value, (bool) $machine->get("vpn_joined")->value, $machine->get("connection_url")->value];
  $kept === $expected ?: throw new \RuntimeException("machine address changed: " . json_encode($kept));
}
// Each seeded worklog carries the billing status of its sheet; the open one always exists.
foreach (["open", "draft", "billed"] as $kind) {
  $found = $types->getStorage("bb_track_worklog")->loadByProperties(["description" => "Update $kind"]);
  $kind === "open" && !$found && throw new \RuntimeException("billing status lost: open");
  foreach ($found as $entry) {
    $entry->get("billing_status")->value === $kind ?: throw new \RuntimeException("billing status lost: $kind");
  }
}
// An entry the release stored as open can become non-billable.
$open = $types->getStorage("bb_track_worklog")->loadByProperties(["description" => "Update open"]);
$open = reset($open);
$open->setNonBillable(TRUE)->save();
$types->getStorage("bb_track_worklog")->loadUnchanged($open->id())->isNonBillable() ?: throw new \RuntimeException("open worklog did not become non-billable");
// A fixed fee stays one single fee; only the billed one is released and on its sheet.
foreach (["billed" => ["single"], "draft" => []] as $kind => $fees) {
  foreach ($types->getStorage("bb_track_account")->loadByProperties(["name" => "Update fee $kind"]) as $fixed) {
    $fixed->get("fee_kind")->value === "single" && $fixed->get("fee_released")->isEmpty() === ($kind === "draft") && (float) $fixed->get("fixed_fee")->value === 1500.0
      ?: throw new \RuntimeException("fixed fee not kept as a single fee: $kind");
    foreach ($types->getStorage("bb_track_billing_sheet")->loadByProperties(["account_id" => $fixed->id()]) as $sheet) {
      array_column($sheet->get("fees")->getValue(), "value") === $fees ?: throw new \RuntimeException("wrong fees on the $kind sheet");
    }
  }
}
echo "update checks passed\n";'

# The documented restore: the previous version on an emptied database.
docker compose down
export REGISTRY_IMAGE_PHP=$release_image
docker compose up -d --wait db
docker compose exec -T db sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "DROP DATABASE $MYSQL_DATABASE; CREATE DATABASE $MYSQL_DATABASE"'
in_site gunzip -c "$backup" | docker compose exec -T db sh -c 'exec mysql --max-allowed-packet=1G -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"'
drush php:eval '
$types = \Drupal::entityTypeManager();
user_load_by_name("update-member") ?: throw new \RuntimeException("member not restored");
$types->getStorage("bb_project")->loadByProperties(["key" => "UPD"]) ?: throw new \RuntimeException("project not restored");
$tickets = $types->getStorage("bb_ticket")->loadByProperties(["identifier" => "UPD-1"]);
$runs = $types->getStorage("bb_run")->loadByProperties(["ticket_id" => (reset($tickets) ?: throw new \RuntimeException("ticket not restored"))->id()]);
$run = reset($runs) ?: throw new \RuntimeException("run not restored");
$run->getErrorLog() === "update error log" ?: throw new \RuntimeException("run log not restored");
echo "restore checks passed\n";'
