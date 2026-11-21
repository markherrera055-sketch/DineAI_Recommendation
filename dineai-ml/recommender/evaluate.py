"""
Offline evaluation on a time-based split, plus the readiness and quality gates.

    |---------- train ----------|-- validation --|---- test ----|
                                t1 (70%)         t2 (85%)        (quantiles of event times)

Tuning (k, category weight, user/item blend) is chosen on validation (history < t1, judged on
[t1, t2)); the chosen settings are then measured once on test (history < t2, judged on [t2, end]).
For each judged customer, the relevant items are dishes and restaurants they showed positive
interest in during the window and had NOT interacted with before it ("new discoveries"), among
items that are listed and available today. Candidates exclude what they already know.

Methods: popularity (customers with the item in their profile), user-KNN, item-KNN and the
hybrid blend. KNN lists shorter than K are filled from popularity, as production would.
Customers with too little history form the cold-start group (popularity only).

The content-based engine lives in Laravel. It is compared on the same split by
`php artisan dineai:recommendations:evaluate`, which re-derives these cut points and windows in
PHP (the `windows` summary in the report lets it check they match) and uses the evaluation-only
KNN model train.py writes (trained on history before the test window) for the hybrid.

With too little data the result is "insufficient_data" and no numbers are claimed.
"""

from __future__ import annotations

import math
from dataclasses import dataclass

from . import knn, profiles
from .dataset import Dataset

TARGETS = set(knn.TARGET_DIMENSIONS)


@dataclass(frozen=True)
class Thresholds:
    min_user_events: int = 5       # a customer counts as "active" with this many events
    min_active_users: int = 20     # customers with min_user_events events in the whole dataset
    min_items: int = 10            # distinct dishes/restaurants with positive interest
    min_test_users: int = 10       # judged customers in the test window (and in validation)


DEFAULT_GRID = {
    "k": [5, 10, 20, 40],
    "category_weight": [0.0, 0.5, 1.0],
    "alpha": [0.0, 0.25, 0.5, 0.75, 1.0],
}
CUTS = (0.70, 0.85)
KS = (5, 10)


def params_for(k: int, category_weight: float, alpha: float, item_k: int) -> dict:
    return {
        "k": k,
        "item_k": item_k,
        "alpha": alpha,
        "min_similarity": 0.0,
        "feature_weights": {"menu_item": 1.0, "restaurant": 1.0, "category": category_weight},
    }


# ====================================================================== metrics

def precision_at(ranked: list[str], relevant: set[str], k: int) -> float:
    return sum(1 for f in ranked[:k] if f in relevant) / k


def recall_at(ranked: list[str], relevant: set[str], k: int) -> float:
    return sum(1 for f in ranked[:k] if f in relevant) / len(relevant) if relevant else 0.0


def ndcg_at(ranked: list[str], relevant: set[str], k: int) -> float:
    dcg = sum(1.0 / math.log2(position + 2) for position, f in enumerate(ranked[:k]) if f in relevant)
    ideal = sum(1.0 / math.log2(position + 2) for position in range(min(k, len(relevant))))
    return dcg / ideal if ideal else 0.0


def hit_at(ranked: list[str], relevant: set[str], k: int) -> float:
    return 1.0 if any(f in relevant for f in ranked[:k]) else 0.0


def summarize(rankings: list[tuple[list[str], set[str]]]) -> dict:
    if not rankings:
        return {"users": 0}
    out = {"users": len(rankings)}
    for k in KS:
        out[f"precision@{k}"] = sum(precision_at(r, rel, k) for r, rel in rankings) / len(rankings)
        out[f"recall@{k}"] = sum(recall_at(r, rel, k) for r, rel in rankings) / len(rankings)
        out[f"ndcg@{k}"] = sum(ndcg_at(r, rel, k) for r, rel in rankings) / len(rankings)
        out[f"hit_rate@{k}"] = sum(hit_at(r, rel, k) for r, rel in rankings) / len(rankings)
    return {key: round(value, 6) if isinstance(value, float) else value for key, value in out.items()}


