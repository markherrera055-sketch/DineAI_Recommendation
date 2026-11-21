"""
The KNN model and its reference inference. PHP (App\\Services\\Recommendations\\Collaborative\\KnnModel)
implements `vector`, `neighbors` and `recommend` with the same operations in the same order, so
results agree to the last bit or two; the install self-test enforces it (1e-12).

Feature vector of a profile (dimension -> subject -> decayed score):
    v[f] = weight[dimension(f)] × log1p(score)       for model features f only
    v /= sqrt(Σ v[f]²)                               (sum in ascending feature index)
Coverage = the share of Σ (weight × log1p(score))² that falls on model features.

User-based KNN (cosine; rows are unit vectors, so cosine = dot product):
    sim[row] = Σ_f q[f] × X[row, f]                  (f ascending, via an inverted index)
    neighbours = rows with sim > max(min_similarity, 1e-12) and self_tag ≠ the caller's tag,
                 ordered by (−floor(sim × 1e10 + 0.5), row), first k
    user[i]    = Σ_n sim_n × X[n, i] ÷ Σ_n sim_n     (targets i; neighbours in that order)
    contributors[i] = neighbours with X[n, i] > 0
    locations[m] = Σ_n sim_n × L[n, m] ÷ Σ_n sim_n   (L = neighbour's municipality shares)

Item-based KNN:
    item[i] = Σ_{j ∈ q, j target} q[j] × S[j, i]     (j ascending, S[j] = j's top-K neighbours)
    S[j, i] = cosine of columns j and i of X, keeping the K largest > 1e-12 per j,
              ordered by (−floor(sim × 1e10 + 0.5), i)

Every row is a pseudonymous customer: no ids, names or search text are stored. `self_tags`
(sha256 of the pseudonym, 16 hex) let the server skip the caller's own row.
"""

from __future__ import annotations

import hashlib
import math

TARGET_DIMENSIONS = ("menu_item", "restaurant")
DIMENSION_ORDER = {"menu_item": 0, "restaurant": 1, "category": 2}
EPSILON = 1e-12
TIE_SCALE = 1e10


def self_tag(pseudonym: str) -> str:
    return hashlib.sha256(("dineai-knn-self:" + pseudonym).encode()).hexdigest()[:16]


def tie_key(similarity: float) -> int:
    return math.floor(similarity * TIE_SCALE + 0.5)


def _feature_sort_key(feature: str):
    dimension, subject = feature.split(":", 1)
    return (DIMENSION_ORDER[dimension], int(subject) if subject.isdigit() else 0, subject)


# ====================================================================== building

def build_model(profiles: dict[str, dict], params: dict) -> dict:
    """model.json content from training profiles (pseudonym -> profile)."""
    weights = {d: float(w) for d, w in params["feature_weights"].items() if float(w) > 0}
    features = sorted({f"{d}:{s}" for p in profiles.values() for d, subjects in p.items() if d in weights for s in subjects},
                      key=_feature_sort_key)
    index = {f: i for i, f in enumerate(features)}
    targets = [i for i, f in enumerate(features) if f.split(":", 1)[0] in TARGET_DIMENSIONS]

    model = {
        "features": features,
        "feature_weights": weights,
        "targets": targets,
        "municipalities": [],
        "user_knn": {"k": int(params["k"]), "min_similarity": float(params.get("min_similarity", 0.0))},
        "item_knn": {"k": int(params["item_k"])},
        "blend": {"user": float(params["alpha"]), "item": 1.0 - float(params["alpha"])},
    }

    rows = []
    for pseudonym in sorted(profiles):
        vector, _ = _vector(profiles[pseudonym], index, weights)
        if vector:
            rows.append((pseudonym, vector))

    municipalities = sorted({m for pseudonym, _ in rows for m in profiles[pseudonym].get("municipality", {})})
    model["municipalities"] = municipalities
    m_index = {m: i for i, m in enumerate(municipalities)}

    users = {"indptr": [0], "indices": [], "values": []}
    locations = {"indptr": [0], "indices": [], "values": []}
    tags = []
    for pseudonym, vector in rows:
        for f in sorted(vector):
            users["indices"].append(f)
            users["values"].append(vector[f])
        users["indptr"].append(len(users["indices"]))
        shares = profiles[pseudonym].get("municipality", {})
        total = 0.0
        for m in sorted(shares):
            total += shares[m]
        if total > 0:
            for m in sorted(shares, key=lambda name: m_index[name]):
                locations["indices"].append(m_index[m])
                locations["values"].append(shares[m] / total)
        locations["indptr"].append(len(locations["indices"]))
        tags.append(self_tag(pseudonym))

    model["users"] = users
    model["locations"] = locations
    model["self_tags"] = tags
    model["item_knn"].update(_item_neighbours(users, len(features), targets, int(params["item_k"])))
    return model


