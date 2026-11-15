"""
Validate dataset/intents_final.csv (or a path given as the first argument).

    python validate_dataset.py [path]

Exits with status 1 when a check fails.
"""

import sys

import pandas as pd

from build_dataset import COLUMNS, TARGETS, canonical_key
from dineai_nlp import dedupe_key

path = sys.argv[1] if len(sys.argv) > 1 else "dataset/intents_final.csv"
data = pd.read_csv(path, keep_default_na=False)
failures = []


def check(name, ok, detail=""):
    print(f"[{'PASS' if ok else 'FAIL'}] {name}{(' - ' + str(detail)) if detail else ''}")
    if not ok:
        failures.append(name)


print(f"===== DINEAI DATASET VALIDATION: {path} =====")
print("Total records:", len(data))
check("columns", list(data.columns) == COLUMNS, list(data.columns))
check("no missing text/intent/language", not (data[["text", "intent", "language"]] == "").any().any())
check("no empty or 1-character messages", (data["text"].str.strip().str.len() >= 2).all())
check("known intents only", set(data["intent"]) <= set(TARGETS), set(data["intent"]) - set(TARGETS))
check("all intents present", set(TARGETS) <= set(data["intent"]), set(TARGETS) - set(data["intent"]))
check("languages", set(data["language"]) <= {"English", "Tagalog", "Taglish"}, sorted(set(data["language"])))
check("splits", set(data["split"]) == {"train", "validation", "test"})
check("no exact duplicates (case/punctuation-insensitive)", not data["text"].map(dedupe_key).duplicated().any(),
      int(data["text"].map(dedupe_key).duplicated().sum()))
keys = [canonical_key(t, i) for t, i in zip(data["text"], data["intent"])]
check("no near-duplicates", not pd.Series(keys).duplicated().any(), int(pd.Series(keys).duplicated().sum()))

conv = data[data["conversation_id"] != ""]
turns_ok = conv.groupby("conversation_id")["turn"].apply(
    lambda t: sorted(t.astype(int).tolist()) == list(range(1, len(t) + 1))).all()
check("conversation turns numbered 1..n", bool(turns_ok))
check("conversations have 2+ turns", bool((conv.groupby("conversation_id").size() >= 2).all()))
check("each conversation in one split", bool((conv.groupby("conversation_id")["split"].nunique() == 1).all()))
check("each sentence frame in one split", bool((data.groupby("group_id")["split"].nunique() == 1).all()))

print("\nIntent distribution:")
print(data["intent"].value_counts().to_string())
print("\nLanguage distribution:")
print(data["language"].value_counts().to_string())
print("\nSplit distribution:")
print(data["split"].value_counts().to_string())
print(f"\nConversations: {conv['conversation_id'].nunique()} ({len(conv)} turns)")

print("\n===== VALIDATION", "FAILED: " + ", ".join(failures) if failures else "PASSED", "=====")
sys.exit(1 if failures else 0)
