#!/usr/bin/env python3
"""Compile in_absentia.dme (normal + IA_SMOKE_TEST) and run the offline DreamDaemon probe suite.

Usage:
    py -3 tools/run_smoke.py --byond-bin "C:\\Program Files (x86)\\BYOND\\bin"
"""
import argparse
import os
import re
import shutil
import subprocess
import tempfile
from pathlib import Path


def compiled_clean(text: str, code: int) -> bool:
    return code == 0 and re.search(r"\b0 errors?, 0 warnings?", text) is not None


def run_compile(work: Path, compiler: Path, dme_name: str, label: str) -> None:
    proc = subprocess.run(
        [str(compiler), "-max_errors", "0", dme_name],
        cwd=work,
        capture_output=True,
        text=True,
        timeout=300,
    )
    out = proc.stdout + proc.stderr
    print(out, flush=True)
    if not compiled_clean(out, proc.returncode):
        raise SystemExit(f"{label} failed (rc={proc.returncode})")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--byond-bin", required=True, type=Path)
    args = parser.parse_args()

    repo_root = Path(__file__).resolve().parents[1]
    compiler = args.byond_bin / ("dm.exe" if os.name == "nt" else "DreamMaker")
    daemon = args.byond_bin / ("dd.exe" if os.name == "nt" else "DreamDaemon")

    if not compiler.exists():
        raise SystemExit(f"DreamMaker not found at {compiler}")
    if not daemon.exists():
        raise SystemExit(f"DreamDaemon not found at {daemon}")

    # 1. Verify production in_absentia.dme compiles with 0 errors, 0 warnings in repo root.
    run_compile(repo_root, compiler, "in_absentia.dme", "in_absentia.dme")

    # 2. Build and run IA_SMOKE_TEST in an isolated temp directory with copies/junctions of data, core, code, icons.
    with tempfile.TemporaryDirectory(prefix="ia-smoke-") as tmp:
        work = Path(tmp)
        for folder in ("core", "code", "data", "icons"):
            src = repo_root / folder
            if src.exists():
                shutil.copytree(
                    src,
                    work / folder,
                    ignore=shutil.ignore_patterns(".git", "*.dmb", "*.rsc", "node_modules", "vendor"),
                )
        dme_text = (repo_root / "in_absentia.dme").read_text(encoding="utf-8")
        (work / "in_absentia_smoke.dme").write_text(
            "#define IA_SMOKE_TEST 1\n" + dme_text,
            encoding="utf-8",
        )
        run_compile(work, compiler, "in_absentia_smoke.dme", "in_absentia_smoke.dme")

        cmd = [str(daemon), "in_absentia_smoke.dmb", "-trusted", "-log", "runtime.log"]
        if os.name == "nt":
            cmd += ["-invisible", "-close"]
        subprocess.run(cmd, cwd=work, capture_output=True, text=True, timeout=120)

        result_file = work / "ia_smoke_result.txt"
        result = result_file.read_text(encoding="utf-8").strip() if result_file.exists() else "FAIL: no result file"
        print(f"IA Smoke Suite: {result}", flush=True)
        if not result.startswith("PASS"):
            runtime_log = work / "runtime.log"
            if runtime_log.exists():
                print(runtime_log.read_text(encoding="utf-8", errors="replace"), flush=True)
            return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
