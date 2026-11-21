"""
SYNTHETIC datasets for AUTOMATED TESTS ONLY (decision D4).

Generated customers with made-up taste groups, written in the exact format of
`php artisan dineai:knn:export-dataset`. Every dataset is stamped "synthetic": true: training
needs --allow-synthetic, the bundle carries the flag, and Laravel refuses to install it outside
the testing environment. Nothing produced from this data is a measure of real performance.

Pseudonyms use TEST_PSEUDONYM_KEY (the same value as DINEAI_KNN_PSEUDONYM_KEY in phpunit.xml),
so Laravel tests can recognise "their own" synthetic customer by user id.
"""

from __future__ import annotations

import csv
import hashlib
import hmac
import io
import json
import random
from datetime import datetime, timedelta, timezone
from pathlib import Path

TEST_PSEUDONYM_KEY = "dineai-test-only-knn-pseudonym-key-not-a-secret-0000"
MUNICIPALITIES = ["bansud", "bongabong", "gloria", "pinamalayan", "roxas"]
SETTINGS = {
    "half_life_days": 30.0,
    "min_score": 0.05,
    "weights": {"search": 1.0, "menu_item_view": 2.0, "recommendation_dish_click": 3.0, "recommendation_click": 3.0,
                "restaurant_view": 2.0, "restaurant_menu_view": 1.0, "restaurant_link_click": 3.0, "favorite_added": 5.0,
                "favorite_removed": -5.0, "location_search": 1.0, "location_browse": 1.0, "map_interaction": 1.0},
    "spread": {"restaurant": 0.5, "municipality": 0.5},
    "search_daily_cap": 3,
}


def pseudonym(user_id: int, key: str = TEST_PSEUDONYM_KEY) -> str:
    return hmac.new(key.encode(), f"user:{user_id}".encode(), hashlib.sha256).hexdigest()[:32]


def key_id(key: str = TEST_PSEUDONYM_KEY) -> str:
    return hmac.new(key.encode(), b"dineai-knn-key-id", hashlib.sha256).hexdigest()[:12]


def generate(out: str | Path, users: int = 60, groups: int = 4, restaurants: int = 16, days: int = 120,
             events_per_user: tuple[int, int] = (10, 24), seed: int = 7,
             end: datetime = datetime(2026, 6, 1, tzinfo=timezone.utc)) -> Path:
    rng = random.Random(seed)
    out = Path(out)
    out.mkdir(parents=True, exist_ok=True)

    catalog = {"restaurants": [], "menu_items": [], "municipalities": MUNICIPALITIES}
    dishes_of: dict[int, list[tuple[int, int]]] = {}
    dish_id = 100
    for rid in range(1, restaurants + 1):
        categories = sorted(rng.sample(range(1, 13), k=rng.randint(1, 2)))
        catalog["restaurants"].append({"id": rid, "municipality": MUNICIPALITIES[rid % len(MUNICIPALITIES)],
                                       "listed": rid != restaurants, "categories": categories})
        dishes_of[rid] = []
        for _ in range(3):
            dish_id += 1
            category = rng.choice(categories)
            catalog["menu_items"].append({"id": dish_id, "restaurant_id": rid, "food_category_id": category, "available": True})
            dishes_of[rid].append((dish_id, category))
    restaurant = {r["id"]: r for r in catalog["restaurants"]}

    # Each taste group mostly visits its own quarter of the restaurants.
    group_restaurants = {g: [rid for rid in range(1, restaurants + 1) if (rid - 1) % groups == g] for g in range(groups)}

    rows = []
    start = end - timedelta(days=days)
    seq = 0
    for uid in range(1, users + 1):
        group = uid % groups
        user = pseudonym(uid)
        n = rng.randint(*events_per_user)
        times = sorted(start + timedelta(seconds=rng.randint(0, days * 86400 - 1)) for _ in range(n))
        for at in times:
            own = rng.random() < 0.85
            rid = rng.choice(group_restaurants[group] if own else list(range(1, restaurants + 1)))
            r = restaurant[rid]
            kind = rng.choices(["restaurant_view", "menu_item_click", "favorite_added", "search"], weights=[5, 4, 1, 2])[0]
            seq += 1
            hour = at.replace(minute=0, second=0, microsecond=0).strftime("%Y-%m-%dT%H:%M:%SZ")
            w = SETTINGS["weights"]
            contributions = []
            if kind == "search":
                contributions.append(("category", str(rng.choice(r["categories"])), w["search"]))
            elif kind == "menu_item_click":
                dish, category = rng.choice(dishes_of[rid])
                weight = w["recommendation_dish_click"] if rng.random() < 0.4 else w["menu_item_view"]
                contributions += [("menu_item", str(dish), weight), ("category", str(category), weight),
                                  ("restaurant", str(rid), weight * 0.5), ("municipality", r["municipality"], weight * 0.5)]
            else:
                weight = w[kind]
                contributions.append(("restaurant", str(rid), weight))
                contributions += [("category", str(c), weight / len(r["categories"])) for c in r["categories"]]
                contributions.append(("municipality", r["municipality"], weight * 0.5))
            for dimension, subject, delta in contributions:
                rows.append([seq, user, hour, kind, dimension, subject, delta])

    rows.sort(key=lambda row: (row[2], row[0]))
    buffer = io.StringIO()
    writer = csv.writer(buffer, lineterminator="\n")
    writer.writerow(["seq", "user", "hour", "type", "dimension", "subject", "delta"])
    for row in rows:
        writer.writerow([row[0], row[1], row[2], row[3], row[4], row[5], repr(float(row[6]))])
    events = buffer.getvalue().encode("utf-8")
    catalog_raw = (json.dumps(catalog, indent=2) + "\n").encode("utf-8")
    (out / "events.csv").write_bytes(events)
    (out / "catalog.json").write_bytes(catalog_raw)
    manifest = {
        "format": "dineai-knn-dataset",
        "format_version": 1,
        "exported_at": end.strftime("%Y-%m-%dT%H:%M:%S+00:00"),
        "timezone": "UTC",
        "synthetic": True,
        "note": "SYNTHETIC TEST DATA - generated by dineai-ml/recommender/synthetic.py, not real customers",
        "pseudonym_key_id": key_id(),
        "settings": SETTINGS,
        "counts": {"customers": users, "events": seq, "contributions": len(rows)},
        "files": {name: {"sha256": hashlib.sha256(raw).hexdigest(), "bytes": len(raw)}
                  for name, raw in (("events.csv", events), ("catalog.json", catalog_raw))},
    }
    (out / "manifest.json").write_bytes((json.dumps(manifest, indent=2) + "\n").encode("utf-8"))  # LF on every OS
    return out
