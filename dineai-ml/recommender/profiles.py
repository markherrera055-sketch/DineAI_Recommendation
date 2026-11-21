"""
Time-decayed behaviour profiles, rebuilt from the contributions Laravel exported.

Same formula as Laravel's BehaviorProfileUpdater / BehaviorProfileReader:

    score = max(0, score × e^(−λ·Δt) + delta)   per (user, dimension, subject), oldest first
    λ = ln 2 ÷ (half_life_days × 86400)
    read at time T: score × e^(−λ·(T − last)), dropped below min_score

Python never re-derives the event weights: `delta` comes from Laravel, so the two can't drift.
Timestamps are truncated to the hour in the export, so these scores can differ from the live
ones by at most the decay of one hour (about 0.1% with a 30-day half-life).
"""

from __future__ import annotations

import math

from .dataset import Contribution

Profile = dict[str, dict[str, float]]  # dimension -> subject -> score


def decay_rate(half_life_days: float) -> float:
    return math.log(2) / (max(0.01, float(half_life_days)) * 86400)


def build(contributions: list[Contribution], at: int, half_life_days: float, min_score: float,
          since: int | None = None) -> dict[str, Profile]:
    """Profiles of every user as of `at`, from contributions strictly before `at`
    (and at or after `since`, when given)."""
    rate = decay_rate(half_life_days)
    state: dict[tuple[str, str, str], list] = {}
    for c in contributions:
        if c.at >= at or (since is not None and c.at < since):
            continue
        key = (c.user, c.dimension, c.subject)
        entry = state.get(key)
        if entry is None:
            state[key] = [max(0.0, c.delta), c.at]
            continue
        score, last = entry
        if c.at >= last:
            entry[0] = max(0.0, score * math.exp(-rate * (c.at - last)) + c.delta)
            entry[1] = c.at
        else:
            entry[0] = max(0.0, score + c.delta * math.exp(-rate * (last - c.at)))

    profiles: dict[str, Profile] = {}
    for (user, dimension, subject), (score, last) in state.items():
        value = score * math.exp(-rate * (at - last)) if at > last else score
        if value >= min_score:
            profiles.setdefault(user, {}).setdefault(dimension, {})[subject] = value
    return profiles


def positive_subjects(contributions: list[Contribution], start: int, end: int, dimensions: set[str]) -> dict[str, set[str]]:
    """Per user, the `dimension:subject` features that received positive interest in [start, end)."""
    found: dict[str, set[str]] = {}
    for c in contributions:
        if start <= c.at < end and c.delta > 0 and c.dimension in dimensions:
            found.setdefault(c.user, set()).add(f"{c.dimension}:{c.subject}")
    return found
