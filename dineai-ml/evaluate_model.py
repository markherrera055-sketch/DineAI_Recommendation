"""
Evaluate the DineAI intent classifier.

    python evaluate_model.py        (run preprocess_data.py and train_model.py first)

Test-split metrics use models/dineai_intent_model_eval.joblib, the model trained
WITHOUT the test split. (The deployment model was refit on all data, so scoring it
on the test split would be leakage.)

Reports: accuracy, macro/weighted precision, recall and F1, a per-intent
classification report, the confusion matrix, per-language and per-source scores,
accuracy on conversation follow-up turns, the most confused intent pairs, and the
effect of the confidence threshold. Everything is written to reports/evaluation.json
and reports/confusion_matrix.csv.
"""

import json

import joblib
import numpy as np
import pandas as pd
from sklearn.metrics import (
    accuracy_score,
    classification_report,
    confusion_matrix,
    precision_recall_fscore_support,
)

from dineai_nlp import clean_text, legacy_clean_text

CLEANERS = {"clean_text": clean_text, "legacy_clean_text": legacy_clean_text}


def summary(y_true, y_pred):
    p, r, f, _ = precision_recall_fscore_support(y_true, y_pred, average="macro", zero_division=0)
    wp, wr, wf, _ = precision_recall_fscore_support(y_true, y_pred, average="weighted", zero_division=0)
    return {"rows": int(len(y_true)), "accuracy": round(accuracy_score(y_true, y_pred), 4),
            "macro_precision": round(p, 4), "macro_recall": round(r, 4), "macro_f1": round(f, 4),
            "weighted_precision": round(wp, 4), "weighted_recall": round(wr, 4), "weighted_f1": round(wf, 4)}


def main():
    print("===== DINEAI MODEL EVALUATION =====")
    saved = joblib.load("models/dineai_intent_model_eval.joblib")
    model, vectorizer = saved["model"], saved["vectorizer"]
    cleaner = CLEANERS[saved["cleaner"]]
    threshold = saved["confidence_threshold"]
    print(f"Model: {saved['pipeline']}  (trained on {saved['trained_on']})")

    test = joblib.load("models/preprocessed_data.joblib")["frames"]["test"].copy()
    proba = model.predict_proba(vectorizer.transform(test["text"].map(cleaner)))
    test["predicted"] = model.classes_[proba.argmax(1)]
    test["confidence"] = proba.max(1)
    y, pred = test["intent"], test["predicted"]
    labels = sorted(model.classes_)

    overall = summary(y, pred)
    print("\n===== OVERALL (held-out test split) =====")
    for k, v in overall.items():
        print(f"{k:20s} {v}")

    print("\n===== CLASSIFICATION REPORT =====")
    print(classification_report(y, pred, labels=labels, zero_division=0, digits=3))
    per_intent = classification_report(y, pred, labels=labels, zero_division=0, output_dict=True)

    matrix = confusion_matrix(y, pred, labels=labels)
    cm = pd.DataFrame(matrix, index=labels, columns=labels)
    cm.to_csv("reports/confusion_matrix.csv", encoding="utf-8")
    print("Confusion matrix saved to reports/confusion_matrix.csv (rows = actual, columns = predicted)")

    pairs = [(labels[i], labels[j], int(matrix[i, j])) for i in range(len(labels)) for j in range(len(labels))
             if i != j and matrix[i, j] > 0]
    pairs.sort(key=lambda t: -t[2])
    print("\n===== MOST CONFUSED PAIRS (actual -> predicted) =====")
    for a, b, n in pairs[:12]:
        examples = test[(y == a) & (pred == b)]["text"].head(2).tolist()
        print(f"{n:4d}  {a} -> {b}   e.g. {examples}")

    by_language = {lang: summary(g["intent"], g["predicted"]) for lang, g in test.groupby("language")}
    by_source = {src: summary(g["intent"], g["predicted"]) for src, g in test.groupby("source")}
    turns = test[test["conversation_id"] != ""]
    follow_ups = turns[turns["turn"].astype(int) >= 2]
    by_turn = {"first_turns": summary(turns[turns["turn"].astype(int) == 1]["intent"],
                                      turns[turns["turn"].astype(int) == 1]["predicted"]),
               "follow_up_turns": summary(follow_ups["intent"], follow_ups["predicted"])}
    print("\n===== BY LANGUAGE =====")
    for k, v in by_language.items():
        print(f"{k:10s} rows={v['rows']:5d} acc={v['accuracy']:.4f} macro-F1={v['macro_f1']:.4f}")
    print("\n===== BY SOURCE =====")
    for k, v in by_source.items():
        print(f"{k:24s} rows={v['rows']:5d} acc={v['accuracy']:.4f} macro-F1={v['macro_f1']:.4f}")
    print("\n===== CONVERSATION TURNS =====")
    for k, v in by_turn.items():
        print(f"{k:16s} rows={v['rows']:5d} acc={v['accuracy']:.4f}")

    accepted = test["confidence"] >= threshold
    threshold_effect = {
        "threshold": threshold,
        "coverage": round(float(accepted.mean()), 4),
        "accuracy_when_answered": round(float((pred[accepted] == y[accepted]).mean()), 4),
        "share_of_errors_caught_as_unknown": round(float(((pred != y) & ~accepted).sum() / max(1, (pred != y).sum())), 4),
    }
    print("\n===== CONFIDENCE THRESHOLD =====")
    print(threshold_effect)

    with open("reports/evaluation.json", "w", encoding="utf-8") as f:
        json.dump({"model": saved["pipeline"], "overall": overall,
                   "per_intent": {k: {m: round(v, 4) for m, v in per_intent[k].items()} for k in labels},
                   "by_language": by_language, "by_source": by_source, "conversation_turns": by_turn,
                   "most_confused": [{"actual": a, "predicted": b, "count": n} for a, b, n in pairs[:15]],
                   "threshold": threshold_effect}, f, indent=2)
    test[test["predicted"] != test["intent"]][["text", "intent", "predicted", "confidence", "language", "source"]] \
        .to_csv("reports/test_errors.csv", index=False, encoding="utf-8")
    print("\nSaved reports/evaluation.json and reports/test_errors.csv")
    print("\n===== EVALUATION COMPLETE =====")


if __name__ == "__main__":
    main()
