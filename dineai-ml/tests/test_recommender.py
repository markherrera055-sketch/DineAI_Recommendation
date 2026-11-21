"""
Unit tests for the offline KNN recommender (dineai-ml/recommender). Every dataset here is
SYNTHETIC test data (recommender/synthetic.py), never real customer behaviour.

    cd dineai-ml
    venv\\Scripts\\python -m unittest tests.test_recommender -v
"""

import csv
import hashlib
import json
import math
import shutil
import tempfile
import unittest
from pathlib import Path
from unittest import mock

from recommender import bundle, evaluate, knn, make_fixture, profiles, synthetic, train
from recommender.dataset import Contribution, DatasetError, load

USER_A = "a" * 32
USER_B = "b" * 32
HOUR = 3600
DAY = 86400


def contribution(seq, user, at, dimension, subject, delta, type_="restaurant_view"):
    return Contribution(seq, user, at, type_, dimension, subject, delta)


def rewrite_manifest_hashes(path: Path) -> None:
    manifest = json.loads((path / "manifest.json").read_text())
    for name in ("events.csv", "catalog.json"):
        raw = (path / name).read_bytes()
        manifest["files"][name] = {"sha256": hashlib.sha256(raw).hexdigest(), "bytes": len(raw)}
    (path / "manifest.json").write_text(json.dumps(manifest))


class TempDirTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="knn-test-"))

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)


class ProfileTest(unittest.TestCase):
    def test_an_event_loses_half_its_weight_every_half_life(self):
        events = [contribution(1, USER_A, 0, "restaurant", "1", 4.0)]
        built = profiles.build(events, at=30 * DAY, half_life_days=30, min_score=0.05)
        self.assertAlmostEqual(built[USER_A]["restaurant"]["1"], 2.0, places=12)
        built = profiles.build(events, at=60 * DAY, half_life_days=30, min_score=0.05)
        self.assertAlmostEqual(built[USER_A]["restaurant"]["1"], 1.0, places=12)

    def test_updates_match_laravel_decay_then_add_with_a_zero_floor(self):
        events = [
            contribution(1, USER_A, 0, "restaurant", "1", 5.0, "favorite_added"),
            contribution(2, USER_A, 30 * DAY, "restaurant", "1", 2.0),
            contribution(3, USER_A, 30 * DAY, "restaurant", "2", 5.0, "favorite_added"),
            contribution(4, USER_A, 31 * DAY, "restaurant", "2", -5.0, "favorite_removed"),
        ]
        built = profiles.build(events, at=30 * DAY + HOUR, half_life_days=30, min_score=0.0)
        rate = math.log(2) / (30 * DAY)
        self.assertAlmostEqual(built[USER_A]["restaurant"]["1"], (2.5 + 2.0) * math.exp(-rate * HOUR), places=12)
        built = profiles.build(events, at=32 * DAY, half_life_days=30, min_score=0.0)
        self.assertEqual(built[USER_A]["restaurant"].get("2", 0.0), 0.0)  # removed favourite, floored at 0

    def test_faded_interests_and_events_after_the_cut_are_left_out(self):
        events = [contribution(1, USER_A, 0, "category", "3", 1.0), contribution(2, USER_A, 400 * DAY, "category", "4", 1.0)]
        built = profiles.build(events, at=200 * DAY, half_life_days=30, min_score=0.05)
        self.assertEqual(built, {})


