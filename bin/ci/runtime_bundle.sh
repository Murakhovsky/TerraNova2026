#!/usr/bin/env bash
# Save/load and publish the *same* image IDs exercised by main's Runtime.
# Publication is never available to a PR and never builds a second image.
set -Eeuo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]]
[[ "${GITHUB_SHA:-}" =~ ^[0-9a-f]{40}$ && "$(git rev-parse HEAD)" == "$GITHUB_SHA" ]]
[[ "${GITHUB_REF:-}" == refs/heads/main ]]
mode="${1:?pack, unpack or publish}"; dir="${2:?bundle directory}"
php=cos-symfony-php:local
nginx=cos-nginx:latest
registry=ghcr.io/murakhovsky/terranova2026
record() {
  printf 'source_sha=%s\ntree_sha=%s\n' "$GITHUB_SHA" "$(git rev-parse HEAD^{tree})"
  for image in "$php" "$nginx"; do
    [[ "$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$image")" == "$GITHUB_SHA" ]]
    printf '%s=%s\n' "$image" "$(docker image inspect --format '{{.Id}}' "$image")"
  done
}
verify_checksum() {
  test -s "$dir/images.tar.gz" && test -s "$dir/revision.txt"
  (cd "$dir"; sha256sum images.tar.gz revision.txt | cmp -s SHA256SUMS -; sha256sum --strict --check SHA256SUMS)
}
verify_record() {
  diff -u "$dir/revision.txt" <(record)
}
case "$mode" in
  pack)
    mkdir -p "$dir"
    record > "$dir/revision.txt"
    docker save "$php" "$nginx" | gzip -1 > "$dir/images.tar.gz"
    (cd "$dir"; sha256sum images.tar.gz revision.txt > SHA256SUMS)
    ;;
  unpack)
    verify_checksum
    gzip -dc "$dir/images.tar.gz" | docker load
    verify_record
    ;;
  publish)
    verify_checksum
    verify_record
    for pair in "php=$php" "nginx=$nginx"; do
      component="${pair%%=*}"; image="${pair#*=}"
      target="$registry-$component:$GITHUB_SHA"
      docker tag "$image" "$target"
      [[ "$(docker image inspect --format '{{.Id}}' "$target")" == "$(docker image inspect --format '{{.Id}}' "$image")" ]]
      docker push "$target"
    done
    ;;
  *) exit 64 ;;
esac
