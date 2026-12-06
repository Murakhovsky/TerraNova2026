#!/usr/bin/env python3
"""Negative and positive CI admission cases, no external resources."""
import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location("ci_plan", ROOT / "bin/ci/plan.py")
ci = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ci)


class PlanTests(unittest.TestCase):
    def pr(self, paths, draft=True, **kwargs):
        return ci.plan(paths, event="pull_request", draft=draft, **kwargs)

    def test_docs_only(self):
        for draft in True, False:
            p = self.pr(["docs/04-implementation/example.md"], draft=draft)
            self.assertEqual(p["mode"], "documentation")
            self.assertEqual([k for k, v in p["packs"].items() if v], ["ci", "documentation"])
            self.assertFalse(p["deploy"])

    def test_ui_and_ready(self):
        paths = ["symfony/assets/styles/workspace-visual.css"]
        self.assertEqual(self.pr(paths)["mode"], "ui")
        self.assertEqual(self.pr(paths, draft=False)["mode"], "full")
        self.assertFalse(self.pr(paths)["merge_evidence"])

    def test_business_transitive_cluster(self):
        p = self.pr(["app/Domains/ProductManagement/Application/Price.php"])
        self.assertEqual(p["mode"], "business")
        self.assertTrue(p["packs"]["federation-mysql"])
        self.assertTrue({"Sales", "Finance", "Marketing", "Growth"} <= set(p["affected_domains"]))
        self.assertFalse(p["packs"]["runtime"])

    def test_domain_and_ui_with_owned_unit_test(self):
        paths = ["app/Domains/Sales/A.php", "tests/unit/sales_new.php",
                 "symfony/templates/experience/sales/workspace.html.twig"]
        p = self.pr(paths)
        self.assertEqual(p["mode"], "business-ui")
        self.assertTrue(p["packs"]["runtime"] and p["packs"]["federation-mysql"])
        self.assertEqual(self.pr(paths, draft=False)["mode"], "full")

    def test_capital(self):
        p = self.pr(["app/Domains/CapitalMarkets/Market.php"])
        self.assertEqual(p["mode"], "capital")
        for key in ("l2", "runtime", "capital-markets-unit"):
            self.assertTrue(p["packs"][key])

    def test_fail_closed_shared_unknown_or_mixed(self):
        for paths in (None, [], ["app/Kernel/Workflow.php"], ["symfony/config/routes.yaml"],
                      ["symfony/composer.lock"], ["tests/unit/new.php"],
                      [".github/workflows/runtime.yml"], ["docs/.vitepress/check.mjs"],
                      ["app/Domains/Unknown/Test.php"], ["unknown"],
                      ["app/Domains/Sales/A.php", "app/Domains/CapitalMarkets/B.php"],
                      ["app/Domains/CapitalMarkets/A.php", "symfony/assets/app.js"]):
            with self.subTest(paths=paths):
                p = self.pr(paths)
                self.assertTrue(p["full"])
                self.assertTrue(all(p["packs"].values()))
        self.assertEqual(self.pr(["docs/a.md"], legacy_staging=True)["mode"], "full")

    def test_deploy(self):
        for paths in (["docs/a.md"], ["tests/unit/test.php"], ["bin/ci/plan.py"],
                      [".github/workflows/runtime.yml"], None):
            self.assertFalse(ci.plan(paths, event="push", main=True)["deploy"])
        p = ci.plan(["symfony/assets/styles/app.css"], event="push", main=True)
        self.assertTrue(p["full"] and p["deploy"])
        self.assertFalse(ci.plan(["app/A.php"], event="push", main=False)["deploy"])
        self.assertFalse(ci.plan(None, event="workflow_dispatch", main=True)["deploy"])
        self.assertTrue(ci.plan(None, event="workflow_dispatch", main=True, deploy_requested=True)["deploy"])
        self.assertFalse(self.pr(["app/A.php"], main=True, deploy_requested=True)["deploy"])

    def test_gate_negative(self):
        p = self.pr(["app/Kernel/A.php"], draft=False)
        outcomes = {k: {"result": "success"} for k in ("scope", *ci.PACKS)}
        ci.verify_gate(p, outcomes)
        with self.assertRaises(ValueError):
            ci.verify_gate({**p, "packs": {}}, outcomes)
        with self.assertRaises(ValueError):
            ci.verify_gate({**p, "packs": {**p["packs"], "ci": False}}, outcomes)
        for key in ("scope", *ci.PACKS):
            for result in ("failure", "cancelled", "skipped", None):
                bad = {**outcomes, key: {"result": result}}
                with self.assertRaises(ValueError):
                    ci.verify_gate(p, bad)
        draft = self.pr(["symfony/assets/app.js"])
        with self.assertRaisesRegex(ValueError, "full regression"):
            ci.verify_gate(draft, outcomes)

    def test_docs_gate(self):
        p = self.pr(["docs/a.md"], draft=False)
        results = {k: {"result": "success" if k in ("ci", "documentation") else "skipped"} for k in ci.PACKS}
        ci.verify_gate(p, {"scope": {"result": "success"}, **results})
        with self.assertRaises(ValueError):
            ci.verify_gate(p, {"scope": {"result": "success"}, **results, "documentation": {"result": "skipped"}})

    def test_git_rename_and_deleted_paths(self):
        with tempfile.TemporaryDirectory() as tmp:
            import os
            old = Path.cwd()
            try:
                os.chdir(tmp)
                def git(*args):
                    return subprocess.check_output(["git", *args], stderr=subprocess.DEVNULL, text=True).strip()
                git("init")
                git("config", "user.name", "CI")
                git("config", "user.email", "ci@example.test")
                Path("app").mkdir()
                Path("app/old.php").write_text("old")
                git("add", ".")
                git("commit", "-m", "before")
                base = git("rev-parse", "HEAD")
                Path("docs").mkdir()
                Path("app/old.php").rename("docs/new.md")
                git("add", "-A")
                git("commit", "-m", "after")
                head = git("rev-parse", "HEAD")
                self.assertEqual(set(ci.diff(base, head)), {"app/old.php", "docs/new.md"})
                self.assertEqual(self.pr(ci.diff(base, head))["mode"], "full")
                self.assertIsNone(ci.diff("0"*40, head))
                self.assertIsNone(ci.diff(base, base))
            finally:
                os.chdir(old)


if __name__ == "__main__":
    unittest.main(verbosity=2)