class DatasetTest(TempDirTest):
    def test_a_synthetic_dataset_loads_and_says_it_is_synthetic(self):
        dataset = load(synthetic.generate(self.tmp / "ds", users=8))
        self.assertTrue(dataset.synthetic)
        self.assertEqual(len(dataset.users()), 8)
        self.assertIn("restaurant:1", dataset.candidates)
        self.assertNotIn("restaurant:16", dataset.candidates)  # the unlisted restaurant

    def test_tampered_or_malformed_files_are_refused(self):
        path = synthetic.generate(self.tmp / "ds", users=8)
        with open(path / "events.csv", "a", encoding="utf-8") as handle:
            handle.write("9999,%s,2020-01-01T00:00:00Z,search,category,1,1.0\n" % ("c" * 32))
        with self.assertRaisesRegex(DatasetError, "SHA-256"):
            load(path)

        rewrite_manifest_hashes(path)  # checksums fixed, but now out of time order
        with self.assertRaisesRegex(DatasetError, "ordered"):
            load(path)

    def test_identifiers_that_are_not_pseudonyms_are_refused(self):
        path = synthetic.generate(self.tmp / "ds", users=4)
        with open(path / "events.csv", encoding="utf-8") as handle:
            rows = list(csv.reader(handle))
        rows[1][1] = "customer@example.com"
        with open(path / "events.csv", "w", newline="", encoding="utf-8") as handle:
            csv.writer(handle, lineterminator="\n").writerows(rows)
        rewrite_manifest_hashes(path)
        with self.assertRaisesRegex(DatasetError, "malformed"):
            load(path)


class KnnTest(unittest.TestCase):
    PARAMS = evaluate.params_for(k=2, category_weight=0.5, alpha=0.5, item_k=5)

    def profiles(self):
        return {
            USER_A: {"restaurant": {"1": 4.0, "2": 2.0}, "category": {"7": 3.0}, "municipality": {"gloria": 2.0}},
            USER_B: {"restaurant": {"1": 4.0, "3": 6.0}, "menu_item": {"10": 3.0}, "municipality": {"roxas": 1.0, "gloria": 1.0}},
            "c" * 32: {"restaurant": {"9": 1.0}},
        }

    def test_vectors_are_weighted_log1p_scores_scaled_to_unit_length(self):
        model = knn.Model(knn.build_model(self.profiles(), self.PARAMS))
        q, coverage = model.vector({"restaurant": {"1": 4.0}, "category": {"7": 3.0}, "menu_item": {"424242": 9.0}})
        raw = [math.log1p(4.0), 0.5 * math.log1p(3.0)]
        norm = math.sqrt(sum(v * v for v in raw))
        self.assertEqual(sorted(q.values()), sorted(v / norm for v in raw))
        self.assertAlmostEqual(coverage, sum(v * v for v in raw) / (sum(v * v for v in raw) + math.log1p(9.0) ** 2))

    def test_neighbours_predict_unseen_items_and_skip_the_callers_own_row(self):
        built = knn.build_model(self.profiles(), self.PARAMS)
        model = knn.Model(built)
        result = model.recommend(self.profiles()[USER_A], knn.self_tag(USER_A))
        rows = [row for row, _ in result["neighbors"]]
        self.assertNotIn(built["self_tags"].index(knn.self_tag(USER_A)), rows)
        self.assertEqual(len(rows), 1)  # only B overlaps (restaurant 1); C shares nothing
        self.assertIn("restaurant:3", result["user"])
        self.assertIn("menu_item:10", result["user"])
        self.assertEqual(result["contributors"]["restaurant:3"], 1)
        self.assertAlmostEqual(sum(result["locations"].values()), 1.0)
        self.assertGreater(result["item"]["restaurant:3"], 0)

    def test_equal_similarities_are_ordered_by_row(self):
        same = {"restaurant": {"1": 2.0}}
        built = knn.build_model({"d" * 32: same, "e" * 32: same, "f" * 32: same}, {**self.PARAMS, "k": 2})
        neighbours = knn.Model(built).neighbors(knn.Model(built).vector(same)[0], None)
        self.assertEqual([row for row, _ in neighbours], [0, 1])

    def test_an_empty_or_unknown_profile_gives_no_scores(self):
        model = knn.Model(knn.build_model(self.profiles(), self.PARAMS))
        for profile in ({}, {"menu_item": {"999": 3.0}}, {"municipality": {"gloria": 5.0}}):
            result = model.recommend(profile)
            self.assertEqual((result["neighbors"], result["user"], result["item"]), ([], {}, {}))

    def test_the_reference_matches_scikit_learn(self):
        with tempfile.TemporaryDirectory() as scratch:
            dataset = load(synthetic.generate(Path(scratch) / "ds", users=30))
        built_profiles = profiles.build(dataset.contributions, dataset.exported_at, 30, 0.05)
        model = knn.build_model(built_profiles, evaluate.params_for(10, 0.5, 0.5, 20))
        diff = knn.verify_with_sklearn(model, list(built_profiles.values()))
        self.assertLessEqual(diff, 1e-12)


