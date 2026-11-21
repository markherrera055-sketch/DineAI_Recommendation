"""
Offline KNN training, evaluation and export.

    cd dineai-ml
    venv\\Scripts\\python -m recommender.train --dataset <dir from dineai:knn:export-dataset>
                                            [--out <dir>]   (default recommender/exports/<UTC time>)

Steps: verify the dataset -> readiness check -> tune on validation, measure on test -> quality
gate -> train on all data -> scikit-learn cross-check -> bundle. Always writes report.json and
report.md; writes bundle/ only when the data is sufficient AND the hybrid is no worse than the
popularity baseline on held-out data.

When the data is sufficient it also writes evaluation/bundle/: the same settings trained ONLY on
history before the test window, stamped "purpose": "evaluation". Laravel's
`php artisan dineai:recommendations:evaluate <dataset> --knn-model=<out>/evaluation/bundle` uses
it to compare content-based and hybrid Discover rankings without leaking test events. It is
never installed (dineai:knn:install refuses it).

Exit codes: 0 bundle exported; 3 no bundle (insufficient data or below baseline, see the
report); 2 refused (unreadable dataset, synthetic data without --allow-synthetic, lowered
thresholds on real data).

Synthetic datasets (recommender/synthetic.py) are for automated tests only: they need
--allow-synthetic, and everything produced from them is stamped synthetic, which the server
refuses to install outside the testing environment.
"""

from __future__ import annotations

import argparse
import json
import sys
from dataclasses import asdict
from datetime import datetime, timezone
from pathlib import Path

from . import bundle, evaluate, knn, profiles
from .dataset import DatasetError, load

ML_ROOT = Path(__file__).resolve().parent.parent
NO_BUNDLE = 3
REFUSED = 2


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--dataset", required=True)
    parser.add_argument("--out")
    parser.add_argument("--allow-synthetic", action="store_true", help="tests only: accept a synthetic dataset")
    parser.add_argument("--item-k", type=int, default=20)
    parser.add_argument("--golden-cases", type=int, default=0, help="also write parity/golden.json with this many extra cases")
    defaults = evaluate.Thresholds()
    for name in asdict(defaults):
        parser.add_argument("--" + name.replace("_", "-"), type=int, default=getattr(defaults, name))
    args = parser.parse_args(argv)

    out = Path(args.out) if args.out else ML_ROOT / "recommender" / "exports" / datetime.now(timezone.utc).strftime("%Y%m%d-%H%M%S")
    try:
        dataset = load(args.dataset)
    except DatasetError as error:
        print(f"REFUSED: {error}", file=sys.stderr)
        return REFUSED

    thresholds = evaluate.Thresholds(**{name: getattr(args, name) for name in asdict(defaults)})
    if dataset.synthetic and not args.allow_synthetic:
        print("REFUSED: this dataset is synthetic (test data). Pass --allow-synthetic only in automated tests.", file=sys.stderr)
        return REFUSED
    if not dataset.synthetic and any(getattr(thresholds, n) < getattr(defaults, n) for n in asdict(defaults)):
        print("REFUSED: readiness thresholds can only be lowered for synthetic test data.", file=sys.stderr)
        return REFUSED

    report = {
        "status": None,
        "synthetic": dataset.synthetic,
        "generated_at": datetime.now(timezone.utc).replace(microsecond=0).isoformat(),
        "dataset": dataset_summary(dataset),
        "thresholds": asdict(thresholds),
    }
    ready = evaluate.readiness(dataset, thresholds)
    report["readiness"] = ready

    if not ready["ready"]:
        report["status"] = "insufficient_data"
        report["message"] = ("Insufficient data: the readiness requirements are not met, so no model was trained or "
                             "exported and no performance numbers are reported. Recommendations stay content-based.")
        return finish(out, report, NO_BUNDLE)

    result = evaluate.run(dataset, thresholds, item_k=args.item_k)
    report["evaluation"] = result
    report["evaluation_model"] = write_evaluation_model(out, dataset, result, thresholds, report["dataset"])
    if not result["gate"]["passed"]:
        report["status"] = "rejected_below_baseline"
        report["message"] = "The hybrid did worse than the popularity baseline on held-out data, so nothing was exported."
        return finish(out, report, NO_BUNDLE)

    settings = dataset.settings
    final_profiles = profiles.build(dataset.contributions, dataset.exported_at, settings["half_life_days"], settings["min_score"])
    model = knn.build_model(final_profiles, result["params"])
    manifest = bundle.write(out, model, final_profiles, {
        "synthetic": dataset.synthetic,
        "dataset": report["dataset"],
        "training": {
            "reference_time": datetime.fromtimestamp(dataset.exported_at, timezone.utc).isoformat(),
            "half_life_days": settings["half_life_days"],
            "min_score": settings["min_score"],
            "params": result["params"],
            "thresholds": asdict(thresholds),
        },
        "evaluation": {"test": result["test"], "gate": result["gate"], "validation_best_ndcg@10": result["validation_best_ndcg@10"]},
    }, golden_cases=args.golden_cases)
    report["status"] = "exported"
    report["bundle"] = {"path": str(out / "bundle"), "version": manifest["version"], "selftest_cases": manifest["selftest_cases"],
                        "sklearn_max_abs_diff": manifest["reference_check"]["sklearn_max_abs_diff"]}
    report["message"] = ("Model exported. Compare it with the content-based ranking first: php artisan "
                         f"dineai:recommendations:evaluate <dataset> --knn-model={out / 'evaluation' / 'bundle'}; "
                         "then install with: php artisan dineai:knn:install " + str(out / "bundle") + ". "
                         "Passing the training gate is not approval: activate only after the manual quality "
                         "review (DEPLOYMENT.md section 11, \"Decide\") with dineai:knn:activate --reviewed-by.")
    return finish(out, report, 0)


