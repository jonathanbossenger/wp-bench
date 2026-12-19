"""The Studio plugin reimplements prompts, parsing and scoring in PHP.

These tests run both implementations over the same inputs, so a change to one
side that is not mirrored in the other fails here.
"""
from __future__ import annotations

import json
import shutil
import subprocess
from dataclasses import asdict
from pathlib import Path
from typing import Any

import pytest

from wp_bench.artifacts import ArtifactError, parse_artifact
from wp_bench.config import DatasetConfig, HarnessConfig, ModelConfig
from wp_bench.core import BenchmarkRunner, _build_verification_spec
from wp_bench.datasets import ExecutionTest, load_tests
from wp_bench.scoring import ScoreAggregator

SCRIPT = Path(__file__).resolve().parents[2] / "wordpress-plugin" / "tests" / "parity.php"

pytestmark = pytest.mark.skipif(shutil.which("php") is None, reason="PHP is not installed")

PLUGIN_PHP = "<?php\n/* Plugin Name: Demo */"


def _files(files: Any) -> str:
    return json.dumps({"files": files})


ARTIFACTS: list[tuple[str, str]] = [
    ("php_snippet", completion)
    for completion in (
        "", "   ", "echo 1;", "```php\necho 1;\n```", "```\necho 1;```", "```php echo 1;```",
        "```", "``````", "Here you go:\n```php\necho 1;\n```", "\n\t```php\r\necho 'é';\r\n```\n\n",
        "<?php echo '```';", "```php\necho 1;\n```\nThat is all.", "```php\n\techo 1;",
    )
] + [
    ("wp_plugin_files", completion)
    for completion in (
        "", "not json", "[]", "{}", '{"files": []}', '{"files": {}}', '{"files": {"a.php": 1}}',
        _files({"demo.php": PLUGIN_PHP}),
        "```json\n" + _files({"demo.php": PLUGIN_PHP, "inc/a.php": "<?php"}) + "\n```",
        _files({"demo.php": "<?php // no header"}), _files({"inc/demo.php": PLUGIN_PHP}),
        _files({"demo.php": PLUGIN_PHP, "../evil.php": "x"}), _files({"/etc/demo.php": PLUGIN_PHP}),
        _files({"C:\\demo.php": PLUGIN_PHP}), _files({"demo.php": PLUGIN_PHP, "inc\\a.php": "x"}),
        _files({"demo.php": PLUGIN_PHP, "a b.php": "x"}), _files({" ": PLUGIN_PHP}),
        _files({"demo.php": PLUGIN_PHP, "1": "numeric name"}),
        _files({"demo.php": PLUGIN_PHP, **{f"f{i}.php": "x" for i in range(20)}}),
        _files({"demo.php": PLUGIN_PHP, "big.txt": "x" * (256 * 1024 + 1)}),
        _files({"demo.php": PLUGIN_PHP, **{f"b{i}.txt": "x" * (256 * 1024) for i in range(4)}}),
    )
]


def _raw(score: Any, *, weight: float = 2, static: float = 1.0, kind: str = "custom_assertion",
         **static_details: Any) -> dict[str, Any]:
    return {
        "runtime": {"score": score, "details": {"assertions": [{"type": kind}], "total_weight": weight}},
        "static": {"score": static, "details": static_details},
    }


RAW_RESULTS: list[dict[str, Any]] = [
    {}, {"success": False, "fatal_error": "Invalid JSON"}, {"runtime": None, "static": None},
    _raw(1.0), _raw(1), _raw(0.999), _raw(0.9989), _raw(0.3333), _raw(0.0), _raw(None), _raw("1"),
    _raw(1.0, static=0.5), _raw(1.0, weight=0),
    _raw(1.0, kind="execution_error"), _raw(0.5, kind="fatal_error"),
    _raw(1.0, static=0.0, failure_reason="Forbidden pattern found: x"),
    _raw(1.0, forbidden=[{"found": True, "severity": "error"}]),
    _raw(1.0, forbidden=[{"found": True, "severity": "warning"}]),
    _raw(1.0, forbidden=[{"found": False, "severity": "error"}]),
]
RUNTIME = {"assertions": [{"type": "custom_assertion"}]}
STATIC = {"required_patterns": [{"pattern": "x"}]}
CHECKS = [(STATIC, RUNTIME), ({}, RUNTIME), (STATIC, {}), ({}, {})]


