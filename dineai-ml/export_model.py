"""
Export the deployed DineAI intent model for PHP inference inside Laravel, without changing it.

    venv\\Scripts\\python export_model.py              (models/dineai_intent_model.joblib)
    venv\\Scripts\\python export_model.py --force      (replace an existing export of the same model)

The joblib file is only read. Nothing is retrained, refitted or rounded: the fitted
parameters are copied bit-for-bit (IEEE-754 float64) into a versioned, checksummed bundle:

    exports/<version>/bundle/   what gets installed on the server
        manifest.json   format, version, source model SHA-256, per-file SHA-256 and sizes
        model.json      classes, confidence threshold, per-fold intercepts and sigmoid calibration
        vocab.json      TF-IDF vocabularies (word 1-2 grams, char_wb 2-5 grams) -> feature index
        weights.bin     per feature: idf, then the LinearSVC weight of every (fold, class), float64 LE
        nlp.json        word lists used by clean_text / detect_language / EntityExtractor
        selftest.json   ~600 messages with Python's exact outputs; the server refuses to activate
                        a bundle whose PHP results differ
    exports/<version>/parity/golden_full.jsonl
                        every dataset + benchmark + edge-case message with Python's exact outputs
                        (used by the Laravel parity tests; not needed on the server)

Before anything is written, a pure-Python implementation that reads ONLY the exported files
must reproduce scikit-learn's predict_proba for every message (same intent and acceptance,
probabilities within 1e-12); otherwise the export stops and nothing is published.

Install on the server with:  php artisan dineai:model:install <path to exports/<version>/bundle>
"""

from __future__ import annotations

import argparse
import hashlib
import json
import math
import os
import platform
import re
import shutil
import struct
import sys
import tempfile
import time
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path

import joblib
import numpy as np
import pandas as pd
import sklearn
from sklearn.calibration import CalibratedClassifierCV
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.pipeline import FeatureUnion
from sklearn.svm import LinearSVC

import dineai_nlp
from service.analyzer import IntentAnalyzer

ML_ROOT = Path(__file__).resolve().parent
FORMAT = "dineai-intent-model"
FORMAT_VERSION = 1
MAX_PROBABILITY_DIFF = 1e-12

# Inputs outside the dataset: other scripts, Unicode edge cases, out-of-domain and unknown
# messages. They make sure the PHP text handling matches Python's character for character.
EDGE_CASES = [
    "", " ", "?", "!!!", ".", "a", "ok", "po", "₱", "₱150", "P150", "php150", "PHP 150", "150", "1,500", "₱1,500.50",
    "under ₱1,500 near me", "below 99.99 pesos", "between 100 and 250 pesos", "100-200 php", "isang daang piso lang",
    "dalawang daan at singkwenta", "one fifty pesos", "budget ko 80", "for 2 people at 7pm", "until 9", "₱5 lang",
    "hiiiiii po 😀", "hellooooo!!!", "Salamaaaat po 🙏🙏", "🍕🍕🍕", "😀", "❤️", "👍🏽", "🇵🇭",
    "Ｆｕｌｌ ｗｉｄｔｈ １５０", "①②③", "x²", "½ order of sisig", "café crème brûlée", "Ñoño's eatery", "PIÑA juice",
    "İstanbul kebab", "STRASSE straße", "ﬁsh ﬂakes", "éclair", "naïve question", "Ελληνικό φαγητό", "日本料理 please",
    "한국 음식", "طعام حلال", "खाना", "tab\tand\nnewline", "nbsp space", "zero​width", "ctrl\x1cchar",
    "line sep", "under_score words", "hyphen-ated mag-korean taga-bansud", "don't im cant doesnt",
    "magkano ang sisig sa Pinamalayan?", "Saan masarap kumain sa Gloria?", "Ano ang bukas pa ngayon malapit dito?",
    "May vegetarian ba kayo? Walang baboy please", "pwede ba mag-dine in for the family", "nagke-crave ako ng samgyup",
    "Recommend affordable chicken meals in Gloria", "What's open now near me?", "Which one is cheaper?",
    "Tell me about the first one", "how much is the halo-halo", "is it spicy?", "not spicy please, mild lang",
    "best rated restaurant in Roxas", "where is it located", "thank you!", "bye", "good morning", "kumusta",
    "Gusto ko ng seafood under 300 sa Bongabong", "cheap coffee in Calapan", "Manila restaurants", "food in Puerto Galera",
    "low sugar dessert for diabetic", "allergic ako sa shrimp", "kid-friendly place for merienda", "pang-barkada platter",
    "asdfghjkl", "qwerty uiop", "lorem ipsum dolor sit amet", "What's the weather in Tokyo?", "who won the game last night",
    "1234567890", "the the the the", "?!?!", "...", "--", "'", "''", "a b c d e f g", "z" * 40,
    "a" * 500, "sisig " * 100, "Sa Roxas naman", "In Gloria.", "Below 150 pesos.", "What about chicken?", "more",
    "ano pa", "yung una", "mas mura", "pinakamalapit", "compare the two", "alin ang mas masarap",
]


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for chunk in iter(lambda: handle.read(1 << 20), b""):
            digest.update(chunk)
    return digest.hexdigest()


