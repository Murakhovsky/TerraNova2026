#!/usr/bin/env python3
"""Exercise immutable CI handoff with a disposable workspace and mock Docker."""
from pathlib import Path
import os
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
FRONTEND = ROOT / "bin/ci/frontend_bundle.sh"
RUNTIME = ROOT / "bin/ci/runtime_bundle.sh"


class BundleTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name)
        self.git("init")
        self.git("config", "user.name", "Fixture")
        self.git("config", "user.email", "ci@example.test")
        (self.root / "readme").write_text("fixture")
        self.git("add", ".")
        self.git("commit", "-m", "fixture")
        self.sha = self.git("rev-parse", "HEAD")
        self.env = {**os.environ, "GITHUB_ACTIONS": "true",
                    "RUNNER_ENVIRONMENT": "github-hosted", "GITHUB_REF": "refs/heads/main",
                    "GITHUB_SHA": self.sha}

    def tearDown(self):
        self.tmp.cleanup()

    def git(self, *args):
        return subprocess.check_output(["git", *args], cwd=self.root,
                                       text=True, stderr=subprocess.DEVNULL).strip()

    def run_script(self, script, action, *, ok=True, env=None):
        result = subprocess.run(["bash", str(script), action, "bundle"], cwd=self.root,
                                env=env or self.env, text=True, capture_output=True)
        self.assertEqual(result.returncode == 0, ok, result.stdout + result.stderr)
        return result

    def test_frontend_exact_replacement(self):
        build = self.root / "public/build"
        (build / ".vite").mkdir(parents=True)
        (build / ".vite/manifest.json").write_text("manifest")
        (build / "three-decoders/draco").mkdir(parents=True)
        (build / "three-decoders/draco/draco_decoder.wasm").write_bytes(b"decoder")
        self.run_script(FRONTEND, "pack")
        (build / "stale").write_text("must disappear")
        self.run_script(FRONTEND, "unpack")
        self.assertFalse((build / "stale").exists())
        self.assertEqual((build / ".vite/manifest.json").read_text(), "manifest")
        (self.root / "bundle/build.tar.gz").write_bytes(b"tampered")
        self.run_script(FRONTEND, "unpack", ok=False)
        self.assertTrue((build / ".vite/manifest.json").exists())

    def test_frontend_host_fence(self):
        self.run_script(FRONTEND, "unpack", ok=False,
                        env={**self.env, "RUNNER_ENVIRONMENT": "self-hosted"})

    def mock_docker(self):
        bindir = self.root / "fakebin"
        bindir.mkdir()
        docker = bindir / "docker"
        docker.write_text("""#!/usr/bin/env bash
set -eu
case "$1" in
  image)
    if [[ "$4" == *revision* ]]; then
      echo "$GITHUB_SHA"
    elif [[ "$5" == *php* ]]; then
      echo "sha256:$(printf 'a%.0s' {1..64})"
    else
      echo "sha256:$(printf 'b%.0s' {1..64})"
    fi ;;
  save) printf 'mock-image-bytes' ;;
  load) cat > mock-loaded ;;
  tag) echo "$*" >> mock-tags ;;
  push) echo "$*" >> mock-pushes ;;
  *) exit 99 ;;
esac
""")
        docker.chmod(0o755)
        self.env["PATH"] = str(bindir) + ":" + self.env["PATH"]

    def test_runtime_bundle_exact_ids(self):
        self.mock_docker()
        self.run_script(RUNTIME, "pack")
        self.run_script(RUNTIME, "unpack")
        self.assertEqual((self.root / "mock-loaded").read_bytes(), b"mock-image-bytes")
        self.run_script(RUNTIME, "publish")
        pushes = (self.root / "mock-pushes").read_text().splitlines()
        self.assertEqual(len(pushes), 2)
        self.assertTrue(all(line.endswith(":" + self.sha) for line in pushes))
        self.run_script(RUNTIME, "publish", ok=False,
                        env={**self.env, "GITHUB_REF": "refs/pull/1/merge"})
        self.run_script(RUNTIME, "publish", ok=False,
                        env={**self.env, "GITHUB_SHA": "a"*40})
        (self.root / "bundle/images.tar.gz").write_bytes(b"tampered")
        self.run_script(RUNTIME, "publish", ok=False)
        self.assertEqual((self.root / "mock-pushes").read_text().splitlines(), pushes)


if __name__ == "__main__":
    unittest.main(verbosity=2)
