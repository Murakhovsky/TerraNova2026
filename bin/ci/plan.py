#!/usr/bin/env python3
"""Plan COS CI from the actual checked-out tree, not GitHub's truncated path list.

Only draft PRs may use targeted engineering lanes. A ready non-documentation
PR, main runtime change, unknown path/baseline or explicit dispatch is full.
No plan is release acceptance. Never grant deployment from PR or test-only work.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
from pathlib import Path

SHA = re.compile(r"^[0-9a-f]{40}$")
# Conservative connected clusters: business Domains share governed Sales,
# Product, Finance, Marketing, Growth, Property and Diagnostic receipts.
BUSINESS = frozenset({"Sales", "ProductManagement", "Finance", "Marketing",
                      "Growth", "Property", "Diagnostic", "Documents",
                      "RealEstate", "Spatial", "Service"})
KNOWN = BUSINESS | {"CapitalMarkets"}
PACKS = ("ci", "frontend", "documentation", "federation-mysql",
         "capital-markets-unit", "runtime", "l2")
PROD_PREFIX = ("app/", "symfony/", "resources/", "docker/", "deploy/",
               "frontend/", "public/", "bin/")
PROD_ROOT = {"docker-compose.yml", "composer.json", "composer.lock",
             "package.json", "package-lock.json", "vite.config.js", ".dockerignore"}


def doc(path: str) -> bool:
    # Do not treat generators, config, architecture patches or app-owned
    # Markdown contracts as documentation-only.
    return (path.startswith("docs/") and not path.startswith("docs/.")
            and path.endswith(".md"))


def ui(path: str) -> bool:
    if path.startswith(("symfony/assets/", "symfony/templates/",
                        "symfony/translations/", "frontend/")):
        return True
    match = re.match(r"^symfony/src/Web/([^/]+)/.+$", path)
    return bool(match and match[1] in KNOWN)


def domain(path: str) -> str | None:
    match = re.match(r"^app/Domains/([^/]+)/.+$", path)
    if match and match[1] in KNOWN:
        return match[1]
    # Flat unit/architecture tests are discovered by CI Fast; only known
    # owner prefixes are targeted. New integration/browser/fixture files
    # and unowned tests deliberately fall back to full regression.
    prefixes = {"product_management_": "ProductManagement",
                "capital_markets_": "CapitalMarkets",
                "sales_": "Sales", "marketing_": "Marketing", "finance_": "Finance",
                "growth_": "Growth", "property_": "Property", "diagnostic_": "Diagnostic",
                "documents_": "Documents", "spatial_": "Spatial", "service_": "Service"}
    match = re.match(r"^tests/(?:unit|architecture)/([^/]+)\.php$", path)
    if match:
        for prefix, owner in prefixes.items():
            if match[1].startswith(prefix):
                return owner
    return None


def production(path: str) -> bool:
    if path.startswith(("bin/ci/", "symfony/tests/", "tests/")) or path == "bin/verify":
        return False
    return path.startswith(PROD_PREFIX) or path in PROD_ROOT


def plan(paths: list[str] | None, *, event: str, draft: bool = False,
         main: bool = False, deploy_requested: bool = False,
         legacy_staging: bool = False) -> dict:
    selected = {p: False for p in PACKS}
    known = paths is not None and len(paths) > 0
    paths = paths or []
    changed = sorted({d for p in paths if (d := domain(p))})
    docs_only = known and all(doc(p) for p in paths)
    scoped = event == "pull_request" and draft and not legacy_staging
    mode = "full"
    if docs_only and event in ("pull_request", "push") and not legacy_staging:
        mode = "documentation"
        selected["documentation"] = selected["ci"] = True
    elif scoped and known and all(doc(p) or ui(p) for p in paths):
        mode = "ui"
        for p in ("ci", "frontend", "documentation", "runtime"):
            selected[p] = True
    elif scoped and known and changed and all(doc(p) or domain(p) or ui(p) for p in paths):
        if set(changed) <= BUSINESS:
            mode = "business-ui" if any(ui(p) for p in paths) else "business"
            for p in ("ci", "documentation", "federation-mysql"):
                selected[p] = True
            if mode == "business-ui":
                selected["frontend"] = selected["runtime"] = True
        elif set(changed) == {"CapitalMarkets"} and not any(ui(p) for p in paths):
            mode = "capital"
            for p in ("ci", "frontend", "documentation", "capital-markets-unit", "runtime", "l2"):
                selected[p] = True
    if mode == "full":
        selected = dict.fromkeys(PACKS, True)
    # An unknown diff never permits an automatic deployment, but still requires
    # all engineering tests; the operator may explicitly dispatch deployment.
    deploy = main and mode == "full" and (
        (event == "push" and known and any(production(p) for p in paths))
        or (event == "workflow_dispatch" and deploy_requested)
    )
    affected = sorted(BUSINESS if mode in ("business", "business-ui") else
                      {"CapitalMarkets"} if mode == "capital" else
                      KNOWN if mode == "full" else set(changed))
    return {"mode": mode, "full": mode == "full", "deploy": deploy,
            "baseline_known": known, "changed_paths": len(paths),
            "changed_domains": changed, "affected_domains": affected,
            "packs": selected, "merge_evidence": mode in ("full", "documentation")}


def diff(base: str, head: str) -> list[str] | None:
    if not SHA.fullmatch(base) or not SHA.fullmatch(head) or base == "0" * 40:
        return None
    try:
        actual = subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip()
        if actual != head:
            return None
        # Compare the base to the actual PR merge checkout. Includes deleted and
        # renamed-from paths. No rename heuristics and no 300-file API limit.
        if subprocess.run(["git", "cat-file", "-e", base+"^{commit}"],
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode != 0:
            subprocess.run(["git", "fetch", "--no-tags", "--depth=1", "origin", base],
                           check=True, timeout=60)
        raw = subprocess.check_output(["git", "diff", "--no-renames", "--name-only",
                                       "-z", base, head, "--"])
        return [os.fsdecode(p) for p in raw.split(b"\0") if p]
    except (OSError, subprocess.CalledProcessError, subprocess.TimeoutExpired):
        return None


def verify_gate(result: dict, outcomes: dict) -> None:
    if outcomes.get("scope", {}).get("result") != "success":
        raise ValueError("scope did not succeed")
    if set(result.get("packs", {})) != set(PACKS) or any(
            type(value) is not bool for value in result["packs"].values()):
        raise ValueError("invalid CI pack inventory")
    if result.get("mode") == "full" and not all(result["packs"].values()):
        raise ValueError("incomplete full CI plan")
    if result.get("mode") == "documentation" and {
            key for key, value in result["packs"].items() if value} != {"ci", "documentation"}:
        raise ValueError("incomplete documentation CI plan")
    for name, expected in result["packs"].items():
        actual = outcomes.get(name, {}).get("result")
        if expected and actual != "success":
            raise ValueError(f"required pack {name}: {actual}")
        if not expected and actual not in ("success", "skipped"):
            raise ValueError(f"unexpected failed or missing pack {name}: {actual}")
    if result.get("mode") not in ("full", "documentation") or not result["merge_evidence"]:
        raise ValueError("draft scoped checks passed; full regression is required on ready-for-review")


def main() -> None:
    parser = argparse.ArgumentParser()
    sub = parser.add_subparsers(dest="command", required=True)
    sub.add_parser("plan")
    sub.add_parser("gate")
    args = parser.parse_args()
    if args.command == "gate":
        needs = json.loads(os.environ["CI_NEEDS"])
        result = json.loads(needs["scope"]["outputs"]["plan"])
        if result.get("checkout_sha") != os.environ["GITHUB_SHA"]:
            raise ValueError("scope checkout SHA mismatch")
        verify_gate(result, needs)
        print("COS merge gate: required packs PASS at the exact checkout; not release approval.")
        return
    event = os.environ["GITHUB_EVENT_NAME"]
    payload = json.loads(Path(os.environ["GITHUB_EVENT_PATH"]).read_text())
    pr = payload.get("pull_request") or {}
    head = os.environ["GITHUB_SHA"]
    paths = diff(pr.get("base", {}).get("sha", "") if event == "pull_request"
                 else payload.get("before", ""), head)
    result = plan(paths, event=event, draft=pr.get("draft") is True,
                  main=os.environ["GITHUB_REF"] == "refs/heads/main",
                  deploy_requested=os.environ.get("COS_DEPLOY_REQUESTED") == "true",
                  legacy_staging=pr.get("head", {}).get("ref") == "integration/cuw-wave2-unified-20261127")
    result["checkout_sha"] = head
    print(json.dumps(result, indent=2))
    out = {"plan": json.dumps(result, separators=(",", ":")),
           "mode": result["mode"],
           "full": str(result["full"]).lower(), "deploy": str(result["deploy"]).lower(),
           **{k.replace("-", "_"): str(v).lower() for k, v in result["packs"].items()}}
    with open(os.environ["GITHUB_OUTPUT"], "a") as output:
        output.writelines(f"{k}={v}\n" for k, v in out.items())
    if summary := os.environ.get("GITHUB_STEP_SUMMARY"):
        with open(summary, "a") as f:
            f.write("### COS CI scope\n\n")
            f.write(f"Mode: `{result['mode']}`, checkout: `{head}`\n\n")
            f.write(f"Required packs: {', '.join(k for k,v in result['packs'].items() if v)}\n\n")
            f.write(f"Affected Domains: {', '.join(result['affected_domains']) or 'none'}\n\n")
            f.write(f"Deployment eligible: {result['deploy']}\n")


if __name__ == "__main__":
    main()
