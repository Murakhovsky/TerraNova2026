#!/usr/bin/env bash
# Operator-authorized low-RAM isolated #431 launch. Never builds images or writes production data.
set -Eeuo pipefail
umask 077
[[ "${COS_FED_STAGING_OPERATOR_APPROVAL:-}" == APPROVE_ISOLATED_FEDERATION_STAGING ]] || exit 64
[[ $# == 3 ]] || { echo 'Usage: approval + script SOURCE_SHA CHECKOUT_SHA TREE_SHA'; exit 64; }
source_sha="$1"; checkout_sha="$2"; tree_sha="$3"
for sha in "$source_sha" "$checkout_sha" "$tree_sha"; do [[ "$sha" =~ ^[a-f0-9]{40}$ ]] || exit 64; done
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
[[ "$ROOT" == "$HOME"/cos-staging-431.* ]] || { echo 'BLOCKED: staging root must be dedicated'; exit 2; }
[[ ! -e .env && ! -e .staging.env ]] || { echo 'BLOCKED: existing environment'; exit 2; }
bundle="$ROOT/staging-image-bundle"
(cd "$bundle" && sha256sum --check SHA256SUMS)
grep -Fxq "source_sha=$source_sha" "$bundle/revision.txt"
grep -Fxq "checkout_sha=$checkout_sha" "$bundle/revision.txt"
grep -Fxq "tree_sha=$tree_sha" "$bundle/revision.txt"
if docker info >/dev/null 2>&1; then D=(docker)
elif sudo -n docker info >/dev/null 2>&1; then D=(sudo -n docker)
else echo 'BLOCKED: Docker unavailable'; exit 2; fi
# Refuse any older staging project rather than overwriting test data.
[[ -z "$("${D[@]}" ps -aq --filter label=com.docker.compose.project=cos-federation-staging)" ]] || { echo 'BLOCKED: staging project already exists'; exit 2; }
python3 bin/ops/cos_docker_fleet_audit.py --inspect-logs
[[ -z "$(ss -H -ltn 'sport = :18081')" ]] || { echo 'BLOCKED: occupied port'; exit 2; }
ram() { free -m | awk '/^Mem:/ {print $7}'; }
capacity() {
  local min="$1" available disk
  available="$(ram)"; disk="$(df -Pm "$ROOT" | awk 'NR==2 {print $4}')"
  echo "available_memory_mib=$available available_disk_mib=$disk"
  (( available >= min && disk >= 12288 )) || { echo 'BLOCKED: host reserve'; return 2; }
}
capacity 752
# Load only CI smoke-tested images; no AWS build or production tags.
"${D[@]}" load -i "$bundle/images.tar.gz" >/dev/null
"${D[@]}" image inspect "cos-fed-staging-php:$checkout_sha" >/dev/null
"${D[@]}" image inspect "cos-fed-staging-nginx:$checkout_sha" >/dev/null
capacity 752
env_file="$ROOT/.staging.env"
for key in DB_PASSWORD ROOT_PASSWORD APP_SECRET SPATIAL_SECRET MERCURE_SECRET SECRET_MASTER_KEY; do
  printf 'COS_FED_STAGING_%s=%s\n' "$key" "$(openssl rand -hex 32)" >> "$env_file"
done
cat >> "$env_file" <<ENV
COS_FED_STAGING_SHA=$checkout_sha
COS_FED_STAGING_MYSQL_MEM_LIMIT=300m
COS_FED_STAGING_REDIS_MEM_LIMIT=16m
COS_FED_STAGING_MERCURE_MEM_LIMIT=20m
COS_FED_STAGING_PHP_MEM_LIMIT=144m
COS_FED_STAGING_NGINX_MEM_LIMIT=16m
ENV
# Exact Compose project, explicit isolated environment, no inherited production .env.
C=("${D[@]}" compose -p cos-federation-staging --env-file "$env_file" -f "$ROOT/deploy/staging/federation-compose.yml")
"${C[@]}" config --format json | python3 -c '
import json,sys
v=json.load(sys.stdin); s=v["services"]
assert v["name"]=="cos-federation-staging"
assert set(s)=={"mysql","redis","mercure","php","nginx"}
assert sum(int(x["mem_limit"]) for x in s.values())==496*1024*1024
assert v["networks"]["staging_internal"]["internal"] is True
for name,x in s.items():
    assert set(x["networks"])==({"staging_internal","staging_ingress"} if name=="nginx" else {"staging_internal"})
    assert not x.get("privileged") and not x.get("network_mode")
    assert all(y.get("type")=="volume" for y in x.get("volumes",[]))
    if name!="nginx": assert not x.get("ports")
e=s["php"]["environment"]
assert e["COS_ORGANIZATION_ID"]=="federation-staging"
assert e["DATABASE_URL"].startswith("mysql://fed_staging:") and "@mysql:3306/fed_staging?" in e["DATABASE_URL"]
assert e["REDIS_URL"]=="redis://redis:6379"
assert e["COS_AGENT_LLM_MODE"]=="fixture"
for k in ("COS_SHOPIFY_WRITEBACK_ENABLED","COS_SHOPIFY_PUBLICATION_ENABLED","COS_MARKETING_META_ACTIVATION_ENABLED","COS_OPENCODE_ENABLED"):
    assert str(e[k])=="0"
assert e["COS_WORKFLOW_ACTION_WORKER_ORGANIZATION"]=="" 
p=s["nginx"]["ports"]; assert len(p)==1 and p[0]["host_ip"]=="127.0.0.1" and int(p[0]["published"])==18081
'
started=0
cleanup() {
  local result=$?
  if (( result != 0 && started == 1 )); then
    echo 'Stopping only isolated staging after failure; no volume deletion'
    mapfile -t ids < <("${D[@]}" ps -q --filter label=com.docker.compose.project=cos-federation-staging)
    if (( ${#ids[@]} > 0 )); then "${D[@]}" stop "${ids[@]}" || true; fi
  fi
}
trap cleanup EXIT
capacity 752
started=1
"${C[@]}" up -d --wait --wait-timeout 150 --no-build mysql redis mercure
capacity 256
timeout 180 "${C[@]}" run --rm --no-deps php php bin/console cos:schema:migrate
capacity 256
timeout 180 "${C[@]}" run --rm --no-deps php php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
capacity 256
"${C[@]}" up -d --wait --wait-timeout 150 --no-build php nginx
capacity 256
curl -fsS --max-time 15 http://127.0.0.1:18081/health
html="$(curl -fsS --max-time 20 http://127.0.0.1:18081/auth/login)"
grep -q 'data-cos-public="auth-login"' <<< "$html"
python3 deploy/staging/browser-asset-urls.py --self-test
asset_urls="$(python3 deploy/staging/browser-asset-urls.py <<<"$html")"
mapfile -t assets <<<"$asset_urls"
test "${#assets[@]}" -gt 0
css=0; js=0
for asset in "${assets[@]}"; do
  mime="$(curl -fsS --max-time 10 -o /dev/null -w '%{content_type}' "http://127.0.0.1:18081$asset")"
  case "${asset%%\?*}" in
    *.css) [[ "$mime" == text/css* ]]; css=$((css+1));;
    *.js) [[ "$mime" == *javascript* ]]; js=$((js+1));;
  esac
done
(( css > 0 && js > 0 ))
capacity 256
"${C[@]}" ps
echo "STAGING_BOOT_OK source=$source_sha checkout=$checkout_sha tree=$tree_sha"
echo "S0 technical evidence only; independent witness, tenant fixtures and S1-S5 pending; no external worker"
