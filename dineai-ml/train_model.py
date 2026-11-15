"""
Train the DineAI intent classifier.

    python train_model.py        (run preprocess_data.py first)

1. Candidate pipelines are trained on the TRAIN split and compared on the VALIDATION
   split by macro-F1. Candidate "v1_config" is the previous model's exact recipe
   (lowercase-only cleaning, word 1-2 gram TF-IDF, MultinomialNB alpha=0.5), so the old
   approach is measured with the same data and methodology as the new ones.
2. The confidence threshold for "unknown" is chosen on the validation split.
3. The selected pipeline is refit on TRAIN + VALIDATION and evaluated once on TEST,
   which no selection step has seen. The v1 recipe gets the identical treatment. This
   model is saved as models/dineai_intent_model_eval.joblib and is the ONLY model ever
   scored on the test split.
4. The deployment model, models/dineai_intent_model.joblib, is the same pipeline refit
   on ALL splits (so it also learns the sentence frames held out for testing). Its
   quality is the test score of step 3; it must never be scored on the test split.
   Both files use the {"model", "vectorizer", ...} keys predict.py already used.
"""

import json
import os
import time

import joblib
import numpy as np
import pandas as pd
from sklearn.calibration import CalibratedClassifierCV
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, classification_report, f1_score, precision_recall_fscore_support
from sklearn.naive_bayes import MultinomialNB
from sklearn.pipeline import FeatureUnion
from sklearn.svm import LinearSVC

from dineai_nlp import clean_text, legacy_clean_text


def word_features(max_features=None):
    return TfidfVectorizer(ngram_range=(1, 2), min_df=2, sublinear_tf=True, max_features=max_features)


def word_char_features():
    return FeatureUnion([
        ("word", TfidfVectorizer(ngram_range=(1, 2), min_df=2, sublinear_tf=True)),
        ("char", TfidfVectorizer(analyzer="char_wb", ngram_range=(2, 5), min_df=3, sublinear_tf=True)),
    ])


CANDIDATES = {
    # name: (cleaner, feature factory, classifier factory)
    "v1_config (word tfidf + MultinomialNB a=0.5, v1 cleaning)":
        (legacy_clean_text, lambda: word_features(10000), lambda: MultinomialNB(alpha=0.5)),
    "word tfidf + MultinomialNB a=0.1":
        (clean_text, word_features, lambda: MultinomialNB(alpha=0.1)),
    "word+char tfidf + MultinomialNB a=0.05":
        (clean_text, word_char_features, lambda: MultinomialNB(alpha=0.05)),
    "word+char tfidf + LogisticRegression C=10":
        (clean_text, word_char_features, lambda: LogisticRegression(C=10, max_iter=4000)),
    "word+char tfidf + LogisticRegression C=30":
        (clean_text, word_char_features, lambda: LogisticRegression(C=30, max_iter=4000)),
    "word+char tfidf + LogisticRegression C=10 balanced":
        (clean_text, word_char_features, lambda: LogisticRegression(C=10, max_iter=4000, class_weight="balanced")),
    "word+char tfidf + calibrated LinearSVC C=0.5":
        (clean_text, word_char_features,
         lambda: CalibratedClassifierCV(LinearSVC(C=0.5, class_weight="balanced"), cv=3)),
}
V1 = next(iter(CANDIDATES))


def fit(name, train_text, y):
    cleaner, features, classifier = CANDIDATES[name]
    vec = features()
    X = vec.fit_transform(train_text.map(cleaner))
    clf = classifier().fit(X, y)
    return cleaner, vec, clf


def scores(y_true, y_pred):
    p, r, f, _ = precision_recall_fscore_support(y_true, y_pred, average="macro", zero_division=0)
    return {"accuracy": round(accuracy_score(y_true, y_pred), 4), "macro_precision": round(p, 4),
            "macro_recall": round(r, 4), "macro_f1": round(f, 4),
            "weighted_f1": round(f1_score(y_true, y_pred, average="weighted", zero_division=0), 4)}


