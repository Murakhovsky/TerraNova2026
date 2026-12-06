#!/usr/bin/env python3
"""Measure completed verification jobs in the unified run; never a release gate."""
import datetime as dt
import json
import os
from pathlib import Path
import subprocess

repo = os.environ["GITHUB_REPOSITORY"]
run = os.environ["GITHUB_RUN_ID"]
raw = subprocess.check_output(
    ["gh", "api", "--paginate", "--slurp",
     f"repos/{repo}/actions/runs/{run}/jobs?per_page=100"], text=True)
jobs = [j for page in json.loads(raw) for j in page["jobs"]]
def stamp(value):
    return dt.datetime.fromisoformat(value.replace("Z", "+00:00"))

timed = []
for job in jobs:
    if job["status"] != "completed" or job["conclusion"] == "skipped":
        continue
    if not (job.get("started_at") and job.get("completed_at")):
        continue
    start, end = stamp(job["started_at"]), stamp(job["completed_at"])
    timed.append({"job": job["name"], "conclusion": job["conclusion"],
                  "seconds": max(0, int((end - start).total_seconds())),
                  "started_at": job["started_at"], "completed_at": job["completed_at"]})
if not timed:
    raise RuntimeError("Completed verification job timestamps absent")
total = sum(j["seconds"] for j in timed)
wall = int((max(stamp(j["completed_at"]) for j in timed) -
            min(stamp(j["started_at"]) for j in timed)).total_seconds())
summary = {"run": run, "checkout_sha": os.environ["GITHUB_SHA"],
           "completed_jobs": timed, "job_seconds": total, "elapsed_seconds": wall,
           "baseline_pr_532_job_seconds": 1326, "baseline_pr_532_wall_seconds": 904,
           "note": "Completed verification jobs before merge-gate/CD; compare equivalent scopes."}
dest = Path(os.environ["RUNNER_TEMP"]) / "cos-ci-run-timings.json"
dest.write_text(json.dumps(summary, indent=2) + "\n")
with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as f:
    f.write(f"\n### COS verification timings\n\nCompleted jobs: {len(timed)}; "
            f"sum {total/60:.2f} min; elapsed {wall/60:.2f} min.\n"
            "Baseline PR #532: 22.1 runner-minutes and about 15 minutes elapsed. "
            "Compare only equivalent test scopes; CD not included.\n")