def _item_neighbours(users: dict, n_features: int, targets: list[int], k: int) -> dict:
    target_set = set(targets)
    columns: dict[int, list[tuple[int, float]]] = {}
    for row in range(len(users["indptr"]) - 1):
        for p in range(users["indptr"][row], users["indptr"][row + 1]):
            f = users["indices"][p]
            if f in target_set:
                columns.setdefault(f, []).append((row, users["values"][p]))
    norms = {}
    for f, entries in columns.items():
        total = 0.0
        for _, value in entries:
            total += value * value
        norms[f] = math.sqrt(total)

    result = {"indptr": [0], "indices": [], "values": []}
    for j in range(n_features):
        scored = []
        if j in columns and norms[j] > 0:
            mine = dict(columns[j])
            for i in targets:
                if i == j or i not in columns or norms[i] == 0:
                    continue
                dot = 0.0
                for row, value in columns[i]:
                    if row in mine:
                        dot += mine[row] * value
                similarity = dot / (norms[j] * norms[i])
                if similarity > EPSILON:
                    scored.append((i, similarity))
        scored.sort(key=lambda pair: (-tie_key(pair[1]), pair[0]))
        for i, similarity in scored[:k]:
            result["indices"].append(i)
            result["values"].append(similarity)
        result["indptr"].append(len(result["indices"]))
    return result


# ====================================================================== inference

def _vector(profile: dict, index: dict[str, int], weights: dict[str, float]) -> tuple[dict[int, float], float]:
    raw: dict[int, float] = {}
    everything = 0.0
    for dimension in sorted(profile):
        weight = weights.get(dimension)
        if not weight:
            continue
        for subject in sorted(profile[dimension]):
            score = float(profile[dimension][subject])
            if score <= 0:
                continue
            value = weight * math.log1p(score)
            everything += value * value
            f = index.get(f"{dimension}:{subject}")
            if f is not None:
                raw[f] = value
    total = 0.0
    for f in sorted(raw):
        total += raw[f] * raw[f]
    if total <= 0:
        return {}, 0.0
    norm = math.sqrt(total)
    return {f: raw[f] / norm for f in sorted(raw)}, total / everything