def fail(message: str) -> None:
    print(f"\nEXPORT REFUSED: {message}", file=sys.stderr)
    sys.exit(1)


# --------------------------------------------------------------------------------------
# 1. Check the model is exactly the architecture the PHP implementation supports
# --------------------------------------------------------------------------------------

def inspect_model(saved: dict) -> tuple[TfidfVectorizer, TfidfVectorizer, CalibratedClassifierCV]:
    required = {"model", "vectorizer", "cleaner", "labels", "confidence_threshold"}
    if missing := required - set(saved):
        fail(f"model file is missing {sorted(missing)}")
    if saved["cleaner"] != "clean_text":
        fail(f"unsupported cleaner {saved['cleaner']!r} (PHP implements clean_text)")

    union = saved["vectorizer"]
    if not isinstance(union, FeatureUnion) or union.transformer_weights is not None:
        fail("vectorizer must be an unweighted FeatureUnion")
    names = [name for name, _ in union.transformer_list]
    if names != ["word", "char"]:
        fail(f"FeatureUnion must be ['word', 'char'], got {names}")
    word, char = (vec for _, vec in union.transformer_list)

    common = {"lowercase": True, "strip_accents": None, "preprocessor": None, "tokenizer": None, "stop_words": None,
              "sublinear_tf": True, "norm": "l2", "use_idf": True, "binary": False, "token_pattern": r"(?u)\b\w\w+\b",
              "input": "content", "decode_error": "strict", "encoding": "utf-8", "vocabulary": None}
    for label, vec, extra in (("word", word, {"analyzer": "word", "ngram_range": (1, 2)}),
                              ("char", char, {"analyzer": "char_wb", "ngram_range": (2, 5)})):
        if type(vec) is not TfidfVectorizer:
            fail(f"{label} features must be a TfidfVectorizer")
        params = vec.get_params()
        for key, expected in {**common, **extra}.items():
            if params.get(key) != expected:
                fail(f"{label} vectorizer has {key}={params.get(key)!r}, PHP supports {expected!r}")

    clf = saved["model"]
    if type(clf) is not CalibratedClassifierCV or clf.method != "sigmoid":
        fail("classifier must be CalibratedClassifierCV(method='sigmoid')")
    classes = list(clf.classes_)
    if classes != list(saved["labels"]) or len(classes) < 3:
        fail("labels do not match the classifier classes (or fewer than 3 classes)")
    for k, cc in enumerate(clf.calibrated_classifiers_):
        est = cc.estimator
        if type(est) is not LinearSVC or list(est.classes_) != classes:
            fail(f"fold {k}: base estimator must be a LinearSVC trained on all {len(classes)} classes")
        if est.coef_.shape != (len(classes), len(word.vocabulary_) + len(char.vocabulary_)):
            fail(f"fold {k}: unexpected coefficient shape {est.coef_.shape}")
        if len(cc.calibrators) != len(classes) or any(type(c).__name__ != "_SigmoidCalibration" for c in cc.calibrators):
            fail(f"fold {k}: expected one sigmoid calibrator per class")
    return word, char, clf


