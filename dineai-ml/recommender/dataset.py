"""
Reads a dataset exported by `php artisan dineai:knn:export-dataset <dir>`:

    manifest.json   format, export time, synthetic flag, pseudonym key id, behaviour settings,
                    counts, SHA-256 and size of every file
    events.csv      seq,user,hour,type,dimension,subject,delta
                    one row per profile contribution, exactly as Laravel's BehaviorSignals computed
                    it; `user` is an HMAC pseudonym, `hour` the event time truncated to the hour (UTC)
    catalog.json    restaurants (municipality, listed, categories) and menu items (restaurant,
                    category, available) - no personal data

Every file is verified against the manifest before it is used.
"""

from __future__ import annotations

import csv
import hashlib
import json
import re
from dataclasses import dataclass, field
from datetime import datetime, timezone
from pathlib import Path

from . import DATASET_FORMAT, DATASET_FORMAT_VERSION

DIMENSIONS = ("menu_item", "restaurant", "category", "municipality")
FILES = ("events.csv", "catalog.json")
EVENT_COLUMNS = ["seq", "user", "hour", "type", "dimension", "subject", "delta"]
PSEUDONYM = re.compile(r"^[0-9a-f]{32}$")


class DatasetError(ValueError):
    """The dataset is missing, damaged or not a DineAI KNN dataset."""


@dataclass(frozen=True)
class Contribution:
    seq: int
    user: str
    at: int  # unix seconds (UTC, start of the hour)
    type: str
    dimension: str
    subject: str
    delta: float


@dataclass
class Dataset:
    path: Path
    manifest: dict
    manifest_sha256: str
    contributions: list[Contribution]
    catalog: dict
    candidates: set[str] = field(default_factory=set)

    @property
    def synthetic(self) -> bool:
        return bool(self.manifest.get("synthetic"))

    @property
    def settings(self) -> dict:
        return self.manifest["settings"]

    @property
    def exported_at(self) -> int:
        return parse_time(self.manifest["exported_at"])

    def users(self) -> list[str]:
        return sorted({c.user for c in self.contributions})

    def event_counts(self, before: int | None = None) -> dict[str, int]:
        """Distinct events per user (an event can have several contributions)."""
        seen: dict[str, set[int]] = {}
        for c in self.contributions:
            if before is None or c.at < before:
                seen.setdefault(c.user, set()).add(c.seq)
        return {user: len(seqs) for user, seqs in seen.items()}


def parse_time(value: str) -> int:
    return int(datetime.fromisoformat(value.replace("Z", "+00:00")).astimezone(timezone.utc).timestamp())


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)
    return digest.hexdigest()


def load(path: str | Path) -> Dataset:
    path = Path(path)
    manifest_path = path / "manifest.json"
    if not manifest_path.is_file():
        raise DatasetError(f"{path} has no manifest.json (export it with php artisan dineai:knn:export-dataset)")
    raw = manifest_path.read_bytes()
    try:
        manifest = json.loads(raw)
    except json.JSONDecodeError as error:
        raise DatasetError("manifest.json is not valid JSON") from error

    if manifest.get("format") != DATASET_FORMAT:
        raise DatasetError("manifest.json is not a DineAI KNN dataset manifest")
    if manifest.get("format_version") != DATASET_FORMAT_VERSION:
        raise DatasetError(f"unsupported dataset format_version {manifest.get('format_version')!r}")
    for key in ("exported_at", "settings", "files", "counts"):
        if key not in manifest:
            raise DatasetError(f"manifest.json is missing {key}")
    if not isinstance(manifest.get("synthetic"), bool):
        raise DatasetError("manifest.json must say whether the data is synthetic")

    for name in FILES:
        info = manifest["files"].get(name)
        file = path / name
        if not isinstance(info, dict) or not file.is_file():
            raise DatasetError(f"{name} is missing")
        if file.stat().st_size != info.get("bytes") or sha256_file(file) != info.get("sha256"):
            raise DatasetError(f"{name} does not match its SHA-256 in manifest.json")

    contributions = []
    with open(path / "events.csv", newline="", encoding="utf-8") as handle:
        reader = csv.reader(handle)
        if next(reader, None) != EVENT_COLUMNS:
            raise DatasetError("events.csv has unexpected columns")
        for line, row in enumerate(reader, start=2):
            try:
                seq, user, hour, type_, dimension, subject, delta = row
                item = Contribution(int(seq), user, parse_time(hour), type_, dimension, subject, float(delta))
            except (ValueError, TypeError) as error:
                raise DatasetError(f"events.csv line {line} is malformed") from error
            if not PSEUDONYM.match(item.user) or item.dimension not in DIMENSIONS or item.subject == "":
                raise DatasetError(f"events.csv line {line} is malformed")
            contributions.append(item)

    previous = None
    for item in contributions:
        key = (item.at, item.seq)
        if previous is not None and key < previous:
            raise DatasetError("events.csv must be ordered by time, then seq")
        previous = key

    catalog = json.loads((path / "catalog.json").read_text(encoding="utf-8"))
    dataset = Dataset(path, manifest, hashlib.sha256(raw).hexdigest(), contributions, catalog)
    dataset.candidates = candidate_features(catalog)
    return dataset


def candidate_features(catalog: dict) -> set[str]:
    """Items a customer can be shown today: listed restaurants and their available dishes."""
    listed = {int(r["id"]) for r in catalog.get("restaurants", []) if r.get("listed")}
    features = {f"restaurant:{rid}" for rid in listed}
    for item in catalog.get("menu_items", []):
        if item.get("available") and int(item["restaurant_id"]) in listed:
            features.add(f"menu_item:{int(item['id'])}")
    return features