def choose_threshold(proba, y_true, classes, target_accuracy=0.97):
    """Lowest confidence cut-off whose accepted predictions reach the target accuracy."""
    pred = classes[proba.argmax(1)]
    conf = proba.max(1)
    correct = pred == np.asarray(y_true)
    table = []
    for t in np.round(np.arange(0.20, 0.96, 0.05), 2):
        keep = conf >= t
        table.append({"threshold": float(t), "coverage": round(float(keep.mean()), 4),
                      "accepted_accuracy": round(float(correct[keep].mean()) if keep.any() else 1.0, 4)})
    chosen = next((row for row in table if row["accepted_accuracy"] >= target_accuracy), table[-1])
    return chosen["threshold"], table


def main():
    print("===== DINEAI MODEL TRAINING =====")
    data = joblib.load("models/preprocessed_data.joblib")
    frames = data["frames"]
    train, val, test = frames["train"], frames["validation"], frames["test"]
    print(f"train={len(train)} validation={len(val)} test={len(test)}")

    # 1. model selection on validation
    selection = []
    for name in CANDIDATES:
        start = time.time()
        cleaner, vec, clf = fit(name, train["text"], train["intent"])
        pred = clf.predict(vec.transform(val["text"].map(cleaner)))
        row = {"candidate": name, **scores(val["intent"], pred), "seconds": round(time.time() - start, 1)}
        selection.append(row)
        print(f"  {name:62s} val acc={row['accuracy']:.4f} macro-F1={row['macro_f1']:.4f} ({row['seconds']}s)")
    best = max(selection, key=lambda r: r["macro_f1"])["candidate"]
    print(f"\nSelected: {best}")

    # 2. threshold on validation (train-only fit of the selected pipeline)
    cleaner, vec, clf = fit(best, train["text"], train["intent"])
    val_proba = clf.predict_proba(vec.transform(val["text"].map(cleaner)))
    threshold, threshold_table = choose_threshold(val_proba, val["intent"], clf.classes_)
    print(f"Confidence threshold (validation, >=97% accepted accuracy): {threshold}")

    # 3. refit on train + validation, evaluate once on test
    train_val = pd.concat([train, val], ignore_index=True)
    results = {}
    final = None
    for name in dict.fromkeys([V1, best]):
        cleaner, vec, clf = fit(name, train_val["text"], train_val["intent"])
        pred = clf.predict(vec.transform(test["text"].map(cleaner)))
        results[name] = {**scores(test["intent"], pred),
                         "per_language": {lang: scores(test.loc[test["language"] == lang, "intent"],
                                                       pred[(test["language"] == lang).to_numpy()])
                                          for lang in sorted(test["language"].unique())}}
        print(f"\nTEST {name}: acc={results[name]['accuracy']:.4f} macro-F1={results[name]['macro_f1']:.4f}")
        if name == best:
            final = (cleaner, vec, clf)
            print(classification_report(test["intent"], pred, zero_division=0, digits=3))

    os.makedirs("models", exist_ok=True)

    def save(path, fitted, trained_on):
        cleaner, vec, clf = fitted
        joblib.dump({
            "model": clf,
            "vectorizer": vec,
            "cleaner": "clean_text" if cleaner is clean_text else "legacy_clean_text",
            "labels": list(clf.classes_),
            "confidence_threshold": threshold,
            "pipeline": best,
            "trained_on": trained_on,
            "held_out_test_metrics": results[best],
        }, path)

    save("models/dineai_intent_model_eval.joblib", final, "train+validation splits (test held out)")
    everything = pd.concat([train, val, test], ignore_index=True)
    save("models/dineai_intent_model.joblib", fit(best, everything["text"], everything["intent"]),
         "all splits of dataset/intents_final.csv (deployment)")

    os.makedirs("reports", exist_ok=True)
    with open("reports/training_results.json", "w", encoding="utf-8") as f:
        json.dump({"selection_on_validation": selection, "selected": best, "v1_config": V1,
                   "confidence_threshold": threshold, "threshold_table_validation": threshold_table,
                   "test": results}, f, indent=2)
    print("\nSaved models/dineai_intent_model_eval.joblib (test held out), "
          "models/dineai_intent_model.joblib (deployment, all data) and reports/training_results.json")
    print("\n===== TRAINING COMPLETE =====")


if __name__ == "__main__":
    main()
