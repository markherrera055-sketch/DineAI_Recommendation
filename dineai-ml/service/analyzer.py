"""
Loads the production DineAI intent model once and analyses customer messages.

The analyser is stateless: it classifies one message and extracts the entities in it.
Conversation memory, restaurant names, dishes on menus and every other database fact
live in Laravel, so new restaurants and menu items never require retraining here.
"""

from __future__ import annotations

import hashlib
import os
import re
import time
from pathlib import Path

import joblib

from dineai_nlp import EntityExtractor, clean_text, detect_language, legacy_clean_text

ML_ROOT = Path(__file__).resolve().parent.parent
DEFAULT_MODEL = ML_ROOT / "models" / "dineai_intent_model.joblib"
CLEANERS = {"clean_text": clean_text, "legacy_clean_text": legacy_clean_text}
REQUIRED_KEYS = {"model", "vectorizer", "cleaner", "labels", "confidence_threshold"}

# Words that point back at results already shown ("that restaurant", "yung una", "nila").
_REFERENCE = re.compile(
    r"\b(that|those|these|it|they|them|their|there|the (first|second|third|last|top) one|which one|"
    r"the two|both|yun|yon|iyon|iyan|yan|nila|sila|kanila|dun|doon|diyan|dyan|yung una|yung pangalawa|"
    r"pangatlo|dalawa|ano pa|iba pa|more|others?)\b")
_COMPARATIVE = re.compile(
    r"\b(cheaper|cheapest|more affordable|mas mura|pinakamura|pinaka ?mura|better|best|highest|lowest|"
    r"closer|closest|nearest|mas malapit|pinakamalapit|mas masarap|pinakamasarap|mas mataas|pinakamataas|"
    r"which (one|is|has)|alin)\b")


class ModelUnavailable(RuntimeError):
    """The production model could not be loaded."""


class IntentAnalyzer:
    def __init__(self, model_path: str | os.PathLike | None = None):
        self.model_path = Path(model_path or os.environ.get("DINEAI_MODEL_PATH") or DEFAULT_MODEL)
        if not self.model_path.is_absolute():
            self.model_path = ML_ROOT / self.model_path
        self.extractor = EntityExtractor()
        self._load()

    def _load(self):
        if not self.model_path.exists():
            raise ModelUnavailable(f"Model file not found: {self.model_path}")
        if self.model_path.name.endswith("_eval.joblib") or "baseline" in self.model_path.parts:
            raise ModelUnavailable(f"{self.model_path.name} is an evaluation/baseline model, not the production model")
        started = time.perf_counter()
        try:
            saved = joblib.load(self.model_path)
        except Exception as error:  # corrupted or incompatible file
            raise ModelUnavailable(f"Could not load {self.model_path.name}: {type(error).__name__}: {error}") from error
        missing = REQUIRED_KEYS - set(saved)
        if missing:
            raise ModelUnavailable(f"{self.model_path.name} is missing {sorted(missing)}")
        if saved["cleaner"] not in CLEANERS:
            raise ModelUnavailable(f"Unknown text cleaner {saved['cleaner']!r}")

        self.model = saved["model"]
        self.vectorizer = saved["vectorizer"]
        self.clean = CLEANERS[saved["cleaner"]]
        self.labels = list(saved["labels"])
        self.threshold = float(saved["confidence_threshold"])
        self.pipeline = saved.get("pipeline")
        self.trained_on = saved.get("trained_on")
        self.held_out_metrics = saved.get("held_out_test_metrics", {})
        self.sha256 = hashlib.sha256(self.model_path.read_bytes()).hexdigest()
        self.load_ms = round((time.perf_counter() - started) * 1000, 1)
        self.loaded_at = time.time()
        # Warm-up so the first customer request doesn't pay one-off costs.
        self.predict("hello")

    def info(self) -> dict:
        return {
            "model_file": self.model_path.name,
            "model_sha256": self.sha256,
            "pipeline": self.pipeline,
            "trained_on": self.trained_on,
            "labels": self.labels,
            "confidence_threshold": self.threshold,
            "held_out_accuracy": self.held_out_metrics.get("accuracy"),
            "held_out_macro_f1": self.held_out_metrics.get("macro_f1"),
            "load_ms": self.load_ms,
        }

    def predict(self, message: str) -> dict:
        probabilities = self.model.predict_proba(self.vectorizer.transform([self.clean(message)]))[0]
        order = probabilities.argsort()[::-1]
        best = order[0]
        confidence = float(probabilities[best])
        return {
            "intent": str(self.model.classes_[best]),
            "confidence": round(confidence, 4),
            "accepted": confidence >= self.threshold,
            "alternatives": [{"intent": str(self.model.classes_[i]), "confidence": round(float(probabilities[i]), 4)}
                             for i in order[1:4]],
        }

    def analyze(self, message: str) -> dict:
        started = time.perf_counter()
        prediction = self.predict(message)
        entities = self.extractor.extract(message).as_dict(compact=False)
        entities.pop("restaurants", None)  # restaurant names are matched against the live database by Laravel
        lowered = message.lower()
        words = re.findall(r"[\w₱'-]+", lowered)
        return {
            **prediction,
            "language": detect_language(message),
            "entities": entities,
            "signals": {
                "references_previous": bool(_REFERENCE.search(lowered)),
                "comparative": bool(_COMPARATIVE.search(lowered)),
                "short_fragment": len(words) <= 4,
            },
            "processing_ms": round((time.perf_counter() - started) * 1000, 2),
        }
