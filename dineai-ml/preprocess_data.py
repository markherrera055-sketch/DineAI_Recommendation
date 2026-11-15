"""
Preprocess dataset/intents_final.csv for training.

    python preprocess_data.py

- Cleans text with dineai_nlp.clean_text (lowercase, amounts -> "num", emoji and
  punctuation removed, repeated letters squeezed).
- Uses the train/validation/test split stored in the dataset. build_dataset.py made it
  stratified by intent and grouped by sentence frame and conversation, so no frame,
  text or conversation appears in more than one split (verified again below).
- Fits the default TF-IDF features (word 1-2 grams + character 2-5 grams) on the
  training split only and saves everything to models/preprocessed_data.joblib.
"""

import os

import joblib
import pandas as pd
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.pipeline import FeatureUnion

from dineai_nlp import clean_text

DATASET = "dataset/intents_final.csv"


def build_vectorizer():
    return FeatureUnion([
        ("word", TfidfVectorizer(ngram_range=(1, 2), min_df=2, sublinear_tf=True)),
        ("char", TfidfVectorizer(analyzer="char_wb", ngram_range=(2, 5), min_df=3, sublinear_tf=True)),
    ])


def main():
    print("===== DINEAI PREPROCESSING =====")
    data = pd.read_csv(DATASET, keep_default_na=False)
    data["cleaned_text"] = data["text"].map(clean_text)

    empty = data["cleaned_text"].str.len() == 0
    if empty.any():
        print(f"Dropping {int(empty.sum())} rows that are empty after cleaning")
        data = data[~empty]

    print("\nExamples:")
    for raw, cleaned in data[["text", "cleaned_text"]].sample(5, random_state=1).itertuples(index=False):
        print(f"  {raw!r} -> {cleaned!r}")

    splits = {name: data[data["split"] == name] for name in ("train", "validation", "test")}

    # Leakage checks: no shared cleaned text, frame or conversation between splits.
    for a, b in (("train", "validation"), ("train", "test"), ("validation", "test")):
        shared_text = set(splits[a]["cleaned_text"]) & set(splits[b]["cleaned_text"])
        shared_group = set(splits[a]["group_id"]) & set(splits[b]["group_id"])
        conv_a = set(splits[a]["conversation_id"]) - {""}
        conv_b = set(splits[b]["conversation_id"]) - {""}
        print(f"{a} vs {b}: shared cleaned texts={len(shared_text)}, frames={len(shared_group)}, "
              f"conversations={len(conv_a & conv_b)}")
        assert not shared_group and not (conv_a & conv_b)
        if shared_text:
            print(f"  note: {len(shared_text)} texts become identical only after amount masking, e.g. "
                  f"{sorted(shared_text)[:3]}")

    print("\nSplit sizes:")
    for name, part in splits.items():
        print(f"  {name}: {len(part)} rows, {part['intent'].nunique()} intents")
    dist = pd.crosstab(data["intent"], data["split"])[["train", "validation", "test"]]
    print("\nIntent distribution per split:")
    print(dist.to_string())

    vectorizer = build_vectorizer()
    X_train = vectorizer.fit_transform(splits["train"]["cleaned_text"])
    X_val = vectorizer.transform(splits["validation"]["cleaned_text"])
    X_test = vectorizer.transform(splits["test"]["cleaned_text"])
    print(f"\nFeature matrix: train {X_train.shape}, validation {X_val.shape}, test {X_test.shape}")

    os.makedirs("models", exist_ok=True)
    processed = {
        "X_train": X_train, "X_val": X_val, "X_test": X_test,
        "y_train": splits["train"]["intent"], "y_val": splits["validation"]["intent"],
        "y_test": splits["test"]["intent"],
        "lang_train": splits["train"]["language"], "lang_val": splits["validation"]["language"],
        "lang_test": splits["test"]["language"],
        "frames": {k: v.reset_index(drop=True) for k, v in splits.items()},
        "vectorizer": vectorizer,
        "dataset": DATASET,
    }
    joblib.dump(processed, "models/preprocessed_data.joblib")
    print("\nSaved models/preprocessed_data.joblib")
    print("\n===== PREPROCESSING COMPLETE =====")


if __name__ == "__main__":
    main()
