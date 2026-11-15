"""
Compare the previous DineAI model (v1) with the retrained model (v2) using identical
methodologies.

    python compare_models.py        (after train_model.py)

A. v1's own methodology: random stratified 80/20 split of the original 5,040 rows.
   This reproduces the 99.40% that v1 reported.
B. The same v1 recipe and original data, but with a split grouped by sentence frame
   (near-identical legacy frames kept on one side). The gap between A and B is how
   much of v1's score came from near-duplicate leakage.
C. The new dataset and grouped split, with v1's recipe and v2's pipeline each trained
   on train + validation and tested on the same held-out test split
   (from reports/training_results.json).
D. The independent hand-written benchmark (benchmark/customer_messages.csv), never
   used for training or model selection. The deployed v1 model and the deployed v2
   model are both scored. v1 only knows 7 intents, so it is also scored on the subset
   whose gold intent exists in v1's label set. "Unseen" = messages that appear in
   neither training dataset.
"""

import json
import random

import joblib
import pandas as pd
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.metrics import accuracy_score, f1_score
from sklearn.model_selection import train_test_split
from sklearn.naive_bayes import MultinomialNB

import build_dataset as B
from dineai_nlp import EntityExtractor, clean_text, dedupe_key, legacy_clean_text

CLEANERS = {"clean_text": clean_text, "legacy_clean_text": legacy_clean_text}


def v1_recipe():
    return TfidfVectorizer(ngram_range=(1, 2), max_features=10000, min_df=2, sublinear_tf=True), MultinomialNB(alpha=0.5)


def score(y, p, labels=None):
    return {"rows": int(len(y)), "accuracy": round(accuracy_score(y, p), 4),
            "macro_f1": round(f1_score(y, p, average="macro", labels=labels, zero_division=0), 4)}