# --------------------------------------------------------------------------------------
# 2. Pure-Python inference that reads ONLY the exported files (the algorithm PHP implements)
# --------------------------------------------------------------------------------------

class ExportedModel:
    TOKEN = re.compile(r"(?u)\b\w\w+\b")
    WHITESPACE = re.compile(r"\s\s+")

    def __init__(self, bundle: Path):
        model = json.loads((bundle / "model.json").read_text(encoding="utf-8"))
        vocab = json.loads((bundle / "vocab.json").read_text(encoding="utf-8"))
        self.classes = model["classes"]
        self.threshold = model["confidence_threshold"]
        self.folds = model["folds"]
        self.word, self.char = vocab["word"], vocab["char"]
        self.offset = model["features"]["word"]
        self.row = model["weights"]["doubles_per_row"]
        raw = (bundle / "weights.bin").read_bytes()
        self.weights = struct.unpack(f"<{len(raw) // 8}d", raw)

    def _rows(self, counts: Counter, vocab: dict, base: int) -> dict[int, float]:
        values = {}
        for term, count in counts.items():
            j = base + vocab[term]
            values[j] = (1.0 + math.log(count)) * self.weights[j * self.row]
        norm = math.sqrt(sum(v * v for v in values.values()))
        return {j: v / norm for j, v in values.items()} if norm > 0 else {}

    def features(self, cleaned: str) -> dict[int, float]:
        doc = cleaned.lower()
        tokens = self.TOKEN.findall(doc)
        words = Counter(g for g in tokens + [f"{a} {b}" for a, b in zip(tokens, tokens[1:])] if g in self.word)
        grams = []
        for w in self.WHITESPACE.sub(" ", doc).split():
            w = f" {w} "
            for n in range(2, 6):
                offset = 0
                grams.append(w[offset:offset + n])
                while offset + n < len(w):
                    offset += 1
                    grams.append(w[offset:offset + n])
                if offset == 0:
                    break
        chars = Counter(g for g in grams if g in self.char)
        return {**self._rows(words, self.word, 0), **self._rows(chars, self.char, self.offset)}

    def probabilities(self, message: str) -> list[float]:
        x = self.features(dineai_nlp.clean_text(message))
        n = len(self.classes)
        total = [0.0] * n
        for k, fold in enumerate(self.folds):
            p = []
            for c in range(n):
                d = fold["intercept"][c] + sum(v * self.weights[j * self.row + 1 + k * n + c] for j, v in x.items())
                p.append(1.0 / (1.0 + math.exp(fold["a"][c] * d + fold["b"][c])))
            s = sum(p)
            p = [v / s for v in p] if s != 0 else [1.0 / n] * n
            total = [t + v for t, v in zip(total, p)]
        return [t / len(self.folds) for t in total]


# --------------------------------------------------------------------------------------
# 3. Messages and Python's exact outputs
# --------------------------------------------------------------------------------------

def messages() -> list[dict]:
    rows, seen = [], set()

    def add(text, group, language=None, label=None, split=None):
        text = str(text)
        if text in seen:
            return
        seen.add(text)
        rows.append({"text": text, "group": group, "dataset_language": language, "label": label, "split": split})

    data = pd.read_csv(ML_ROOT / "dataset" / "intents_final.csv")
    for r in data.itertuples(index=False):
        add(r.text, "dataset", r.language, r.intent, r.split)
    bench = pd.read_csv(ML_ROOT / "benchmark" / "customer_messages.csv")
    for r in bench.itertuples(index=False):
        add(r.text, "benchmark", None, r.intent, None)
    for text in EDGE_CASES:
        add(text, "edge")
    return rows