class Model:
    """Reference inference over a model.json dict (what PHP mirrors)."""

    def __init__(self, model: dict):
        self.data = model
        self.features = model["features"]
        self.index = {f: i for i, f in enumerate(self.features)}
        self.weights = {d: float(w) for d, w in model["feature_weights"].items()}
        self.targets = set(model["targets"])
        users = model["users"]
        self.rows = []
        self.postings: dict[int, list[tuple[int, float]]] = {}
        for row in range(len(users["indptr"]) - 1):
            entries = [(users["indices"][p], users["values"][p]) for p in range(users["indptr"][row], users["indptr"][row + 1])]
            self.rows.append(entries)
            for f, value in entries:
                self.postings.setdefault(f, []).append((row, value))
        loc = model["locations"]
        self.locations = [[(loc["indices"][p], loc["values"][p]) for p in range(loc["indptr"][r], loc["indptr"][r + 1])]
                          for r in range(len(loc["indptr"]) - 1)]
        items = model["item_knn"]
        self.item_lists = [[(items["indices"][p], items["values"][p]) for p in range(items["indptr"][j], items["indptr"][j + 1])]
                           for j in range(len(items["indptr"]) - 1)]
        self.tags = model["self_tags"]

    def vector(self, profile: dict) -> tuple[dict[int, float], float]:
        return _vector(profile, self.index, self.weights)

    def neighbors(self, q: dict[int, float], tag: str | None) -> list[tuple[int, float]]:
        sims: dict[int, float] = {}
        for f in sorted(q):
            for row, value in self.postings.get(f, []):
                sims[row] = sims.get(row, 0.0) + q[f] * value
        floor = max(float(self.data["user_knn"]["min_similarity"]), EPSILON)
        found = [(row, s) for row, s in sims.items() if s > floor and (tag is None or self.tags[row] != tag)]
        found.sort(key=lambda pair: (-tie_key(pair[1]), pair[0]))
        return found[: int(self.data["user_knn"]["k"])]

    def recommend(self, profile: dict, tag: str | None = None) -> dict:
        q, coverage = self.vector(profile)
        result = {"neighbors": [], "user": {}, "contributors": {}, "item": {}, "locations": {}, "coverage": coverage}
        if not q:
            return result
        neighbours = self.neighbors(q, tag)
        result["neighbors"] = [[row, s] for row, s in neighbours]
        if neighbours:
            total = 0.0
            for _, s in neighbours:
                total += s
            numerators: dict[int, float] = {}
            counts: dict[int, int] = {}
            places: dict[int, float] = {}
            for row, s in neighbours:
                for f, value in self.rows[row]:
                    if f in self.targets:
                        numerators[f] = numerators.get(f, 0.0) + s * value
                        counts[f] = counts.get(f, 0) + 1
                for m, share in self.locations[row]:
                    places[m] = places.get(m, 0.0) + s * share
            result["user"] = {self.features[f]: numerators[f] / total for f in sorted(numerators)}
            result["contributors"] = {self.features[f]: counts[f] for f in sorted(counts)}
            result["locations"] = {self.data["municipalities"][m]: places[m] / total for m in sorted(places)}
        items: dict[int, float] = {}
        for j in sorted(q):
            if j not in self.targets:
                continue
            for i, s in self.item_lists[j]:
                items[i] = items.get(i, 0.0) + q[j] * s
        result["item"] = {self.features[i]: items[i] for i in sorted(items)}
        return result


# ====================================================================== scikit-learn cross-check

def verify_with_sklearn(model: dict, queries: list[dict]) -> float:
    """Recompute neighbours and item similarities with scikit-learn and return the largest
    absolute difference from the reference. Raises AssertionError when they disagree."""
    import numpy as np
    from scipy.sparse import csr_matrix
    from sklearn.metrics.pairwise import cosine_similarity
    from sklearn.neighbors import NearestNeighbors

    reference = Model(model)
    n_features = len(model["features"])
    users = model["users"]
    n_rows = len(users["indptr"]) - 1
    worst = 0.0
    if n_rows == 0:
        return worst
    matrix = csr_matrix((users["values"], users["indices"], users["indptr"]), shape=(n_rows, n_features))

    knn = NearestNeighbors(metric="cosine", algorithm="brute").fit(matrix)
    for profile in queries:
        q, _ = reference.vector(profile)
        if not q:
            continue
        query = np.zeros((1, n_features))
        for f, value in q.items():
            query[0, f] = value
        distances, rows = knn.kneighbors(query, n_neighbors=n_rows)
        sk = {int(r): 1.0 - float(d) for r, d in zip(rows[0], distances[0])}
        floor = max(float(model["user_knn"]["min_similarity"]), EPSILON)
        ours = reference.neighbors(q, None)
        expected_rows = sorted((r for r, s in sk.items() if s > floor + 1e-9), key=lambda r: (-tie_key(sk[r]), r))
        for row, similarity in ours:
            worst = max(worst, abs(similarity - sk[row]))
        # Same neighbours, apart from rows whose similarity sits within 1e-9 of the cut-off.
        boundary = ours[-1][1] if len(ours) == model["user_knn"]["k"] else floor
        firm_ours = {r for r, s in ours if abs(s - boundary) > 1e-9}
        firm_sk = {r for r in expected_rows[: len(ours)] if abs(sk[r] - boundary) > 1e-9}
        assert firm_ours == firm_sk, f"neighbours differ from scikit-learn: {sorted(firm_ours ^ firm_sk)}"

    columns = cosine_similarity(matrix.T.tocsr())
    items = model["item_knn"]
    for j in range(n_features):
        for p in range(items["indptr"][j], items["indptr"][j + 1]):
            worst = max(worst, abs(items["values"][p] - float(columns[j, items["indices"][p]])))
    assert worst <= 1e-12, f"reference differs from scikit-learn by {worst}"
    return worst