class MetricsTest(unittest.TestCase):
    def test_precision_recall_and_ndcg_by_hand(self):
        ranked, relevant = ["a", "b", "c", "d", "e"], {"b", "e", "z"}
        self.assertAlmostEqual(evaluate.precision_at(ranked, relevant, 5), 2 / 5)
        self.assertAlmostEqual(evaluate.recall_at(ranked, relevant, 5), 2 / 3)
        dcg = 1 / math.log2(3) + 1 / math.log2(6)
        ideal = 1 + 1 / math.log2(3) + 1 / math.log2(4)
        self.assertAlmostEqual(evaluate.ndcg_at(ranked, relevant, 5), dcg / ideal)
        self.assertEqual(evaluate.hit_at(ranked, {"z"}, 5), 0.0)

    def test_known_items_are_never_recommended_and_short_lists_are_filled_from_popularity(self):
        ranked = evaluate.rank({"x": 0.9, "y": 0.5}, known={"x"}, popularity=["p", "x", "y", "q"], limit=3)
        self.assertEqual(ranked, ["y", "p", "q"])


class TrainingTest(TempDirTest):
    def run_train(self, dataset, *extra):
        out = self.tmp / "out"
        code = train.main(["--dataset", str(dataset), "--out", str(out), *extra])
        report = json.loads((out / "report.json").read_text()) if (out / "report.json").exists() else None
        return code, out, report

    def real_like(self, users=1, **kwargs):
        """A synthetic dataset relabelled as non-synthetic, to exercise the real-data rules."""
        path = synthetic.generate(self.tmp / "ds", users=users, **kwargs)
        manifest = json.loads((path / "manifest.json").read_text())
        manifest["synthetic"] = False
        (path / "manifest.json").write_text(json.dumps(manifest))
        return path

    def test_too_little_data_reports_insufficient_data_and_exports_nothing(self):
        code, out, report = self.run_train(self.real_like(users=1, events_per_user=(18, 18)))
        self.assertEqual(code, train.NO_BUNDLE)
        self.assertEqual(report["status"], "insufficient_data")
        self.assertFalse(report["readiness"]["ready"])
        self.assertNotIn("evaluation", report)
        self.assertFalse((out / "bundle").exists())
        self.assertIn("Insufficient data", (out / "report.md").read_text())

    def test_synthetic_data_is_refused_without_the_test_flag(self):
        code, _, report = self.run_train(synthetic.generate(self.tmp / "ds", users=8))
        self.assertEqual((code, report), (train.REFUSED, None))

    def test_thresholds_cannot_be_lowered_for_real_data(self):
        code, _, report = self.run_train(self.real_like(users=3), "--min-active-users", "1")
        self.assertEqual((code, report), (train.REFUSED, None))

    def test_a_model_below_the_popularity_baseline_is_not_exported(self):
        original = evaluate.evaluate_window

        def worse(window, params):
            result = original(window, params)
            result["methods"]["hybrid"]["ndcg@10"] = result["methods"]["popularity"]["ndcg@10"] - 0.01
            return result

        with mock.patch.object(evaluate, "evaluate_window", worse):
            code, out, report = self.run_train(synthetic.generate(self.tmp / "ds"), "--allow-synthetic")
        self.assertEqual((code, report["status"]), (train.NO_BUNDLE, "rejected_below_baseline"))
        self.assertFalse((out / "bundle").exists())

    def test_a_ready_dataset_exports_a_checksummed_synthetic_stamped_bundle(self):
        code, out, report = self.run_train(synthetic.generate(self.tmp / "ds"), "--allow-synthetic")
        self.assertEqual((code, report["status"]), (0, "exported"))
        manifest = json.loads((out / "bundle" / "manifest.json").read_text())
        self.assertEqual(manifest["format"], "dineai-knn-model")
        self.assertTrue(manifest["synthetic"])
        self.assertTrue(manifest["dataset"]["synthetic"])
        self.assertTrue(manifest["evaluation"]["gate"]["passed"])
        self.assertIn("SYNTHETIC TEST DATA", (out / "report.md").read_text())
        for name, info in manifest["files"].items():
            raw = (out / "bundle" / name).read_bytes()
            self.assertEqual((hashlib.sha256(raw).hexdigest(), len(raw)), (info["sha256"], info["bytes"]))
        self.assertEqual(manifest["version"], "knn-" + manifest["files"]["model.json"]["sha256"][:12])

        # The self-test holds exactly what the reference computes from model.json.
        model = knn.Model(json.loads((out / "bundle" / "model.json").read_text()))
        cases = json.loads((out / "bundle" / "selftest.json").read_text())["cases"]
        self.assertEqual(len(cases), manifest["selftest_cases"])
        for case in cases:
            self.assertEqual(json.loads(json.dumps(model.recommend(case["profile"], case["self_tag"]))), case["expected"])
        text = (out / "bundle" / "model.json").read_text()
        self.assertNotIn("@", text)  # no emails or other identifiers beyond self tags

    def test_a_ready_dataset_also_writes_an_evaluation_model_trained_before_the_test_window(self):
        dataset_path = synthetic.generate(self.tmp / "ds")
        code, out, report = self.run_train(dataset_path, "--allow-synthetic")
        self.assertEqual(code, 0)
        manifest = json.loads((out / "evaluation" / "bundle" / "manifest.json").read_text())
        split = report["evaluation"]["split"]
        self.assertEqual(manifest["purpose"], "evaluation")
        self.assertNotIn("evaluation", manifest)  # no gate: it can never pass dineai:knn:install
        self.assertEqual(manifest["training"]["reference_time"], train.iso(split["t2"]))
        self.assertEqual(report["evaluation_model"]["version"], manifest["version"])

        dataset = load(dataset_path)
        before = {c.user for c in dataset.contributions if c.at < split["t2"]}
        self.assertEqual(manifest["model"]["rows"], len(profiles.build(dataset.contributions, split["t2"], 30.0, 0.05)))
        self.assertLessEqual(manifest["model"]["rows"], len(before))
        self.assertLess(manifest["model"]["rows"], json.loads((out / "bundle" / "manifest.json").read_text())["model"]["rows"] + 1)

        windows = report["evaluation"]["windows"]["test"]
        self.assertEqual(windows["warm_users"], report["evaluation"]["test"]["methods"]["hybrid"]["users"])
        self.assertEqual(set(windows), {"warm_users", "cold_users", "relevant_restaurants", "relevant_dishes"})

    def test_no_evaluation_model_without_sufficient_data(self):
        _, out, report = self.run_train(self.real_like(users=1, events_per_user=(18, 18)))
        self.assertNotIn("evaluation_model", report)
        self.assertFalse((out / "evaluation").exists())