def golden_records(analyzer: IntentAnalyzer, rows: list[dict]) -> list[dict]:
    proba = analyzer.model.predict_proba(analyzer.vectorizer.transform([analyzer.clean(r["text"]) for r in rows]))
    records = []
    for r, p in zip(rows, proba):
        result = analyzer.analyze(r["text"])
        result.pop("processing_ms", None)
        if analyzer.labels[int(np.argmax(p))] != result["intent"]:
            fail(f"batch and single predictions disagree for {r['text']!r}")
        records.append({**r, "expected": {**result, "probabilities": [float(v) for v in p]}})
    return records


def selftest_sample(records: list[dict]) -> list[dict]:
    """A deterministic, stratified sample: up to 8 messages per (intent, language), every
    edge case, every unaccepted message among those, and the benchmark."""
    picked, buckets = [], {}
    key = lambda r: hashlib.sha256(r["text"].encode("utf-8")).hexdigest()  # noqa: E731
    for r in sorted(records, key=key):
        if r["group"] == "dataset":
            bucket = (r["expected"]["intent"], r["dataset_language"])
            if buckets.get(bucket, 0) < 8:
                buckets[bucket] = buckets.get(bucket, 0) + 1
                picked.append(r)
        elif r["group"] in ("edge", "benchmark"):
            picked.append(r)
    return sorted(picked, key=lambda r: (r["group"], key(r)))


# --------------------------------------------------------------------------------------
# 4. Export
# --------------------------------------------------------------------------------------

def unicode_tables() -> dict:
    """Python's exact \\w and \\d character sets as code point ranges.

    PHP's PCRE ships its own (often older) Unicode tables, so the PHP side builds its
    character classes from these ranges instead of using \\w, \\d or \\b. That keeps
    tokenisation identical to Python on any server, whatever its PCRE version.
    """
    def ranges(pattern: re.Pattern) -> list[list[int]]:
        result, start, previous = [], None, None
        for cp in range(0x110000):
            if 0xD800 <= cp <= 0xDFFF or not pattern.match(chr(cp)):
                continue
            if start is not None and cp == previous + 1:
                previous = cp
                continue
            if start is not None:
                result.append([start, previous])
            start = previous = cp
        if start is not None:
            result.append([start, previous])
        return result

    import unicodedata
    return {"python_unicode_version": unicodedata.unidata_version,
            "word": ranges(re.compile(r"\w")), "decimal": ranges(re.compile(r"\d"))}


