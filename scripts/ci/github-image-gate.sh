#!/usr/bin/env bash
# Only for disposable CI runners: never point this at a deployment daemon.
set -euo pipefail
revision=${CI_SOURCE_SHA:-$GITHUB_SHA}
source_ref=${CI_SOURCE_REF:-$GITHUB_REF_NAME}
# Every Docker name is the run's own: two gates on one host (push to next, release PR into main) run side by side.
id=gate-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT
export REGISTRY_IMAGE_PHP=bakers-gate/php:$id REGISTRY_IMAGE_NGINX=bakers-gate/nginx:$id REGISTRY_IMAGE_E2E=bakers-gate/e2e:$id
mkdir -p gate-reports
images=(php php-test nginx docs)
labels=()
if [ -n "${CI_RELEASE_VERSION:-}" ]; then labels+=(--label "org.opencontainers.image.version=$CI_RELEASE_VERSION"); fi
# Authenticates composer's GitHub downloads in the php stages (Dockerfile); the token stays out of layers.
secrets=()
if [ -n "${COMPOSER_AUTH:-}" ]; then secrets+=(--secret id=composer_auth,env=COMPOSER_AUTH); fi
for image in "${images[@]}"; do
  docker build "${labels[@]}" "${secrets[@]}" --target "$image" --label "org.opencontainers.image.revision=$revision" \
    --build-arg "CI_COMMIT_REF_NAME=$source_ref" --build-arg "CI_COMMIT_SHORT_SHA=${revision:0:8}" \
    -t "bakers-gate/$image:$id" .
done
docker build -f docker/e2e/Dockerfile -t "$REGISTRY_IMAGE_E2E" .
for image in php php-test nginx docs e2e; do
  docker image inspect "bakers-gate/$image:$id" > "gate-reports/$image.json"
done
printf '%s\n' "commit=$revision" "tree=$(git rev-parse 'HEAD^{tree}')" "run=$GITHUB_RUN_ID" "attempt=$GITHUB_RUN_ATTEMPT" > gate-reports/candidate.txt

# The runner is persistent: each run removes its own containers, also on failure.
remove_containers() { docker rm -f "$id-phpunit" "$id-browser" "$id-integration" >/dev/null 2>&1 || true; }
trap remove_containers EXIT
docker run --name "$id-phpunit" --user root -e SIMPLETEST_DB=sqlite://localhost/:memory: \
  "bakers-gate/php-test:$id" sh -c 'cd /var/www/html && ./vendor/bin/paratest --configuration=phpunit.xml --testsuite unit-kernel --processes 16 --log-junit /tmp/junit.xml' || phpunit_status=$?
docker cp "$id-phpunit:/tmp/junit.xml" gate-reports/junit-phpunit.xml
if [ "${phpunit_status:-0}" != 0 ]; then exit "$phpunit_status"; fi

export COMPOSE_PROJECT_NAME=$id-recipe
export COMPOSE_FILE=docker-compose.yml:docker/e2e/compose.yml
export COMPOSE_PROFILES=e2e,previews
# The stack's own preview server: frps behind the nginx gate, for the @preview-server scenarios.
export PREVIEW_DOMAIN=preview.test PREVIEW_PLUGIN_SECRET=e2e-preview-plugin-secret
cleanup() {
  docker compose logs --no-color > "gate-reports/$COMPOSE_PROJECT_NAME.log" 2>&1 || true
  docker compose down -v --remove-orphans || true
  remove_containers
}
trap cleanup EXIT
docker compose run --rm install
docker compose up -d --no-build --wait php nginx mailpit frps
status=0
docker compose run --name "$id-browser" --no-deps runner bash -c '
cd tests/playwright && npm run typecheck && npm run test:unit || exit 1
status=0
npm test -- --retries=1 --workers=6' || status=$?
for path in tests/playwright/junit-playwright.xml tests/playwright/playwright-report tests/playwright/test-results; do
  docker cp "$id-browser:/repo/$path" gate-reports/ || true
done
# The conductor suite stores run logs, which the browser suite expects off.
GATE_RUN_LOG_STORAGE=1 docker compose up -d --no-build --wait --no-deps --force-recreate php nginx
docker compose run --name "$id-integration" --no-deps runner \
  bash /repo/scripts/e2e/run-integration.sh /bakers-test/env || status=1
docker cp "$id-integration:/repo/tests/artifacts/bakers/junit-integration.xml" gate-reports/ || true
cleanup
if [ "$status" != 0 ]; then exit "$status"; fi
# A separate database proves config/sync without importing it into the recipe world.
export COMPOSE_PROJECT_NAME=$id-config
export COMPOSE_FILE=docker-compose.yml
export COMPOSE_PROFILES=
# `compose run` ignores depends_on health, and site-deploy.sh queries the database at once.
docker compose up -d --wait db
# The deploy service as every `up` runs it: the empty database installs, the next run updates it.
docker compose run --rm -e ADMIN_EMAIL=admin@example.test deploy
docker compose run --rm deploy
docker compose run --rm --no-deps --entrypoint /var/www/html/vendor/bin/drush php status