def _test(static_checks: dict[str, Any], runtime_checks: dict[str, Any]) -> ExecutionTest:
    return ExecutionTest(
        id="t", suite="s", prompt="p", expected_behavior="", category="c", requirements=[],
        test_function=None, static_checks=static_checks, runtime_checks=runtime_checks,
        reference_solution=None, metadata={},
    )


@pytest.fixture(scope="module")
def tests() -> list[ExecutionTest]:
    return load_tests(DatasetConfig(source="local", name="wp-core-v1"))


@pytest.fixture(scope="module")
def python_scores() -> list[dict[str, Any]]:
    return [
        BenchmarkRunner._score_execution(raw, _test(*checks)) for checks in CHECKS for raw in RAW_RESULTS
    ]


def _aggregate_cases(scores: list[dict[str, Any]]) -> list[list[dict[str, Any]]]:
    size = len(RAW_RESULTS)
    return [scores, scores[:size], scores[:7], scores[3:4], scores[2 * size:3 * size], []]


@pytest.fixture(scope="module")
def php(tests: list[ExecutionTest], python_scores: list[dict[str, Any]]) -> dict[str, Any]:
    payload = {
        "tests": [asdict(test) for test in tests],
        "artifacts": [{"kind": kind, "completion": completion} for kind, completion in ARTIFACTS],
        "scores": [
            {"raw": raw, "test": {"static_checks": static, "runtime_checks": runtime}}
            for static, runtime in CHECKS for raw in RAW_RESULTS
        ],
        "aggregates": [
            [{"error": None, "scores": scores} for scores in case]
            # An errored record must not move any aggregate.
            + [{"error": {"type": "ModelError"}, "scores": dict.fromkeys(("correctness", "execution_pass"))}]
            for case in _aggregate_cases(python_scores)
        ],
    }
    result = subprocess.run(
        ["php", "-d", "display_errors=stderr", str(SCRIPT)],
        input=json.dumps(payload), capture_output=True, text=True, timeout=60, check=False,
    )
    assert result.returncode == 0 and not result.stderr, result.stderr
    output: dict[str, Any] = json.loads(result.stdout)
    return output


def test_prompts_are_identical(tests: list[ExecutionTest], php: dict[str, Any]) -> None:
    assert php["prompts"] == [BenchmarkRunner._render_execution_prompt(test) for test in tests]


def test_verification_specs_match(tests: list[ExecutionTest], php: dict[str, Any]) -> None:
    config = HarnessConfig(model=ModelConfig())
    # PHP cannot tell an empty map from an empty list.
    expected = [
        {key: value or [] for key, value in _build_verification_spec(test, config).items()} for test in tests
    ]
    assert php["specs"] == expected


def test_artifact_parsing_matches(php: dict[str, Any]) -> None:
    for (kind, completion), actual in zip(ARTIFACTS, php["artifacts"], strict=True):
        try:
            expected = parse_artifact(completion, kind).payload_fields()
        except ArtifactError:
            expected = None
        assert actual == expected, completion[:80]


def test_scores_match(python_scores: list[dict[str, Any]], php: dict[str, Any]) -> None:
    assert php["scores"] == python_scores


def test_aggregates_match(python_scores: list[dict[str, Any]], php: dict[str, Any]) -> None:
    for case, actual in zip(_aggregate_cases(python_scores), php["aggregates"], strict=True):
        aggregator = ScoreAggregator()
        for scores in case:
            aggregator.add_execution(scores)
        assert actual == pytest.approx(aggregator.finalize().as_scores_dict())
