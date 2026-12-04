#!/usr/bin/env python3
"""Run every default-profile Infection mutant through real PHP source files.

The generator's score is ignored. Every worker owns its own checkout and
Composer autoload paths, so spawned PHP children load the same mutant as Pest.
Only actual JUnit test failures/errors count as kills.
"""
import argparse
import collections
import concurrent.futures
import hashlib
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import tempfile
import threading
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / ".mutation"
PHP = os.environ.get("PHP_BINARY", "php")
ENV = dict(os.environ, XDEBUG_MODE="off")
ENV.pop("COMPONENTA_FILE_HASHER_COVERAGE_DIR", None)
WORKER = threading.local()


def manifest():
    result = {}
    for prefix, root in (("src", ROOT / "src"), ("tests", ROOT / "tests")):
        if not root.is_dir():
            raise SystemExit(f"Missing dependency or source: {root}")
        for path in sorted(root.rglob("*.php")):
            key = prefix + "/" + path.relative_to(root).as_posix()
            result[key] = hashlib.sha256(path.read_text(encoding="utf-8").encode("utf-8")).hexdigest()
    result["phpunit.xml.dist"] = hashlib.sha256((ROOT / "phpunit.xml.dist").read_text().encode()).hexdigest()
    return result


def create_workspace(base):
    work = Path(tempfile.mkdtemp(prefix="worker-", dir=base))
    for directory in ("src", "tests", "vendor"):
        shutil.copytree(ROOT / directory, work / directory)
    for name in ("composer.json", "phpunit.xml.dist"):
        shutil.copy2(ROOT / name, work / name)
    # Keep temporary fixtures outside the project root. The open_basedir
    # contracts deliberately permit the repository but forbid a sibling
    # of their fixture directory.
    (work.parent / (work.name + "-tmp")).mkdir()
    return work


def run_contracts(work):
    report = work / "junit.xml"
    report.unlink(missing_ok=True)
    scratch = work.parent / (work.name + "-tmp")
    env = dict(ENV, TMPDIR=str(scratch), TMP=str(scratch), TEMP=str(scratch))
    windows = os.name == "nt"
    options = ({"creationflags": subprocess.CREATE_NEW_PROCESS_GROUP} if windows
               else {"start_new_session": True})
    with (work / "test-output.log").open("w+b") as output:
        with subprocess.Popen(
            [PHP, "vendor/bin/pest", "--configuration", "phpunit.xml.dist", "--colors=never", "--no-coverage",
             "--stop-on-failure", "--fail-on-empty-test-suite", "--log-junit", str(report)],
            cwd=work, env=env, stdout=output, stderr=subprocess.STDOUT, **options,
        ) as process:
            try:
                code = process.wait(timeout=60 if windows else 30)
            except subprocess.TimeoutExpired:
                if windows:
                    terminated = subprocess.run(
                        ["taskkill", "/PID", str(process.pid), "/T", "/F"],
                        stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=10,
                    )
                    if terminated.returncode != 0 and process.poll() is None:
                        process.kill()
                        process.wait(timeout=5)
                        raise RuntimeError("Cannot terminate mutated Windows process tree.")
                else:
                    try:
                        os.killpg(process.pid, signal.SIGKILL)
                    except ProcessLookupError:
                        pass
                process.wait(timeout=5)
                code = None
        output.seek(0)
        diagnostic = output.read().decode("utf-8", errors="replace")[-5000:]

    if code is None:
        return "timeout", 0, 0, diagnostic
    try:
        cases = list(ET.parse(report).iter("testcase"))
    except (OSError, ET.ParseError):
        return "execution-error", 0, 0, diagnostic
    if not cases:
        return "execution-error", 0, 0, diagnostic
    failures = sum(any(c.find(tag) is not None for tag in ("failure", "error")) for c in cases)
    skipped = sum(c.find("skipped") is not None for c in cases)
    if code != 0 and failures:
        return "killed", len(cases), skipped, diagnostic
    if code == 0 and not failures:
        return "survived", len(cases), skipped, diagnostic
    return "execution-error", len(cases), skipped, diagnostic


def baseline(base):
    work = create_workspace(base)
    status, count, skipped, output = run_contracts(work)
    if status != "survived" or count <= skipped:
        raise SystemExit("Unmodified isolated suite failed:\n" + output)
    print(f"Isolated baseline: {count - skipped}/{count} passed, {skipped} skipped.", flush=True)
    return count, skipped


def generated_records():
    document = json.loads((OUT / "generated.json").read_text(encoding="utf-8"))
    stats = document["stats"]
    records = document["escaped"] + document["uncovered"]
    if len(records) != stats["totalMutantsCount"] or not records:
        raise SystemExit(f"Incomplete mutation generation: {len(records)}, stats={stats}")
    if len({r["id"] for r in records}) != len(records):
        raise SystemExit("Duplicate mutation identifiers.")
    return records