# ====================================================================== split

def cut_points(dataset: Dataset) -> tuple[int, int] | None:
    times = sorted({(c.at, c.seq) for c in dataset.contributions if c.delta > 0})
    if len(times) < 3:
        return None
    t1 = times[min(len(times) - 1, int(len(times) * CUTS[0]))][0]
    t2 = times[min(len(times) - 1, int(len(times) * CUTS[1]))][0]
    if not times[0][0] < t1 < t2 <= times[-1][0]:
        return None
    return t1, t2


@dataclass
class Window:
    history: dict          # pseudonym -> profile at the cut
    warm: dict             # pseudonym -> relevant features (enough history)
    cold: dict             # pseudonym -> relevant features (too little history)
    popularity: list[str]  # candidate features, most popular first


def window(dataset: Dataset, cut: int, end: int, thresholds: Thresholds) -> Window:
    settings = dataset.settings
    history = profiles.build(dataset.contributions, cut, settings["half_life_days"], settings["min_score"])
    future = profiles.positive_subjects(dataset.contributions, cut, end, TARGETS)
    counts = dataset.event_counts(before=cut)
    warm, cold = {}, {}
    for user, features in future.items():
        known = {f"{d}:{s}" for d in TARGETS for s in history.get(user, {}).get(d, {})}
        relevant = {f for f in features if f not in known and f in dataset.candidates}
        if not relevant:
            continue
        (warm if counts.get(user, 0) >= thresholds.min_user_events else cold)[user] = relevant
    users_with = {}
    for profile in history.values():
        for d in TARGETS:
            for s in profile.get(d, {}):
                users_with[f"{d}:{s}"] = users_with.get(f"{d}:{s}", 0) + 1
    popular = sorted((f for f in dataset.candidates if f in users_with), key=lambda f: (-users_with[f], f))
    popular += sorted(f for f in dataset.candidates if f not in users_with)
    return Window(history, warm, cold, popular)


# ====================================================================== ranking

def _normalized(scores: dict[str, float]) -> dict[str, float]:
    top = max(scores.values(), default=0.0)
    return {f: s / top for f, s in scores.items()} if top > 0 else {}


def rank(scores: dict[str, float], known: set[str], popularity: list[str], limit: int) -> list[str]:
    order = {f: i for i, f in enumerate(popularity)}
    allowed = [f for f in scores if f in order and f not in known and scores[f] > 0]
    ranked = sorted(allowed, key=lambda f: (-scores[f], order[f]))
    seen = set(ranked)
    for f in popularity:
        if len(ranked) >= limit:
            break
        if f not in seen and f not in known:
            ranked.append(f)
    return ranked[:limit]


def score_methods(model: knn.Model, profile: dict, tag: str, alpha: float) -> dict[str, dict[str, float]]:
    result = model.recommend(profile, tag)
    user, item = _normalized(result["user"]), _normalized(result["item"])
    hybrid = {f: alpha * user.get(f, 0.0) + (1 - alpha) * item.get(f, 0.0) for f in set(user) | set(item)}
    return {"user_knn": result["user"], "item_knn": result["item"], "hybrid": hybrid}


def window_summary(w: Window) -> dict:
    """Counts only (no pseudonyms): Laravel's evaluation checks its own windows against these."""
    def relevant(group: dict, dimension: str) -> int:
        return sum(1 for features in group.values() for f in features if f.startswith(dimension + ":"))

    return {
        "warm_users": len(w.warm),
        "cold_users": len(w.cold),
        "relevant_restaurants": relevant(w.warm, "restaurant") + relevant(w.cold, "restaurant"),
        "relevant_dishes": relevant(w.warm, "menu_item") + relevant(w.cold, "menu_item"),
    }


