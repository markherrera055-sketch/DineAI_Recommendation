"""
Writes the PHP-compatible bundle:

    bundle/manifest.json   format, version, synthetic flag, dataset fingerprint, training settings,
                           evaluation + gate, environment, SHA-256 and size of every file
    bundle/model.json      the model (see knn.py); floats are shortest round-trip repr, which PHP's
                           json_decode reads back bit for bit
    bundle/selftest.json   profiles with the reference outputs; `php artisan dineai:knn:install`
                           refuses the bundle if PHP's results differ
    parity/golden.json     more cases for the Laravel parity tests (not needed on the server)

Before anything is written, scikit-learn must agree with the reference (knn.verify_with_sklearn).
"""

from __future__ import annotations

import hashlib
import json
import os
import platform
import random
import shutil
import sys
import tempfile
from datetime import datetime, timezone
from pathlib import Path

from . import FORMAT, FORMAT_VERSION, knn


def _dumps(value, pretty: bool = False) -> bytes:
    if pretty:
        return (json.dumps(value, indent=2, sort_keys=False, ensure_ascii=False, allow_nan=False) + "\n").encode("utf-8")
    return json.dumps(value, separators=(",", ":"), ensure_ascii=True, allow_nan=False).encode("ascii")


def queries(profiles: dict[str, dict], model: dict, seed: int, extra: int, include_users: bool = True) -> list[dict]:
    """Self-test profiles: every training customer (with and without their self tag), random
    perturbations, and edge cases (empty, unknown subjects only, categories only, area only)."""
    rng = random.Random(seed)
    cases = []
    for pseudonym in (sorted(profiles) if include_users else []):
        cases.append({"profile": profiles[pseudonym], "self_tag": knn.self_tag(pseudonym)})
        cases.append({"profile": profiles[pseudonym], "self_tag": None})
    features = model["features"]
    for _ in range(extra):
        profile: dict = {}
        for feature in rng.sample(features, k=min(len(features), rng.randint(1, 8))):
            dimension, subject = feature.split(":", 1)
            profile.setdefault(dimension, {})[subject] = round(rng.uniform(0.05, 40.0), 6)
        if rng.random() < 0.3:
            profile.setdefault("menu_item", {})["999999"] = 3.0  # not in the model
        if rng.random() < 0.3 and model["municipalities"]:
            profile["municipality"] = {rng.choice(model["municipalities"]): 2.5}
        tag = knn.self_tag(rng.choice(sorted(profiles))) if profiles and rng.random() < 0.3 else None
        cases.append({"profile": profile, "self_tag": tag})
    cases += [
        {"profile": {}, "self_tag": None},
        {"profile": {"menu_item": {"999999": 5.0}, "restaurant": {"999999": 2.0}}, "self_tag": None},
        {"profile": {"municipality": {"gloria": 4.0}}, "self_tag": None},
        {"profile": {"category": {s.split(":", 1)[1]: 3.0 for s in features if s.startswith("category:")}}, "self_tag": None},
    ]
    return cases


def expected(model: dict, cases: list[dict]) -> list[dict]:
    reference = knn.Model(model)
    out = []
    for case in cases:
        result = reference.recommend(case["profile"], case["self_tag"])
        out.append({"profile": case["profile"], "self_tag": case["self_tag"], "expected": result})
    return out


def write(out_dir: Path, model: dict, profiles: dict[str, dict], manifest_extra: dict, golden_cases: int = 0) -> dict:
    """Verify with scikit-learn, then write bundle/ (and parity/ when golden_cases > 0)
    atomically into out_dir. Returns the manifest."""
    model_raw = _dumps(model)
    version = "knn-" + hashlib.sha256(model_raw).hexdigest()[:12]
    seed = int(hashlib.sha256(model_raw).hexdigest()[:8], 16)

    selftest_cases = expected(model, queries(profiles, model, seed, extra=60))
    sklearn_diff = knn.verify_with_sklearn(model, [c["profile"] for c in selftest_cases])
    selftest_raw = _dumps({"format": FORMAT, "version": version, "cases": selftest_cases})

    files = {
        "model.json": {"sha256": hashlib.sha256(model_raw).hexdigest(), "bytes": len(model_raw)},
        "selftest.json": {"sha256": hashlib.sha256(selftest_raw).hexdigest(), "bytes": len(selftest_raw)},
    }
    manifest = {
        "format": FORMAT,
        "format_version": FORMAT_VERSION,
        "version": version,
        "created_at": manifest_extra.pop("created_at", datetime.now(timezone.utc).replace(microsecond=0).isoformat()),
        **manifest_extra,
        "model": {
            "rows": len(model["users"]["indptr"]) - 1,
            "features": len(model["features"]),
            "targets": len(model["targets"]),
            "municipalities": len(model["municipalities"]),
            "user_knn": model["user_knn"],
            "item_knn_k": model["item_knn"]["k"],
            "blend": model["blend"],
            "feature_weights": model["feature_weights"],
        },
        "reference_check": {"sklearn_max_abs_diff": sklearn_diff, "tolerance": 1e-12},
        "environment": environment(),
        "files": files,
        "selftest_cases": len(selftest_cases),
    }

    out_dir.mkdir(parents=True, exist_ok=True)
    staging = Path(tempfile.mkdtemp(prefix=".bundle-", dir=out_dir))
    try:
        (staging / "bundle").mkdir()
        (staging / "bundle" / "model.json").write_bytes(model_raw)
        (staging / "bundle" / "selftest.json").write_bytes(selftest_raw)
        (staging / "bundle" / "manifest.json").write_bytes(_dumps(manifest, pretty=True))
        if golden_cases:
            golden = expected(model, queries(profiles, model, seed + 1, extra=golden_cases, include_users=False))
            raw = _dumps({"format": FORMAT, "version": version, "cases": golden})
            (staging / "parity").mkdir()
            (staging / "parity" / "golden.json").write_bytes(raw)
            (staging / "parity" / "golden.sha256").write_bytes((hashlib.sha256(raw).hexdigest() + "\n").encode("ascii"))
        for name in ("bundle", "parity"):
            if (out_dir / name).exists():
                shutil.rmtree(out_dir / name)
            if (staging / name).exists():
                os.replace(staging / name, out_dir / name)
    finally:
        shutil.rmtree(staging, ignore_errors=True)
    return manifest


def environment() -> dict:
    import numpy
    import scipy
    import sklearn

    return {
        "python": sys.version.split()[0],
        "platform": platform.platform(),
        "numpy": numpy.__version__,
        "scipy": scipy.__version__,
        "sklearn": sklearn.__version__,
    }
