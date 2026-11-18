"""
Unit tests for the DineAI AI service.

    cd dineai-ml
    venv\\Scripts\\python -m unittest tests.test_service -v
"""

import os
import shutil
import tempfile
import unittest
from pathlib import Path
from unittest import mock

from fastapi.testclient import TestClient

from service import app as service_app
from service.analyzer import DEFAULT_MODEL, IntentAnalyzer, ModelUnavailable

LABELS = {
    "budget_inquiry", "clarification", "comparison", "cuisine_preference", "dietary_preference", "fallback",
    "follow_up_question", "food_category", "food_information", "food_recommendation", "general_conversation",
    "goodbye", "greeting", "location_based_recommendation", "menu_inquiry", "price_inquiry",
    "restaurant_information", "restaurant_location", "restaurant_rating", "restaurant_search", "thanks",
}


class AnalyzerTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.analyzer = IntentAnalyzer()

    def test_loads_the_production_model_with_all_21_labels(self):
        info = self.analyzer.info()
        self.assertEqual(info["model_file"], "dineai_intent_model.joblib")
        self.assertEqual(set(info["labels"]), LABELS)
        self.assertIn("deployment", info["trained_on"])

    def test_analysis_returns_intent_entities_language_and_signals(self):
        result = self.analyzer.analyze("Gusto ko ng chicken meal below 150 pesos sa Gloria")
        self.assertIn(result["intent"], LABELS)
        self.assertEqual(result["language"], "Taglish")
        self.assertEqual(result["entities"]["municipality"], "gloria")
        self.assertEqual(result["entities"]["max_price"], 150.0)
        self.assertEqual(result["entities"]["food_categories"], ["chicken"])
        self.assertNotIn("restaurants", result["entities"])  # matched against the database by Laravel

    def test_follow_up_signals(self):
        result = self.analyzer.analyze("Which one is cheaper?")
        self.assertTrue(result["signals"]["comparative"])
        self.assertTrue(result["signals"]["references_previous"])
        self.assertTrue(result["signals"]["short_fragment"])

    def test_peso_sign_makes_small_amounts_prices(self):
        self.assertEqual(self.analyzer.analyze("Find a meal below ₱1 in Gloria.")["entities"]["max_price"], 1.0)
        self.assertIsNone(self.analyzer.analyze("Table for 2 please")["entities"]["max_price"])

    def test_missing_model_file_is_reported(self):
        with self.assertRaisesRegex(ModelUnavailable, "not found"):
            IntentAnalyzer("models/does_not_exist.joblib")

    def test_corrupted_model_file_is_reported(self):
        with tempfile.TemporaryDirectory() as folder:
            broken = Path(folder) / "dineai_intent_model.joblib"
            broken.write_bytes(b"not a joblib file")
            with self.assertRaisesRegex(ModelUnavailable, "Could not load"):
                IntentAnalyzer(broken)

    def test_evaluation_and_baseline_models_are_refused(self):
        with tempfile.TemporaryDirectory() as folder:
            for name in ("dineai_intent_model_eval.joblib",):
                path = Path(folder) / name
                shutil.copy(DEFAULT_MODEL, path)
                with self.assertRaisesRegex(ModelUnavailable, "not the production model"):
                    IntentAnalyzer(path)


class ApiTest(unittest.TestCase):
    def client(self, token=""):
        with mock.patch.dict(os.environ, {"DINEAI_AI_TOKEN": token}):
            return TestClient(service_app.app)

    def test_health_predict_and_analyze(self):
        with self.client() as client:
            health = client.get("/health")
            self.assertEqual(health.status_code, 200)
            self.assertEqual(health.json()["status"], "ok")

            predict = client.post("/predict", json={"message": "Hello DineAI!"}).json()
            self.assertTrue(predict["success"])
            self.assertEqual(predict["intent"], "greeting")

            analyze = client.post("/analyze", json={"message": "Restaurants in Roxas", "conversation_id": "abc"}).json()
            self.assertEqual(analyze["conversation_id"], "abc")
            self.assertEqual(analyze["entities"]["municipality"], "roxas")

    def test_invalid_messages_are_rejected(self):
        with self.client() as client:
            for body in ({"message": ""}, {"message": "   "}, {"message": "x" * 501}, {}):
                response = client.post("/analyze", json=body)
                self.assertEqual(response.status_code, 422, body)
                self.assertFalse(response.json()["success"])

    def test_token_is_required_when_configured(self):
        with mock.patch.dict(os.environ, {"DINEAI_AI_TOKEN": "s3cret"}):
            with TestClient(service_app.app) as client:
                self.assertEqual(client.post("/analyze", json={"message": "hi"}).status_code, 401)
                self.assertEqual(client.post("/analyze", json={"message": "hi"}, headers={"X-DineAI-Token": "wrong"}).status_code, 401)
                self.assertEqual(client.post("/analyze", json={"message": "hi"}, headers={"X-DineAI-Token": "s3cret"}).status_code, 200)
                self.assertEqual(client.get("/health").status_code, 200)  # health stays open on localhost

    def test_missing_model_gives_503_not_a_crash(self):
        with mock.patch.dict(os.environ, {"DINEAI_MODEL_PATH": "models/does_not_exist.joblib", "DINEAI_AI_TOKEN": ""}):
            with TestClient(service_app.app) as client:
                self.assertEqual(client.get("/health").status_code, 503)
                response = client.post("/analyze", json={"message": "hi"})
                self.assertEqual(response.status_code, 503)
                self.assertEqual(response.json()["error"], "model_unavailable")


if __name__ == "__main__":
    unittest.main()