class FixtureTest(TempDirTest):
    def test_the_committed_laravel_fixture_is_reproducible(self):
        self.assertEqual(make_fixture.build(self.tmp), 0)
        for path in ("bundle/model.json", "bundle/selftest.json", "parity/golden.json", "parity/golden.sha256",
                     "evaluation/dataset/manifest.json", "evaluation/dataset/events.csv", "evaluation/dataset/catalog.json",
                     "evaluation/model/model.json", "evaluation/model/selftest.json", "evaluation/expected.json"):
            self.assertEqual((self.tmp / path).read_bytes(), (make_fixture.FIXTURE / path).read_bytes(), path)
        manifest = json.loads((make_fixture.FIXTURE / "bundle" / "manifest.json").read_text())
        self.assertTrue(manifest["synthetic"])
        self.assertEqual(manifest["dataset"]["pseudonym_key_id"], synthetic.key_id())
        evaluation = json.loads((make_fixture.FIXTURE / "evaluation" / "model" / "manifest.json").read_text())
        self.assertEqual(evaluation["purpose"], "evaluation")
        self.assertEqual(evaluation["dataset"]["manifest_sha256"],
                         hashlib.sha256((make_fixture.FIXTURE / "evaluation" / "dataset" / "manifest.json").read_bytes()).hexdigest())


if __name__ == "__main__":
    unittest.main()
