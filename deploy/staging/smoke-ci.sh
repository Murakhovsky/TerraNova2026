#!/usr/bin/env bash
# Disposable GitHub-hosted CI only: verify real isolated Compose and static assets.
set -Eeuo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]] || {
  echo 'BLOCKED: staging smoke is only for disposable GitHub-hosted CI'; exit 2;
}
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
export COS_FED_STAGING_SHA="$(git rev-parse HEAD)"
# Test-only secrets never shared with a server.
export COS_FED_STAGING_DB_PASSWORD=staging-ci-db-password
export COS_FED_STAGING_ROOT_PASSWORD=staging-ci-root-password
export COS_FED_STAGING_APP_SECRET=staging-ci-app-secret-0123456789abcdef
export COS_FED_STAGING_SPATIAL_SECRET=staging-ci-spatial-secret-0123456789abcdef
export COS_FED_STAGING_MERCURE_SECRET=staging-ci-mercure-secret-0123456789abcdef
export COS_FED_STAGING_SECRET_MASTER_KEY="$(openssl rand -hex 32)"
# Rehearse the AWS-sized envelope (496 MiB aggregate + at least 256 MiB host reserve).
export COS_FED_STAGING_MYSQL_MEM_LIMIT=300m
export COS_FED_STAGING_REDIS_MEM_LIMIT=16m
export COS_FED_STAGING_MERCURE_MEM_LIMIT=20m
export COS_FED_STAGING_PHP_MEM_LIMIT=144m
export COS_FED_STAGING_NGINX_MEM_LIMIT=16m
compose=(docker compose -p cos-federation-staging --env-file /dev/null -f deploy/staging/federation-compose.yml)
docker tag cos-symfony-php:local "cos-fed-staging-php:$COS_FED_STAGING_SHA"
docker tag cos-nginx:latest "cos-fed-staging-nginx:$COS_FED_STAGING_SHA"
metrics="$(mktemp)"
sampler_pid=""
sample_memory() {
  while true; do
    ids="$(docker ps -q --filter label=com.docker.compose.project=cos-federation-staging)"
    if [[ -n "$ids" ]]; then
      # Docker stats strips inactive file cache; report observed usage, not a hard safety ceiling.
      docker stats --no-stream --format '{{json .}}' $ids >> "$metrics" || true
    fi
    sleep 1
  done
}
cleanup() {
  local result=$?
  if [[ -n "$sampler_pid" ]]; then kill "$sampler_pid" 2>/dev/null || true; wait "$sampler_pid" 2>/dev/null || true; fi
  mkdir -p tmp/staging-smoke
  cp "$metrics" tmp/staging-smoke/docker-stats.jsonl
  echo "Staging Docker memory observations (redacted stats only):"
  tail -n 25 "$metrics"
  rm -f "$metrics"
  if (( result != 0 )); then
    for id in $(docker ps -aq --filter label=com.docker.compose.project=cos-federation-staging); do
      docker inspect --format '{{.Name}} status={{.State.Status}} oom={{.State.OOMKilled}} exit={{.State.ExitCode}}' "$id" || true
    done
  fi
  "${compose[@]}" down --volumes
}
trap cleanup EXIT
sample_memory &
sampler_pid=$!
"${compose[@]}" config --quiet
"${compose[@]}" up -d --wait --no-build mysql redis mercure
"${compose[@]}" run --rm --no-deps php php bin/console cos:schema:migrate
"${compose[@]}" run --rm --no-deps php php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
"${compose[@]}" up -d --wait --no-build php nginx
curl --fail --silent --show-error --max-time 10 http://127.0.0.1:18081/health
echo
echo "Checking login route"
"${compose[@]}" exec -T php php bin/console router:match /auth/login --method=GET
login_file="$(mktemp)"
login_status="$(curl --silent --show-error --max-time 20 -o "$login_file" -w '%{http_code}' http://127.0.0.1:18081/auth/login)"
echo "Login HTTP status=$login_status"
if [[ "$login_status" != 200 ]]; then
  head -c 1000 "$login_file"; echo
  "${compose[@]}" logs --no-color --tail=20 nginx php
  rm -f "$login_file"
  exit 1
fi
html="$(cat "$login_file")"
rm -f "$login_file"
grep -q 'data-cos-public="auth-login"' <<<"$html"
# Test link/script URLs and importmap targets; logical specifiers are not physical files.
python3 deploy/staging/browser-asset-urls.py --self-test
asset_urls="$(python3 deploy/staging/browser-asset-urls.py <<<"$html")"
mapfile -t assets <<<"$asset_urls"
test "${#assets[@]}" -gt 0
test "${#assets[@]}" -gt 0
css=0
js=0
for asset in "${assets[@]}"; do
  echo "Checking asset $asset"
  content_type="$(curl --fail --silent --show-error --max-time 10 -o /dev/null -w '%{content_type}' "http://127.0.0.1:18081$asset")"
  case "${asset%%\?*}" in
    *.css) [[ "$content_type" == text/css* ]]; css=$((css + 1));;
    *.js) [[ "$content_type" == *javascript* ]]; js=$((js + 1));;
  esac
done
(( css > 0 && js > 0 ))
echo "Isolated staging smoke PASS: css=$css javascript=$js; 496 MiB aggregate hard limits; no operator acceptance"