def evaluate_window(w: Window, params: dict) -> dict:
    model = knn.Model(knn.build_model(w.history, params))
    limit = max(KS)
    rankings: dict[str, list] = {"popularity": [], "user_knn": [], "item_knn": [], "hybrid": []}
    for user, relevant in sorted(w.warm.items()):
        profile = w.history.get(user, {})
        known = {f"{d}:{s}" for d in TARGETS for s in profile.get(d, {})}
        rankings["popularity"].append((rank({}, known, w.popularity, limit), relevant))
        for method, scores in score_methods(model, profile, knn.self_tag(user), params["alpha"]).items():
            rankings[method].append((rank(scores, known, w.popularity, limit), relevant))
    cold = [(rank({}, set(), w.popularity, limit), relevant) for _, relevant in sorted(w.cold.items())]
    return {"methods": {m: summarize(r) for m, r in rankings.items()}, "cold_start": {"popularity": summarize(cold)}}


# ====================================================================== readiness + full run

def readiness(dataset: Dataset, thresholds: Thresholds) -> dict:
    counts = dataset.event_counts()
    active = sum(1 for n in counts.values() if n >= thresholds.min_user_events)
    items = {f"{c.dimension}:{c.subject}" for c in dataset.contributions if c.delta > 0 and c.dimension in TARGETS}
    cuts = cut_points(dataset)
    test_users = val_users = 0
    if cuts:
        end = max(c.at for c in dataset.contributions) + 1
        val_users = len(window(dataset, cuts[0], cuts[1], thresholds).warm)
        test_users = len(window(dataset, cuts[1], end, thresholds).warm)
    checks = {
        "active_users": {"value": active, "required": thresholds.min_active_users},
        "items": {"value": len(items), "required": thresholds.min_items},
        "validation_users": {"value": val_users, "required": thresholds.min_test_users},
        "test_users": {"value": test_users, "required": thresholds.min_test_users},
    }
    for check in checks.values():
        check["ok"] = check["value"] >= check["required"]
    return {
        "ready": all(c["ok"] for c in checks.values()),
        "checks": checks,
        "customers": len(counts),
        "events": sum(counts.values()),
        "cuts": list(cuts) if cuts else None,
    }


def run(dataset: Dataset, thresholds: Thresholds, grid: dict | None = None, item_k: int = 20) -> dict:
    """Tune on validation, measure on test. Call only when readiness() says ready."""
    grid = grid or DEFAULT_GRID
    t1, t2 = cut_points(dataset)
    end = max(c.at for c in dataset.contributions) + 1
    validation = window(dataset, t1, t2, thresholds)

    trials = []
    for k in grid["k"]:
        for weight in grid["category_weight"]:
            for alpha in grid["alpha"]:
                params = params_for(k, weight, alpha, item_k)
                result = evaluate_window(validation, params)
                trials.append({"params": params, "ndcg@10": result["methods"]["hybrid"]["ndcg@10"]})
    best = max(trials, key=lambda t: t["ndcg@10"])  # first best in grid order on ties
    chosen = best["params"]

    test_window = window(dataset, t2, end, thresholds)
    test = evaluate_window(test_window, chosen)
    hybrid, popularity = test["methods"]["hybrid"], test["methods"]["popularity"]
    gate = {
        "metric": "ndcg@10",
        "hybrid": hybrid["ndcg@10"],
        "popularity": popularity["ndcg@10"],
        "passed": hybrid["users"] > 0 and hybrid["ndcg@10"] >= popularity["ndcg@10"],
        "rule": "the hybrid must be no worse than the popularity baseline on the held-out test window",
    }
    return {"params": chosen, "validation_best_ndcg@10": best["ndcg@10"], "trials": len(trials), "test": test, "gate": gate,
            "split": {"t1": t1, "t2": t2, "end": end},
            "windows": {"validation": window_summary(validation), "test": window_summary(test_window)}}
