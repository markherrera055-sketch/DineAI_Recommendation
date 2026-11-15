"""
Audit dataset/intents_final.csv for label errors and entity-extraction mismatches.

    python audit_dataset.py

1. Label audit: 5-fold cross-validation grouped by sentence frame (so a row is never
   judged by a model that saw its own frame). Rows whose out-of-fold prediction
   disagrees with their label at >= 0.80 probability are written to
   reports/label_audit.csv for manual review.
2. Entity audit: for generated rows, the extractor's output on the full sentence is
   compared with the slot values that were actually inserted (the "entities" column).
   Mismatches go to reports/entity_audit.csv; per-field precision/recall go to
   reports/entity_audit.json.
"""

import json

import numpy as np
import pandas as pd
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.linear_model import LogisticRegression
from sklearn.model_selection import StratifiedGroupKFold
from sklearn.pipeline import FeatureUnion, make_pipeline

import dataset_templates as T
from dineai_nlp import EntityExtractor, clean_text

data = pd.read_csv("dataset/intents_final.csv", keep_default_na=False)

# ------------------------------------------------------------------ label audit
features = FeatureUnion([
    ("word", TfidfVectorizer(ngram_range=(1, 2), min_df=2, sublinear_tf=True)),
    ("char", TfidfVectorizer(analyzer="char_wb", ngram_range=(2, 5), min_df=3, sublinear_tf=True)),
])
model = make_pipeline(features, LogisticRegression(C=10, max_iter=3000))
X = data["text"].map(clean_text)
y = data["intent"]
oof = np.empty(len(data), dtype=object)
oof_p = np.zeros(len(data))
for train_idx, test_idx in StratifiedGroupKFold(n_splits=5, shuffle=True, random_state=7).split(X, y, data["group_id"]):
    model.fit(X.iloc[train_idx], y.iloc[train_idx])
    proba = model.predict_proba(X.iloc[test_idx])
    oof[test_idx] = model.classes_[proba.argmax(1)]
    oof_p[test_idx] = proba.max(1)

data["oof_pred"] = oof
data["oof_conf"] = oof_p
suspect = data[(data["oof_pred"] != data["intent"]) & (data["oof_conf"] >= 0.80)]
suspect.sort_values("oof_conf", ascending=False)[
    ["text", "intent", "oof_pred", "oof_conf", "source", "group_id"]].to_csv(
    "reports/label_audit.csv", index=False, encoding="utf-8")
print(f"Out-of-fold accuracy (grouped 5-fold): {(data['oof_pred'] == data['intent']).mean():.4f}")
print(f"Confident disagreements (>=0.80): {len(suspect)}")
print(suspect.groupby(["intent", "oof_pred"]).size().sort_values(ascending=False).head(15).to_string())

# ------------------------------------------------------------------ entity audit
extractor = EntityExtractor(T.RESTAURANTS)
gen = data[data["source"] != "legacy"].copy()
fields = ["municipality", "max_price", "min_price", "food_categories", "cuisines", "dietary", "restaurants"]
counts = {f: {"tp": 0, "fp": 0, "fn": 0} for f in fields}
rows = []


def as_set(field, value):
    if value in (None, "", [], False):
        return set()
    if isinstance(value, list):
        return set(value)
    return {value}


for r in gen.itertuples():
    gold = json.loads(r.entities or "{}")
    pred = extractor.extract(r.text).as_dict()
    pred["dietary"] = sorted(set(pred.get("dietary", []) + pred.get("unsupported_dietary", []))
                             - {"for_sharing", "kid_friendly"})
    bad = []
    for f in fields:
        g, p = as_set(f, gold.get(f)), as_set(f, pred.get(f))
        counts[f]["tp"] += len(g & p)
        counts[f]["fp"] += len(p - g)
        counts[f]["fn"] += len(g - p)
        if g != p:
            bad.append(f"{f}: gold={sorted(g)} pred={sorted(p)}")
    if bad:
        rows.append({"text": r.text, "intent": r.intent, "mismatch": " | ".join(bad)})

summary = {}
for f, c in counts.items():
    prec = c["tp"] / (c["tp"] + c["fp"]) if c["tp"] + c["fp"] else 1.0
    rec = c["tp"] / (c["tp"] + c["fn"]) if c["tp"] + c["fn"] else 1.0
    summary[f] = {"precision": round(prec, 4), "recall": round(rec, 4), "gold_values": c["tp"] + c["fn"]}
summary["rows_checked"] = int(len(gen))
summary["rows_with_any_mismatch"] = len(rows)
pd.DataFrame(rows).to_csv("reports/entity_audit.csv", index=False, encoding="utf-8")
with open("reports/entity_audit.json", "w", encoding="utf-8") as f:
    json.dump(summary, f, indent=2)
print(json.dumps(summary, indent=2))