def main():
    out = {}
    original = pd.read_csv("dataset/intents_original.csv", encoding="utf-8-sig")
    original["clean"] = original["text"].map(legacy_clean_text)

    # A. v1 methodology
    tr, te = train_test_split(original, test_size=0.2, random_state=42,
                              stratify=original["intent"] + "_" + original["language"])
    vec, clf = v1_recipe()
    clf.fit(vec.fit_transform(tr["clean"]), tr["intent"])
    out["A_v1_random_split_original_data"] = score(te["intent"], clf.predict(vec.transform(te["clean"])))

    # B. same recipe and data, grouped split
    groups = B.legacy_groups(original)
    items = [{"id": g, "intent": original.loc[groups == g, "intent"].iloc[0], "size": int((groups == g).sum())}
             for g in groups.unique()]
    split = B.assign_splits(items, key=lambda x: x["intent"], weight=lambda x: x["size"], r=random.Random(B.SEED))
    original["split"] = groups.map(split)
    tr = original[original["split"] != "test"]
    te = original[original["split"] == "test"]
    vec, clf = v1_recipe()
    clf.fit(vec.fit_transform(tr["clean"]), tr["intent"])
    out["B_v1_grouped_split_original_data"] = score(te["intent"], clf.predict(vec.transform(te["clean"])))

    # C. new data, same split, both recipes
    training = json.load(open("reports/training_results.json", encoding="utf-8"))
    out["C_new_data_grouped_split"] = {
        "v1_recipe": {k: training["test"][training["v1_config"]][k] for k in ("accuracy", "macro_f1")},
        "v2_pipeline": {k: training["test"][training["selected"]][k] for k in ("accuracy", "macro_f1")},
        "v2_pipeline_name": training["selected"],
    }

    # D. independent benchmark
    bench = pd.read_csv("benchmark/customer_messages.csv")
    final = pd.read_csv("dataset/intents_final.csv", keep_default_na=False)
    seen_new = set(final["text"].map(dedupe_key)) | {B.canonical_key(t, i) for t, i in zip(final["text"], final["intent"])}
    seen_old = set(original["text"].map(dedupe_key))
    bench["seen_by_v2"] = [dedupe_key(t) in seen_new or B.canonical_key(t, i) in seen_new
                           for t, i in zip(bench["text"], bench["intent"])]
    bench["seen_by_v1"] = bench["text"].map(dedupe_key).isin(seen_old)
    bench["unseen"] = ~bench["seen_by_v1"] & ~bench["seen_by_v2"]

    models = {
        "v1 (deployed, 7 intents)": joblib.load("models/baseline_v1/dineai_intent_model.joblib"),
        "v2 (deployed, 21 intents)": joblib.load("models/dineai_intent_model.joblib"),
    }
    v1_labels = set(models["v1 (deployed, 7 intents)"]["model"].classes_)
    for name, saved in models.items():
        cleaner = CLEANERS[saved.get("cleaner", "legacy_clean_text")]
        bench[name] = saved["model"].predict(saved["vectorizer"].transform(bench["text"].map(cleaner)))

    subsets = {
        "all": bench.index == bench.index,
        "unseen": bench["unseen"],
        "v1_label_set": bench["intent"].isin(v1_labels),
        "v1_label_set_unseen": bench["intent"].isin(v1_labels) & bench["unseen"],
    }
    out["D_benchmark"] = {
        "messages": int(len(bench)), "unseen_messages": int(bench["unseen"].sum()),
        "v1_label_set": sorted(v1_labels),
        # On the v1-label subsets, macro-F1 averages over v1's 7 labels only (a v2
        # prediction outside them still counts as an error in accuracy).
        "scores": {sub: {name: score(bench.loc[m, "intent"], bench.loc[m, name],
                                     labels=sorted(v1_labels) if sub.startswith("v1_label_set") else None)
                         for name in models}
                   for sub, m in subsets.items()},
        "per_language_unseen": {},
    }
    from dineai_nlp import detect_language
    bench["language"] = bench["text"].map(detect_language)
    for lang, g in bench[bench["unseen"]].groupby("language"):
        out["D_benchmark"]["per_language_unseen"][lang] = {name: score(g["intent"], g[name]) for name in models}

    # Entities on the benchmark (v1 had no entity extraction).
    ex = EntityExtractor()
    fields = ["municipality", "outside_area", "open_now", "max_price", "min_price", "food_categories", "cuisines",
              "dietary"]
    tp = fp = fn = 0
    exact = 0
    per_field = {f: [0, 0, 0] for f in fields}
    for text, gold_json in zip(bench["text"], bench["expected_entities"]):
        gold = json.loads(gold_json)
        pred = ex.extract(text).as_dict()
        pred["dietary"] = sorted(set(pred.get("dietary", []) + pred.get("unsupported_dietary", []))
                                 - {"for_sharing", "kid_friendly"})
        ok = True
        for f in fields:
            g = gold.get(f)
            p = pred.get(f)
            gs = set(g) if isinstance(g, list) else ({g} if g not in (None, False) else set())
            ps = set(p) if isinstance(p, list) else ({p} if p not in (None, False, []) else set())
            per_field[f][0] += len(gs & ps)
            per_field[f][1] += len(ps - gs)
            per_field[f][2] += len(gs - ps)
            ok &= gs == ps
        exact += ok
    out["D_benchmark"]["entities"] = {
        "messages_with_all_entities_exact": f"{exact}/{len(bench)}",
        "per_field": {f: {"precision": round(t / (t + p_), 3) if t + p_ else None,
                          "recall": round(t / (t + n_), 3) if t + n_ else None, "gold_values": t + n_}
                      for f, (t, p_, n_) in per_field.items()},
    }

    bench.to_csv("reports/benchmark_predictions.csv", index=False, encoding="utf-8")
    with open("reports/model_comparison.json", "w", encoding="utf-8") as f:
        json.dump(out, f, indent=2)
    print(json.dumps(out, indent=2))


if __name__ == "__main__":
    main()
