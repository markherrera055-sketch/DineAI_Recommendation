"""
DineAI collaborative (KNN) recommender: OFFLINE training, evaluation and export only.

Production inference runs in PHP inside Laravel (App\\Services\\Recommendations\\Collaborative)
from the exported bundle; nothing here runs on the server and there is no inference service.

    dataset.py     reads and verifies a dataset exported by `php artisan dineai:knn:export-dataset`
    profiles.py    rebuilds time-decayed behaviour profiles from Laravel's exported contributions
    knn.py         the model: feature vectors, user-based and item-based KNN (pure-Python reference
                   that the PHP code mirrors operation for operation), plus the scikit-learn check
    evaluate.py    time-based split, Precision/Recall/NDCG@K, popularity baseline, readiness gate
    bundle.py      writes the checksummed bundle (manifest.json, model.json, selftest.json)
    train.py       CLI: python -m recommender.train --dataset <dir>
    synthetic.py   synthetic datasets for AUTOMATED TESTS ONLY (always stamped synthetic)
"""

FORMAT = "dineai-knn-model"
FORMAT_VERSION = 1
DATASET_FORMAT = "dineai-knn-dataset"
DATASET_FORMAT_VERSION = 1
