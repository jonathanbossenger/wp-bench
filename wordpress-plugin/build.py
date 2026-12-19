#!/usr/bin/env python3
"""Generate the Studio plugin's bundled data and installable packages.

    python wordpress-plugin/build.py

Needs the harness installed (``pip install -e ./python``), because tests are
loaded and selected with the same code that ``wp-bench run`` uses. Writes:

- ``wordpress-plugin/data/``: tests, selections, and verifier sources, so a
  checkout can be symlinked into a site for development
- ``dist/wp-bench.zip``: the installable plugin
- ``dist/wp-bench-studio.zip``: a Studio blueprint bundle with that plugin
"""
from __future__ import annotations

import json
import subprocess
import zipfile
from dataclasses import asdict
from pathlib import Path
from typing import Any

from wp_bench.config import DatasetConfig, RunConfig
from wp_bench.datasets import load_tests
from wp_bench.selection import select_tests, selected_test_ids

PLUGIN = Path(__file__).resolve().parent
REPO = PLUGIN.parent
SUITE = "wp-core-v1"
LIMITS = (10, 25, 50)
RUNTIME_FILES = (
    "prepare-playground.php",
    "verify-playground.php",
    "disable-update-checks.php",
    "src/class-artifact-installer.php",
    "src/class-preservation.php",
    "src/class-sandbox.php",
    "src/class-static-analysis.php",
    "src/class-verifier.php",
)
#: Only what the plugin reads; everything else in the dataset stays out.
TEST_FIELDS = (
    "id", "category", "prompt", "requirements", "test_function", "static_checks",
    "runtime_checks", "artifact_kind", "reference_solution", "reference_files", "metadata",
)


def build_data() -> dict[str, Any]:
    """The contents of each generated data file, by file name."""
    tests = load_tests(DatasetConfig(source="local", name=SUITE))
    unsupported = json.loads((PLUGIN / "unsupported-tests.json").read_text())
    unknown = set(unsupported) - {test.id for test in tests}
    if unknown:
        raise SystemExit(f"unsupported-tests.json lists unknown tests: {sorted(unknown)}")

    seed = RunConfig().seed
    selections = {
        str(limit): selected_test_ids(select_tests(tests, limit=limit, test_ids=[], seed=seed))
        for limit in LIMITS
    }
    selections["all"] = selected_test_ids(tests)
    commit = subprocess.run(
        ["git", "rev-parse", "HEAD"], cwd=REPO, capture_output=True, text=True, check=False
    ).stdout.strip()
    return {
        "tests.json": {
            test.id: {field: asdict(test)[field] for field in TEST_FIELDS}
            for test in tests
            if test.id not in unsupported
        },
        "selections.json": {
            size: [test_id for test_id in ids if test_id not in unsupported]
            for size, ids in selections.items()
        },
        "runtime.json": {name: (REPO / "runtime" / name).read_text() for name in RUNTIME_FILES},
        "build.json": {
            "source": "bundled",
            "name": SUITE,
            "revision": commit or None,
            "seed": seed,
            "unsupported_tests": sorted(unsupported),
        },
    }


def main() -> None:
    data_dir = PLUGIN / "data"
    data_dir.mkdir(exist_ok=True)
    for name, contents in build_data().items():
        (data_dir / name).write_text(json.dumps(contents, ensure_ascii=False))

    dist = REPO / "dist"
    dist.mkdir(exist_ok=True)
    package = dist / "wp-bench.zip"
    with zipfile.ZipFile(package, "w", zipfile.ZIP_DEFLATED) as archive:
        for path in [
            PLUGIN / "wp-bench.php",
            *sorted(p for d in ("src", "assets", "data") for p in (PLUGIN / d).iterdir()),
        ]:
            archive.write(path, Path("wp-bench") / path.relative_to(PLUGIN))
        archive.write(REPO / "LICENSE.md", "wp-bench/LICENSE.md")

    bundle = dist / "wp-bench-studio.zip"
    with zipfile.ZipFile(bundle, "w", zipfile.ZIP_DEFLATED) as archive:
        archive.write(PLUGIN / "blueprint.json", "blueprint.json")
        archive.write(package, "wp-bench.zip")
    print(f"Built {package.relative_to(REPO)} and {bundle.relative_to(REPO)}")


if __name__ == "__main__":
    main()