def iso(seconds: int) -> str:
    return datetime.fromtimestamp(seconds, timezone.utc).isoformat()


def write_evaluation_model(out: Path, dataset, result: dict, thresholds, summary: dict) -> dict:
    """The chosen settings trained on history before the test window only (see the module doc)."""
    settings = dataset.settings
    t1, t2 = result["split"]["t1"], result["split"]["t2"]
    history = profiles.build(dataset.contributions, t2, settings["half_life_days"], settings["min_score"])
    model = knn.build_model(history, result["params"])
    manifest = bundle.write(out / "evaluation", model, history, {
        "purpose": "evaluation",
        "note": "Evaluation only: trained on history before the test window. Never install this bundle.",
        "synthetic": dataset.synthetic,
        "dataset": summary,
        "training": {
            "reference_time": iso(t2),
            "split": {"t1": iso(t1), "t2": iso(t2)},
            "half_life_days": settings["half_life_days"],
            "min_score": settings["min_score"],
            "params": result["params"],
            "thresholds": asdict(thresholds),
        },
    })
    return {"path": str(out / "evaluation" / "bundle"), "version": manifest["version"]}


def dataset_summary(dataset) -> dict:
    return {
        "manifest_sha256": dataset.manifest_sha256,
        "exported_at": dataset.manifest["exported_at"],
        "pseudonym_key_id": dataset.manifest.get("pseudonym_key_id"),
        "synthetic": dataset.synthetic,
        "customers": len(dataset.users()),
        "events": len({c.seq for c in dataset.contributions}),
        "contributions": len(dataset.contributions),
    }


def finish(out: Path, report: dict, code: int) -> int:
    out.mkdir(parents=True, exist_ok=True)
    (out / "report.json").write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")
    (out / "report.md").write_text(markdown(report), encoding="utf-8")
    print(f"{report['status'].upper()}: {report['message']}")
    print(f"Report: {out / 'report.md'}")
    return code


def markdown(report: dict) -> str:
    lines = ["# DineAI KNN training report", ""]
    if report["synthetic"]:
        lines += ["> **SYNTHETIC TEST DATA.** These numbers describe generated fixtures, not real customers. "
                  "They are not a measure of recommendation performance.", ""]
    lines += [f"- Status: **{report['status']}**", f"- {report['message']}", f"- Generated: {report['generated_at']}",
              f"- Dataset: {report['dataset']['customers']} customers, {report['dataset']['events']} events "
              f"(exported {report['dataset']['exported_at']})", "", "## Readiness", "",
              "| Check | Value | Required | OK |", "| --- | --- | --- | --- |"]
    for name, check in report["readiness"]["checks"].items():
        lines.append(f"| {name} | {check['value']} | {check['required']} | {'yes' if check['ok'] else 'NO'} |")
    evaluation = report.get("evaluation")
    if evaluation:
        lines += ["", "## Held-out test window", "", f"Chosen settings: `{json.dumps(evaluation['params'])}`", "",
                  "| Method | Users | Precision@10 | Recall@10 | NDCG@10 | Hit rate@10 |", "| --- | --- | --- | --- | --- | --- |"]
        for method, m in [*evaluation["test"]["methods"].items(), ("cold-start popularity", evaluation["test"]["cold_start"]["popularity"])]:
            if m.get("users"):
                lines.append(f"| {method} | {m['users']} | {m['precision@10']} | {m['recall@10']} | {m['ndcg@10']} | {m['hit_rate@10']} |")
            else:
                lines.append(f"| {method} | 0 | - | - | - | - |")
        gate = evaluation["gate"]
        lines += ["", f"Gate ({gate['rule']}): hybrid {gate['hybrid']} vs popularity {gate['popularity']} -> "
                      f"**{'passed' if gate['passed'] else 'FAILED'}**",
                  "", "The content-based Discover ranking is compared on the same split in Laravel:",
                  "`php artisan dineai:recommendations:evaluate <dataset> --knn-model=<out>/evaluation/bundle`."]
    else:
        lines += ["", "No evaluation numbers: the data does not meet the readiness requirements."]
    return "\n".join(lines) + "\n"


if __name__ == "__main__":
    sys.exit(main())