def evaluate(record, expected, base, paths=None):
    info = record["mutator"]
    relative = (Path(info["originalFilePath"]).resolve().relative_to(ROOT) if paths is None
                else Path(paths[record["id"]]))
    if relative.is_absolute() or ".." in relative.parts or relative.parts[0] != "src":
        raise ValueError(f"Invalid source path: {relative}")
    original = (ROOT / relative).read_bytes()
    mutated = info["mutatedSourceCode"]
    if not mutated.startswith("<?php") or original.decode("utf-8").strip() == mutated.strip():
        raise ValueError(f"Invalid or unchanged mutation: {record['id']} ({relative})")
    result = dict(id=record["id"], mutator=info["mutatorName"], file=relative.as_posix(),
                  line=info["originalStartLine"], diff=record["diff"])
    if not hasattr(WORKER, "directory"):
        WORKER.directory = create_workspace(base)
    work = WORKER.directory
    target = work / relative
    if target.read_bytes() != original:
        raise RuntimeError(f"Previous mutation leaked into workspace: {relative}")
    target.write_text(mutated, encoding="utf-8", newline="\n")
    try:
        lint = subprocess.run([PHP, "-l", str(target)], env=ENV, capture_output=True, text=True)
        if lint.returncode:
            return dict(result, status="invalid", output=lint.stdout + lint.stderr)
        status, count, skipped, output = run_contracts(work)
        # A missing or silently skipped contract cannot be considered success.
        if status == "survived" and (count, skipped) != expected:
            status = "execution-error"
        return dict(result, status=status, tests=count, skipped=skipped, output=output)
    finally:
        target.write_bytes(original)


def evaluate_batch(records, paths=None):
    counts = collections.Counter()
    results = []
    with tempfile.TemporaryDirectory(prefix="file-hasher-mut-") as directory:
        base = Path(directory)
        expected = baseline(base)
        workers = min(4, os.cpu_count() or 1)
        print(f"Evaluating {len(records)} mutants using {workers} independent workspaces.", flush=True)
        with concurrent.futures.ThreadPoolExecutor(max_workers=workers) as pool:
            for index, result in enumerate(pool.map(lambda r: evaluate(r, expected, base, paths), records), 1):
                results.append(result)
                counts[result["status"]] += 1
                if result["status"] != "killed":
                    print(f"{result['status']}: {result['file']}:{result['line']} {result['mutator']}\n{result['diff']}", flush=True)
                if index % 25 == 0:
                    print(f"Evaluated {index}/{len(records)}: {dict(counts)}", flush=True)
    return results, counts, expected


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--recheck", action="store_true")
    args = parser.parse_args()
    OUT.mkdir(exist_ok=True)
    if args.recheck:
        linux = json.loads((OUT / "results.json").read_text(encoding="utf-8"))
        records = generated_records()
        if linux["manifest"] != manifest():
            raise SystemExit("Source or contracts differ from the Linux run.")
        by_id = {r["id"]: r for r in linux["results"]}
        if len(by_id) != len(linux["results"]) or set(by_id) != {r["id"] for r in records}:
            raise SystemExit("Incomplete or duplicate Linux mutation results.")
        pending = [r for r in records if by_id[r["id"]]["status"] != "killed"]
        results, counts, expected = evaluate_batch(pending, {i: r["file"] for i, r in by_id.items()})
        total = len(records)
        linux_killed = sum(r["status"] == "killed" for r in by_id.values())
        combined = linux_killed + counts["killed"]
        summary = dict(total=total, linuxKilled=linux_killed, windowsRechecked=len(pending),
                       windowsCounts=dict(counts), windowsAdditionalKilled=counts["killed"],
                       combinedKilled=combined, strictScore=100 * combined / total,
                       windowsTests=expected)
        (OUT / "combined.json").write_text(json.dumps({"summary": summary, "windows": results}, indent=2))
        print("CROSS-PLATFORM MUTATION SUMMARY " + json.dumps(summary, sort_keys=True), flush=True)
        if 100 * combined < 90 * total:
            raise SystemExit("Strict cross-platform mutation score below 90%.")
        return

    (OUT / "generated.json").unlink(missing_ok=True)
    subprocess.run([PHP, "vendor/bin/infection", "--dry-run", "--with-uncovered",
                    "--log-verbosity=all", "--no-progress", "--threads=4"],
                   cwd=ROOT, check=True)
    records = generated_records()
    results, counts, expected = evaluate_batch(records)
    summary = dict(total=len(records), counts=dict(counts),
                   strictScore=100 * counts["killed"] / len(records), linuxTests=expected)
    (OUT / "results.json").write_text(json.dumps({
        "summary": summary, "manifest": manifest(), "results": results,
    }, indent=2), encoding="utf-8")
    print("MUTATION SUMMARY " + json.dumps(summary, sort_keys=True), flush=True)


if __name__ == "__main__":
    main()
