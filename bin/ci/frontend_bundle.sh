#!/usr/bin/env bash
# Transfer exactly one validated Vite output within the same Actions run.
set -Eeuo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]] || {
  echo 'CI bundles are restricted to disposable hosted runners' >&2; exit 2;
}
[[ "${GITHUB_SHA:-}" =~ ^[0-9a-f]{40}$ && "$(git rev-parse HEAD)" == "$GITHUB_SHA" ]]
mode="${1:?pack or unpack}"
dir="${2:?bundle directory}"
check_manifest() {
  test -s public/build/.vite/manifest.json
  test -s public/build/three-decoders/draco/draco_decoder.wasm
}
case "$mode" in
  pack)
    check_manifest
    mkdir -p "$dir"
    tar -C public -czf "$dir/build.tar.gz" build
    printf '%s\n' "$GITHUB_SHA" > "$dir/revision.txt"
    (cd "$dir"; sha256sum build.tar.gz revision.txt > SHA256SUMS)
    ;;
  unpack)
    test "$(cat "$dir/revision.txt")" = "$GITHUB_SHA"
    (cd "$dir"; sha256sum build.tar.gz revision.txt | cmp -s SHA256SUMS -; sha256sum --strict --check SHA256SUMS)
    # Match Vite's emptyOutDir behavior; never blend tracked/stale artifacts.
    rm -rf -- public/build
    tar -C public -xzf "$dir/build.tar.gz"
    check_manifest
    ;;
  *) exit 64 ;;
esac
