"""
Regenerates the SYNTHETIC test fixtures that Laravel's KNN tests use:

    venv\\Scripts\\python -m recommender.make_fixture      -> backend/tests/Support/knn/

    bundle/, parity/          the installable test bundle (parity and store tests)
    evaluation/dataset/       the synthetic dataset it was trained from
    evaluation/model/         the evaluation-only bundle (history before the test window)
    evaluation/expected.json  Python's readiness, split and window counts, which Laravel's
                              dineai:recommendations:evaluate must reproduce

Deterministic: the same code produces byte-identical model.json, selftest.json, golden.json,
the dataset files and expected.json (tests/test_recommender.py checks the committed copy against
a fresh build). Everything is stamped synthetic, so Laravel uses it only in the testing environment.
"""

from __future__ import annotations

import json
import shutil
import sys
import tempfile
from pathlib import Path

from . import evaluate, train
from .dataset import load

FIXTURE = Path(__file__).resolve().parents[2] / "backend" / "tests" / "Support" / "knn"
CREATED_AT = "2026-06-01T00:00:00+00:00"
SIZE = {"users": 36, "restaurants": 12, "events_per_user": (8, 18), "seed": 11}


def build(target: Path) -> int:
    from unittest import mock

    from . import bundle, synthetic

    with tempfile.TemporaryDirectory() as scratch:
        dataset = synthetic.generate(Path(scratch) / "dataset", **SIZE)
        report_path = Path(scratch) / "out" / "report.json"
        original = bundle.write

        def fixed_write(out_dir, model, profiles, extra, golden_cases=0):
            extra["created_at"] = CREATED_AT
            return original(out_dir, model, profiles, extra, golden_cases)

        with mock.patch.object(bundle, "write", fixed_write):
            code = train.main(["--dataset", str(dataset), "--out", str(Path(scratch) / "out"), "--allow-synthetic",
                               "--golden-cases", "120"])
        if code != 0:
            return code
        target.mkdir(parents=True, exist_ok=True)
        for name in ("bundle", "parity", "evaluation"):
            if (target / name).exists():
                shutil.rmtree(target / name)
        for name in ("bundle", "parity"):
            shutil.copytree(Path(scratch) / "out" / name, target / name)
        shutil.copytree(dataset, target / "evaluation" / "dataset")
        shutil.copytree(Path(scratch) / "out" / "evaluation" / "bundle", target / "evaluation" / "model")
        report = json.loads(report_path.read_text(encoding="utf-8"))
        expected = {
            "readiness": report["readiness"],
            "split": report["evaluation"]["split"],
            "windows": report["evaluation"]["windows"],
            "params": report["evaluation"]["params"],
            "popularity_by_list": popularity_by_list(dataset),
        }
        (target / "evaluation" / "expected.json").write_bytes((json.dumps(expected, indent=2) + "\n").encode("utf-8"))
    return 0


def popularity_by_list(dataset_dir: Path) -> dict:
    """The popularity baseline on the test window, restaurants and dishes ranked separately
    (as Laravel's evaluation reports them), for the cross-language check."""
    dataset = load(dataset_dir)
    thresholds = evaluate.Thresholds()
    _, t2 = evaluate.cut_points(dataset)
    window = evaluate.window(dataset, t2, max(c.at for c in dataset.contributions) + 1, thresholds)
    out = {}
    for name, dimension in (("restaurants", "restaurant"), ("dishes", "menu_item")):
        rankings = []
        for user, relevant in sorted(window.warm.items()):
            profile = window.history.get(user, {})
            known = {f"{d}:{s}" for d in evaluate.TARGETS for s in profile.get(d, {})}
            relevant_here = {f for f in relevant if f.startswith(dimension + ":")}
            if relevant_here:
                ranked = [f for f in window.popularity if f.startswith(dimension + ":") and f not in known][:max(evaluate.KS)]
                rankings.append((ranked, relevant_here))
        out[name] = evaluate.summarize(rankings)
    return out


if __name__ == "__main__":
    sys.exit(build(Path(sys.argv[1]) if len(sys.argv) > 1 else FIXTURE))