def write_json(path: Path, data) -> None:
    path.write_text(json.dumps(data, ensure_ascii=False, separators=(",", ":"), allow_nan=False), encoding="utf-8")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--model", default=str(ML_ROOT / "models" / "dineai_intent_model.joblib"))
    parser.add_argument("--out", default=str(ML_ROOT / "exports"))
    parser.add_argument("--force", action="store_true", help="replace an existing export of the same model")
    args = parser.parse_args()

    model_path = Path(args.model).resolve()
    print("===== DINEAI MODEL EXPORT (read-only) =====")
    if model_path.name.endswith("_eval.joblib") or "baseline" in model_path.parts:
        fail(f"{model_path.name} is an evaluation/baseline model, not the deployment model")
    if not model_path.is_file():
        fail(f"model file not found: {model_path}")

    source_sha = sha256_file(model_path)
    saved = joblib.load(model_path)
    word, char, clf = inspect_model(saved)
    classes = [str(c) for c in clf.classes_]
    version = f"intent-{source_sha[:12]}"
    out_root = Path(args.out).resolve()
    final_dir = out_root / version
    print(f"model   {model_path.name}  sha256={source_sha}")
    print(f"version {version}   sklearn {sklearn.__version__}   classes {len(classes)}   "
          f"features word={len(word.vocabulary_)} char={len(char.vocabulary_)}")
    if final_dir.exists() and not args.force:
        fail(f"{final_dir} already exists (use --force to replace it)")

    out_root.mkdir(parents=True, exist_ok=True)
    work = Path(tempfile.mkdtemp(prefix=f".tmp-{version}-", dir=out_root))
    try:
        bundle, parity = work / "bundle", work / "parity"
        bundle.mkdir()
        parity.mkdir()

        n_word, n_char, n_classes = len(word.vocabulary_), len(char.vocabulary_), len(classes)
        folds = clf.calibrated_classifiers_
        row = 1 + len(folds) * n_classes
        weights = np.empty((n_word + n_char, row), dtype="<f8")
        weights[:, 0] = np.concatenate([word.idf_, char.idf_])
        for k, cc in enumerate(folds):
            weights[:, 1 + k * n_classes: 1 + (k + 1) * n_classes] = cc.estimator.coef_.T
        (bundle / "weights.bin").write_bytes(weights.tobytes(order="C"))

        write_json(bundle / "vocab.json", {
            "word": {t: int(i) for t, i in sorted(word.vocabulary_.items(), key=lambda kv: kv[1])},
            "char": {t: int(i) for t, i in sorted(char.vocabulary_.items(), key=lambda kv: kv[1])},
        })
        write_json(bundle / "model.json", {
            "classes": classes,
            "confidence_threshold": float(saved["confidence_threshold"]),
            "cleaner": "clean_text",
            "features": {"word": n_word, "char": n_char,
                         "word_ngram_range": [1, 2], "char_wb_ngram_range": [2, 5],
                         "sublinear_tf": True, "norm": "l2"},
            "weights": {"file": "weights.bin", "dtype": "float64", "byte_order": "little", "doubles_per_row": row,
                        "row_layout": "idf, then for each fold k and class c: coef[k][c][feature]"},
            "folds": [{"intercept": [float(v) for v in cc.estimator.intercept_],
                       "a": [float(cal.a_) for cal in cc.calibrators],
                       "b": [float(cal.b_) for cal in cc.calibrators]} for cc in folds],
            "calibration": "p_c = 1 / (1 + exp(a_c * decision_c + b_c)); normalised per fold; averaged over folds",
        })
        write_json(bundle / "nlp.json", {
            "supported_municipalities": dineai_nlp.SUPPORTED_MUNICIPALITIES,
            "outside_areas": dineai_nlp.OUTSIDE_AREAS,
            "category_synonyms": dineai_nlp.CATEGORY_SYNONYMS,
            "dish_words": dineai_nlp.DISH_WORDS,
            "cuisine_words": dineai_nlp.CUISINE_WORDS,
            "dietary_words": dineai_nlp.DIETARY_WORDS,
            "supported_dietary": sorted(dineai_nlp.SUPPORTED_DIETARY),
            "meal_time_words": dineai_nlp.MEAL_TIME_WORDS,
            "cheap_limit": float(dineai_nlp.CHEAP_LIMIT),
            "cheap_words": dineai_nlp.CHEAP_WORDS,
            "number_words": [list(pair) for pair in dineai_nlp.NUMBER_WORDS],
            "tagalog_words": sorted(dineai_nlp.TAGALOG_WORDS),
            "english_words": sorted(dineai_nlp.ENGLISH_WORDS),
            "neutral_words": sorted(dineai_nlp.NEUTRAL_WORDS),
            "unicode": unicode_tables(),
        })

        # Python's exact outputs, from the same code the FastAPI service runs.
        print("computing Python reference outputs ...")
        analyzer = IntentAnalyzer(model_path)
        records = golden_records(analyzer, messages())

        # The gate: the exported files alone must reproduce scikit-learn.
        print(f"verifying the exported files against scikit-learn on {len(records)} messages ...")
        exported = ExportedModel(bundle)
        started, max_diff, mismatches = time.perf_counter(), 0.0, []
        for r in records:
            mine = exported.probabilities(r["text"])
            ref = r["expected"]["probabilities"]
            max_diff = max(max_diff, max(abs(a - b) for a, b in zip(mine, ref)))
            best = max(range(len(mine)), key=mine.__getitem__)
            if classes[best] != r["expected"]["intent"] or (mine[best] >= exported.threshold) != r["expected"]["accepted"]:
                mismatches.append(r["text"])
        if mismatches or max_diff > MAX_PROBABILITY_DIFF:
            fail(f"exported files do not reproduce scikit-learn: {len(mismatches)} mismatches, max diff {max_diff:.3g}")
        verification = {"messages": len(records), "intent_or_acceptance_mismatches": 0, "max_abs_probability_diff": max_diff,
                        "seconds": round(time.perf_counter() - started, 1)}
        print(f"  OK: 0 mismatches, max |diff| = {max_diff:.3g}")

        selftest = selftest_sample(records)
        write_json(bundle / "selftest.json", {"version": version, "cases": selftest})
        with open(parity / "golden_full.jsonl", "w", encoding="utf-8") as handle:
            for r in records:
                handle.write(json.dumps(r, ensure_ascii=False, allow_nan=False) + "\n")

        files = {}
        for name in ("model.json", "vocab.json", "weights.bin", "nlp.json", "selftest.json"):
            files[name] = {"sha256": sha256_file(bundle / name), "bytes": (bundle / name).stat().st_size}
        write_json(bundle / "manifest.json", {
            "format": FORMAT,
            "format_version": FORMAT_VERSION,
            "version": version,
            "created_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
            "source": {
                "file": model_path.name,
                "sha256": source_sha,
                "bytes": model_path.stat().st_size,
                "pipeline": saved.get("pipeline"),
                "trained_on": saved.get("trained_on"),
                "held_out_test_metrics": saved.get("held_out_test_metrics"),
                "sklearn_version": sklearn.__version__,
                "numpy_version": np.__version__,
                "python_version": platform.python_version(),
            },
            "nlp_sources_sha256": {
                "dineai_nlp.py": sha256_file(ML_ROOT / "dineai_nlp.py"),
                "service/analyzer.py": sha256_file(ML_ROOT / "service" / "analyzer.py"),
                "export_model.py": sha256_file(Path(__file__).resolve()),
            },
            "classes": classes,
            "confidence_threshold": float(saved["confidence_threshold"]),
            "export_verification": verification,
            "selftest_cases": len(selftest),
            "files": files,
        })
        (parity / "golden_full.sha256").write_text(sha256_file(parity / "golden_full.jsonl") + "\n", encoding="utf-8")

        # Publish atomically: the export directory appears complete or not at all.
        if final_dir.exists():
            retired = out_root / f".old-{version}-{int(time.time())}"
            os.replace(final_dir, retired)
            os.replace(work, final_dir)
            shutil.rmtree(retired, ignore_errors=True)
        else:
            os.replace(work, final_dir)
    except BaseException:
        shutil.rmtree(work, ignore_errors=True)
        raise

    print(f"\nExported {version} to {final_dir}")
    for name, info in json.loads((final_dir / "bundle" / "manifest.json").read_text(encoding="utf-8"))["files"].items():
        print(f"  bundle/{name:14s} {info['bytes']:>11,d} bytes  sha256={info['sha256']}")
    print(f"  parity/golden_full.jsonl  ({len(records)} messages)  selftest cases: {len(selftest)}")
    print("\n===== EXPORT COMPLETE (the joblib model was not modified) =====")


if __name__ == "__main__":
    main()
