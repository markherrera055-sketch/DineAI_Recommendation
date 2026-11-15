"""
Build the expanded DineAI intent dataset.

    python build_dataset.py

Steps
 1. Back up dataset/intents.csv to dataset/intents_original.csv (never overwritten).
 2. Relabel legacy rows that the new intent taxonomy splits off (rules below, every
    change logged to reports/legacy_relabels.csv) and re-derive language labels
    (English / Tagalog / Taglish).
 3. Generate single-turn messages from dataset_templates.py and multi-turn
    conversations (conversation_id + turn) whose follow-ups depend on earlier turns.
 4. Save the raw union as dataset/intents_expanded.csv.
 5. Quality control: schema, missing values, malformed text, exact duplicates,
    near-duplicates (same text after removing case, punctuation, politeness
    particles, vocatives and informal spellings), conflicting labels, and
    over-represented sentence frames.
 6. Assign a train/validation/test split that is stratified by intent and grouped by
    sentence frame (template or legacy frame) and by conversation, so no frame or
    conversation is shared between splits.
 7. Save dataset/intents_final.csv and reports/build_stats.json.
"""

from __future__ import annotations

import json
import math
import os
import random
import re
import shutil
from collections import Counter, defaultdict

import pandas as pd

import dataset_templates as T
from dineai_nlp import (
    EntityExtractor,
    dedupe_key,
    detect_language,
    tokens,
)

SEED = 20261115
ORIGINAL = "dataset/intents.csv"
BACKUP = "dataset/intents_original.csv"
EXPANDED = "dataset/intents_expanded.csv"
FINAL = "dataset/intents_final.csv"
REPORTS = "reports"

COLUMNS = ["text", "intent", "language", "conversation_id", "turn", "entities", "source", "group_id", "split"]
SPLIT_RATIOS = {"train": 0.70, "validation": 0.15, "test": 0.15}

# Final per-intent targets (legacy + generated). Social intents already have 720 legacy
# rows each, so they get fewer new ones; core food intents get the most.
TARGETS = {
    "greeting": 950, "goodbye": 950, "thanks": 950, "general_conversation": 550,
    "food_recommendation": 1200, "restaurant_search": 1400, "food_category": 1500,
    "cuisine_preference": 1000, "budget_inquiry": 1500, "location_based_recommendation": 1450,
    "dietary_preference": 1100, "restaurant_location": 900, "restaurant_information": 950,
    "menu_inquiry": 900, "price_inquiry": 950, "restaurant_rating": 900, "comparison": 800,
    # Low-variety intents: there are only so many ways to say "huh?" or "any others?".
    "follow_up_question": 650, "clarification": 420, "food_information": 800, "fallback": 600,
}
N_CONVERSATIONS = 1400
LANG_SHARE = {"en": 0.33, "tl": 0.30, "tg": 0.37}
# At most this many rows per sentence frame, so no frame dominates its intent.
MAX_PER_TEMPLATE = 35

SOCIAL_INTENTS = {"greeting", "goodbye", "thanks", "general_conversation", "clarification", "fallback"}
REQUEST_INTENTS = set(TARGETS) - SOCIAL_INTENTS
# Search requests that may carry a situational clause ("after work", "kasi gutom na ako").
CONTEXT_INTENTS = {"food_recommendation", "restaurant_search", "food_category", "cuisine_preference",
                   "budget_inquiry", "location_based_recommendation", "dietary_preference"}

rng = random.Random(SEED)
extractor = EntityExtractor(T.RESTAURANTS)

# ======================================================================================
# 1-2. Legacy data
# ======================================================================================

LEGACY_RULES = [
    # (from_intent, to_intent, regex on lowercased text, reason)
    ("restaurant_location", "location_based_recommendation",
     r"is there a (place to eat|restaurant) (close to|near)|nearest place to eat|partner restaurants around|"
     r"may kainan ba malapit|pinakamalapit na kainan",
     "asks for places to eat in/near a town, not where a known restaurant is"),
    ("budget_inquiry", "price_inquiry",
     r"promo|discount|how much (is|does)|cost per person|price range|range ng presyo|pricey|mahal ba|"
     r"most expensive|pinakamahal|magkano ang (isang|average|pinakamahal|range)|magkano po ang|"
     r"magkano ang aabutin|magkano ang kailangan kong dalhin|how much should i prepare|"
     r"are your prices affordable|sulit ba ang presyo",
     "asks what something costs rather than stating a spending limit"),
    ("food_category", "dietary_preference",
     r"vegan|vegetarian|halal|pork-free|low-sugar|low-calorie|healthy options",
     "dietary need outranks food category (labelling policy rule 2)"),
    ("food_category", "menu_inquiry",
     r"menu categories|category-wise|sections does your menu|section ang nasa menu|menu organized|"
     r"nakaayos ang menu|main categories on your menu|pangunahing kategorya sa menu|mga kategorya sa menu|"
     r"laman ng menu|types of dishes are on the menu|food categories do you have|kategorya ng pagkain ninyo",
     "asks about the whole menu, not a specific food"),
    ("food_category", "cuisine_preference",
     r"filipino|international|pinoy food",
     "cuisine outranks food category (labelling policy rule 2)"),
    ("food_recommendation", "dietary_preference",
     r"spicy|maanghang|doesn't eat pork|hindi kumakain ng baboy",
     "dietary need outranks a general recommendation (labelling policy rule 2)"),
]

LEGACY_TOWNS = r"bansud|bongabong|bulalacao|gloria|mansalay|pinamalayan|roxas|calapan|pola|naujan|victoria|socorro|" \
               r"puerto galera|baco|san teodoro"
LEGACY_LANDMARKS = r"bus terminal|terminal ng bus|church|simbahan|municipal hall|munisipyo|national highway|highway|" \
                   r"port|pantalan|public market|palengke|public school|eskwelahan|town plaza|plaza|town proper|bayan"


def legacy_frame(text: str) -> str:
    """Sentence frame of a legacy row: towns, landmarks, amounts and party sizes masked."""
    t = text.lower()
    t = re.sub(r"^(hmm|so|excuse me( po)?|quick question|hey, quick one|tanong lang|uy|ahm|huy)[,:]?\s*", "", t)
    t = re.sub(LEGACY_TOWNS, "<town>", t)
    t = re.sub(LEGACY_LANDMARKS, "<place>", t)
    t = re.sub(r"(₱|php\s?|p)?\d[\d,]*(\.\d+)?( pesos)?", "<amt>", t)
    t = re.sub(r"(isang libong|tatlong daang|dalawang daang|isang daang|limang daang|singkwenta)( piso| pesos)?", "<amt>", t)
    t = re.sub(r"[^\w<>\s']", " ", t)
    return re.sub(r"\s+", " ", t).strip()


def legacy_groups(df: pd.DataFrame) -> pd.Series:
    """Group legacy rows whose frames are identical or nearly so (Jaccard >= 0.7).

    0.7 keeps near-identical frames together without chaining whole intents into one
    component (at 0.6 a single "thanks" component held 474 of 720 rows)."""
    frames = df["text"].map(legacy_frame)
    group = pd.Series(index=df.index, dtype=object)
    for intent, idx in df.groupby("intent").groups.items():
        uniq = sorted(set(frames[idx]))
        parent = {f: f for f in uniq}

        def find(x):
            while parent[x] != x:
                parent[x] = parent[parent[x]]
                x = parent[x]
            return x

        toks = {f: set(f.split()) for f in uniq}
        for i, a in enumerate(uniq):
            for b in uniq[i + 1:]:
                ta, tb = toks[a], toks[b]
                if len(ta & tb) / len(ta | tb) >= 0.7:
                    parent[find(a)] = find(b)
        roots = {f: find(f) for f in uniq}
        names = {r: f"legacy|{intent}|g{n}" for n, r in enumerate(sorted(set(roots.values())))}
        for i in idx:
            group[i] = names[roots[frames[i]]]
    return group


def load_legacy():
    if not os.path.exists(BACKUP):
        shutil.copy2(ORIGINAL, BACKUP)
    legacy = pd.read_csv(ORIGINAL, encoding="utf-8-sig")
    assert list(legacy.columns) == ["text", "intent", "language"], legacy.columns
    original = legacy.copy()

    log = []
    for frm, to, pattern, reason in LEGACY_RULES:
        mask = (legacy["intent"] == frm) & legacy["text"].str.lower().str.contains(pattern.replace("(", "(?:"), regex=True)
        for i in legacy.index[mask]:
            log.append({"text": legacy.at[i, "text"], "from": frm, "to": to, "reason": reason})
        legacy.loc[mask, "intent"] = to

    legacy["original_language"] = legacy["language"]
    legacy["language"] = legacy["text"].map(detect_language)
    # A legacy English row never becomes Tagalog (and vice versa) on lexicon noise alone;
    # only a move to Taglish (both languages present) is accepted.
    flip = (legacy["language"] != legacy["original_language"]) & (legacy["language"] != "Taglish")
    legacy.loc[flip, "language"] = legacy.loc[flip, "original_language"]

    legacy["conversation_id"] = ""
    legacy["turn"] = 0
    legacy["entities"] = ""
    legacy["source"] = "legacy"
    legacy["group_id"] = legacy_groups(legacy)
    return original, legacy, pd.DataFrame(log)


# ======================================================================================
# 3. Template expansion
# ======================================================================================

_GROUP = re.compile(r"\(([^()]*)\)")
_SLOT = re.compile(r"\{(\w+)\}")


def expand_alternations(template: str, r: random.Random) -> str:
    while True:
        m = _GROUP.search(template)
        if not m:
            return template
        template = template[:m.start()] + r.choice(m.group(1).split("|")) + template[m.end():]


def slot_lang(lang: str, r: random.Random) -> str:
    return r.choice(["en", "tl"]) if lang == "tg" else lang


def amount_surface(v: int, lang: str, r: random.Random) -> str:
    if lang == "tl" and v in T.AMOUNT_WORDS_TL and r.random() < 0.3:
        return r.choice(T.AMOUNT_WORDS_TL[v])
    if lang == "en" and v in T.AMOUNT_WORDS_EN and r.random() < 0.1:
        return r.choice(T.AMOUNT_WORDS_EN[v])
    return r.choice(T.AMOUNT_FORMATS[lang]).format(v=v)


class Filler:
    """Fills {slots} and records the entities each filler contributes."""

    def __init__(self, lang: str, r: random.Random):
        self.lang, self.r = lang, r
        self.used_cats: list[str] = []
        self.used_restos: list[str] = []
        self.gold = {"max_price": None, "min_price": None}
        self.surfaces: list[str] = []

    def __call__(self, m: re.Match) -> str:
        slot, r = m.group(1), self.r
        sl = slot_lang(self.lang, r)
        if slot == "town":
            s = r.choice(T.TOWNS)
            s = s.lower() if r.random() < 0.25 else s
        elif slot == "landmark":
            s = r.choice(T.LANDMARKS[sl])
        elif slot in ("cat", "cat2"):
            slug = r.choice([c for c in T.CATEGORY_TERMS if c not in self.used_cats])
            self.used_cats.append(slug)
            s = r.choice(T.CATEGORY_TERMS[slug][sl])
        elif slot == "dish":
            s = r.choice(T.DISHES)
        elif slot == "cuisine":
            s = r.choice(T.CUISINES[sl])
        elif slot == "diet":
            s = r.choice(T.DIET_ADJ[sl])
        elif slot == "dstmt":
            s = r.choice(T.DIET_STATEMENT[sl])
        elif slot == "meal":
            s = r.choice(T.MEALS[sl])
        elif slot == "who":
            s = r.choice(T.WHO[sl])
        elif slot in ("resto", "resto2"):
            s = r.choice([x for x in T.RESTAURANTS if x not in self.used_restos])
            self.used_restos.append(s)
        elif slot == "amt":
            v = r.choice(T.AMOUNTS)
            self.gold["max_price"] = float(v)
            s = amount_surface(v, sl, r)
        elif slot == "budget":
            v = r.choice(T.AMOUNTS)
            self.gold["max_price"] = float(v)
            s = r.choice(T.BUDGET_PHRASES[self.lang]).format(a=amount_surface(v, "tl" if self.lang == "tl" else "en", r))
        elif slot == "range":
            lo, hi = r.choice(T.RANGES)
            self.gold["max_price"], self.gold["min_price"] = float(hi), float(lo)
            s = r.choice(T.RANGE_FORMATS[sl]).format(lo=lo, hi=hi)
        elif slot == "adj":
            s = r.choice(T.ADJECTIVES[sl])
        elif slot == "occasion":
            s = r.choice(T.OCCASIONS[sl])
        elif slot == "ord":
            s = r.choice(T.ORDINALS[sl])
        elif slot == "n":
            s = r.choice(T.COUNTS[sl])
        elif slot == "term":
            s = r.choice(T.TERMS)
        elif slot == "product":
            s = r.choice(T.PRODUCTS[sl])
        elif slot == "topic":
            s = r.choice(T.TOPICS[sl])
        elif slot == "subject":
            s = r.choice(T.SUBJECTS)
        else:
            raise KeyError(f"unknown slot {slot}")
        self.surfaces.append(s)
        return s


def gold_entities(literal: str, filler: Filler) -> dict:
    """Entities a perfect extractor should return: the union of what each part carries.

    Prices come from the numbers actually inserted; everything else from the slot
    values and the template's own words, each looked up on its own (so context
    effects in the full sentence are what the entity check measures).
    """
    parts = [extractor.extract(literal)] + [extractor.extract(s) for s in filler.surfaces]
    gold: dict = {}
    for key in ("municipality",):
        vals = [getattr(p, key) for p in parts if getattr(p, key)]
        if vals:
            gold[key] = vals[0]
    for key in ("food_categories", "cuisines"):
        vals = sorted({v for p in parts for v in getattr(p, key)})
        if vals:
            gold[key] = vals
    diet = sorted({v for p in parts for v in p.dietary + p.unsupported_dietary} - {"for_sharing", "kid_friendly"})
    if diet:
        gold["dietary"] = diet
    restos = [s for s in filler.surfaces if s in T.RESTAURANTS]
    if restos:
        gold["restaurants"] = restos
    if filler.gold["max_price"] is not None:
        gold["max_price"] = filler.gold["max_price"]
        if filler.gold["min_price"] is not None:
            gold["min_price"] = filler.gold["min_price"]
    else:
        assumed = [p.max_price for p in parts if p.max_price is not None]
        if assumed:
            gold["max_price"] = assumed[0]
    return gold


# ---------------------------------------------------------------------------- noise

SLANG_TL = {"saan": ["san"], "ano": ["anu"], "naman": ["nmn"], "lang": ["lng"], "yung": ["ung"], "kasi": ["kc"],
            "sana": ["sna"], "pwede": ["pwd", "pde"], "dito": ["d2"], "talaga": ["tlga"], "salamat": ["slmt"],
            "gusto": ["gsto"], "ngayon": ["ngaun"], "masarap": ["msarap"], "kayo": ["kau"], "po": ["poh"]}
SLANG_EN = {"please": ["pls", "plz"], "you": ["u"], "your": ["ur"], "are": ["r"], "thanks": ["thx", "tnx"],
            "what's": ["whats"], "i'm": ["im"], "don't": ["dont"], "can't": ["cant"], "restaurant": ["resto"],
            "restaurants": ["restos"], "tonight": ["tonite"], "with": ["w/"], "recommend": ["reco"]}
SLANG_ALL = {**SLANG_TL, **SLANG_EN}
REVERSE_SLANG = {v: k for k, vs in SLANG_ALL.items() for v in vs}
REVERSE_SLANG.update({"whats": "what s", "im": "i m", "dont": "don t", "cant": "can t", "w": "with"})

FILLER_TOKENS = {"po", "poh", "opo", "please", "pls", "plz", "ah", "ahm", "uhm", "um", "hmm", "eh", "oh", "uy", "huy",
                 "hoy", "hi", "hello", "hey", "manoy", "manay", "kuya", "ate", "boss", "bes", "beh", "pre", "tol",
                 "sir", "maam", "dineai", "bot", "teka", "so", "okay", "ok", "sige", "asap", "thanks", "thank",
                 "salamat"}
FILLER_PHRASES = re.compile(r"\b(excuse me|quick question( lang)?|tanong lang|pasensya na|good evening|"
                            r"magandang umaga|if any|thank you|thanks po)\b")


def canonical_key(text: str, intent: str) -> str:
    """Near-duplicate key: two rows with the same key carry the same information."""
    key = dedupe_key(text)
    words = [REVERSE_SLANG.get(w, w) for w in key.split()]
    key = " ".join(words)
    key = re.sub(r"\b(po|poh|opo|dineai|bot)\b", " ", key)
    if intent not in SOCIAL_INTENTS:
        key = FILLER_PHRASES.sub(" ", key)
        key = " ".join(w for w in key.split() if w not in FILLER_TOKENS)
    key = re.sub(r"\s+", " ", key).strip()
    return key or dedupe_key(text)


_PROTECTED = {w for slug in T.CATEGORY_TERMS.values() for terms in slug.values() for t in terms for w in tokens(t)} | \
             {w for t in T.TOWNS for w in tokens(t)} | {w for d in T.DISHES for w in tokens(d)} | \
             {w for r in T.RESTAURANTS for w in tokens(r)} | {w for c in T.CUISINES["en"] for w in tokens(c)} | \
             {w for ds in T.DIET_ADJ.values() for d in ds for w in tokens(d)} | \
             {w for ds in T.DIET_STATEMENT.values() for d in ds for w in tokens(d)} | \
             {"pesos", "peso", "piso", "php", "below", "under", "less", "than", "hanggang", "pababa", "budget",
              "around", "within", "between", "lalagpas", "hihigit", "singkwenta", "daan", "daang", "sandaang",
              "cheap", "cheaper", "cheapest", "affordable", "mura", "murang", "pinakamura", "pinakamurang"}


def typo(word: str, r: random.Random) -> str:
    i = r.randrange(1, len(word) - 1)
    op = r.choice(["swap", "drop", "double"])
    if op == "swap":
        return word[:i] + word[i + 1] + word[i] + word[i + 2:]
    if op == "drop":
        return word[:i] + word[i + 1:]
    return word[:i] + word[i] + word[i:]


def add_noise(text: str, lang: str, intent: str, fragment: bool, r: random.Random) -> str:
    if intent in REQUEST_INTENTS and r.random() < (0.08 if fragment else 0.22):
        text = r.choice(T.PREFIXES[lang]) + text
    if intent in REQUEST_INTENTS and r.random() < (0.06 if fragment else 0.15):
        stripped = text.rstrip("?.!")
        end = text[len(stripped):]
        text = stripped + r.choice(T.SUFFIXES[lang]) + end
    if r.random() < 0.18:
        table = SLANG_TL if lang == "tl" else SLANG_EN if lang == "en" else SLANG_ALL
        out = []
        for w in text.split(" "):
            core = w.lower().strip("?.!,")
            if core in table and r.random() < 0.6:
                rep = r.choice(table[core])
                w = w.lower().replace(core, rep, 1)
            out.append(w)
        text = " ".join(out)
    if r.random() < 0.04 and len(text.split(" ")) >= 3:
        words = text.split(" ")
        cand = [i for i, w in enumerate(words) if len(w) >= 5 and w.isalpha() and w.lower() not in _PROTECTED]
        if cand:
            i = r.choice(cand)
            words[i] = typo(words[i], r)
            text = " ".join(words)
    # casing and end punctuation
    x = r.random()
    if x < 0.40:
        text = text.lower()
    elif x < 0.42:
        text = text.upper()
    else:
        text = text[:1].upper() + text[1:]
    y = r.random()
    if y < 0.33:
        text = text.rstrip("?.!")
    elif y < 0.37 and text.endswith("?"):
        text = text + "?"
    return re.sub(r"\s+", " ", text).strip()


# ---------------------------------------------------------------------------- template registry

def build_registry():
    """Every template with an id, its intent/language and whether it is a follow-up fragment."""
    reg = []
    for intent, by_lang in T.TEMPLATES.items():
        for lang, items in by_lang.items():
            for n, tpl in enumerate(items):
                frag = tpl.startswith("~")
                reg.append({"id": f"tpl|{intent}|{lang}|{n}", "intent": intent, "lang": lang,
                            "template": tpl.lstrip("~"), "fragment": frag})
    return reg


def assign_splits(items: list, key, weight=lambda x: 1.0, r: random.Random | None = None) -> dict:
    """Split assignment per stratum (e.g. intent x language): groups are taken largest
    first and each goes to the split furthest below its target share, so every stratum
    keeps roughly 70/15/15 while no group straddles two splits. If a stratum with 3+
    groups leaves validation or test empty, its smallest training group is moved there."""
    r = r or random.Random(SEED)
    out = {}
    strata = defaultdict(list)
    for it in items:
        strata[key(it)].append(it)
    for stratum in sorted(strata, key=str):
        group = strata[stratum][:]
        r.shuffle(group)
        group.sort(key=weight, reverse=True)
        total = sum(weight(g) for g in group)
        load = {s: 0.0 for s in SPLIT_RATIOS}
        for g in group:
            pick = max(SPLIT_RATIOS, key=lambda s: SPLIT_RATIOS[s] * total - load[s])
            out[g["id"]] = pick
            load[pick] += weight(g)
        if len(group) >= 3:
            for needed in ("test", "validation"):
                if load[needed] == 0:
                    train_groups = [g for g in group if out[g["id"]] == "train"]
                    if len(train_groups) > 1:
                        smallest = min(train_groups, key=weight)
                        out[smallest["id"]] = needed
                        load[needed] += weight(smallest)
                        load["train"] -= weight(smallest)
    return out


# ---------------------------------------------------------------------------- generation

class Generator:
    def __init__(self, seen_keys: dict):
        self.registry = build_registry()
        # Fragments and full messages are split separately so every split has both.
        self.split_of = assign_splits(self.registry, key=lambda t: (t["intent"], t["lang"], t["fragment"]))
        self.by_pool = defaultdict(list)
        for t in self.registry:
            self.by_pool[(t["intent"], t["lang"], t["fragment"], self.split_of[t["id"]])].append(t)
            self.by_pool[(t["intent"], t["lang"], t["fragment"], "*")].append(t)
        self.seen = seen_keys      # canonical key -> intent
        self.used = Counter()      # renders per template
        self.stats = Counter()

    def render(self, tpl: dict, lang_override: str | None = None):
        lang = lang_override or tpl["lang"]
        text = expand_alternations(tpl["template"], rng)
        filler = Filler(lang, rng)
        literal = _SLOT.sub(" ", text)
        text = _SLOT.sub(filler, text)
        if tpl["intent"] in CONTEXT_INTENTS and not tpl["fragment"] and rng.random() < 0.3:
            stripped = text.rstrip("?.!")
            clause = rng.choice(T.CONTEXT_CLAUSES[slot_lang(lang, rng)])
            joiner = ", " if clause.startswith(("since", "kasi", "while", "habang")) else " "
            text = stripped + joiner + clause + text[len(stripped):]
        gold = gold_entities(literal, filler)
        clean = text
        text = add_noise(text, lang, tpl["intent"], tpl["fragment"], rng)
        return text, gold, clean

    def try_unique(self, tpl: dict, attempts: int = 12):
        """Render until the CLEAN sentence is new. Uniqueness is decided before casing,
        slang and typo noise, so noise only varies the surface of rows that are already
        distinct and can never be used to manufacture extra rows."""
        for _ in range(attempts):
            text, gold, clean = self.render(tpl)
            key = canonical_key(clean, tpl["intent"])
            noisy_key = canonical_key(text, tpl["intent"])
            if key in self.seen or noisy_key in self.seen:
                self.stats["rejected_near_duplicate_during_generation"] += 1
                continue
            self.seen[key] = tpl["intent"]
            self.seen[noisy_key] = tpl["intent"]
            self.used[tpl["id"]] += 1
            return text, gold
        return None

    def row(self, text, intent, gold, tpl, conv="", turn=0):
        return {"text": text, "intent": intent, "language": detect_language(text, T.RESTAURANTS),
                "template_language": tpl["lang"], "conversation_id": conv, "turn": turn,
                "entities": json.dumps(gold, ensure_ascii=False, sort_keys=True) if gold else "{}",
                "source": "generated_conversation" if conv else "generated", "group_id": tpl["id"],
                "split": self.split_of[tpl["id"]]}

    # ------------------------------------------------------------ conversations
    def pick_template(self, intent, lang, fragment, split):
        langs = [lang] + [l for l in ("tg", "en", "tl") if l != lang]
        for l in langs:
            pool = [t for t in self.by_pool[(intent, l, fragment, split)] if self.used[t["id"]] < MAX_PER_TEMPLATE * 2]
            if pool:
                return rng.choice(pool)
        return None

    def conversations(self, n: int):
        rows = []
        for c in range(n):
            split = rng.choices(list(SPLIT_RATIOS), weights=list(SPLIT_RATIOS.values()))[0]
            lang = rng.choices(list(LANG_SHARE), weights=list(LANG_SHARE.values()))[0]
            conv_id = f"conv_{c + 1:05d}"
            plan = []
            if rng.random() < 0.3:
                plan.append(("greeting", False))
            opener = rng.choices(list(T.CONVERSATION_OPENERS), weights=list(T.CONVERSATION_OPENERS.values()))[0]
            plan.append((opener, False))
            used = {opener}
            for _ in range(rng.choice([0, 1, 1, 2, 2, 3])):
                options = {k: v for k, v in T.CONVERSATION_REFINEMENTS.items() if k not in used}
                pick = rng.choices(list(options), weights=list(options.values()))[0]
                used.add(pick)
                plan.append((pick, True))
            for _ in range(rng.choice([0, 1, 1, 2])):
                pick = rng.choices(list(T.CONVERSATION_FOLLOW_UPS), weights=list(T.CONVERSATION_FOLLOW_UPS.values()))[0]
                plan.append((pick, rng.random() < 0.75))
            if rng.random() < 0.12 and len(plan) >= 2:
                plan.insert(rng.randrange(1, len(plan)) + 1, ("general_conversation", True))
            ending = rng.random()
            if ending < 0.35:
                plan.append(("thanks", rng.random() < 0.6))
            elif ending < 0.6:
                plan.append(("goodbye", rng.random() < 0.6))
            elif ending < 0.7:
                plan += [("thanks", True), ("goodbye", False)]

            turn = 0
            for intent, fragment in plan:
                turn_lang = "tg" if (lang != "tg" and rng.random() < 0.15) else lang
                tpl = self.pick_template(intent, turn_lang, fragment, split) or \
                    self.pick_template(intent, turn_lang, not fragment, split)
                if tpl is None:
                    self.stats["conversation_turns_skipped_no_template"] += 1
                    continue
                got = self.try_unique(tpl)
                if got is None:
                    self.stats["conversation_turns_skipped_duplicate"] += 1
                    continue
                turn += 1
                rows.append(self.row(got[0], intent, got[1], tpl, conv_id, turn))
            if turn < 2:
                # A one-turn "conversation" is just a single message.
                for row in rows[-turn:] if turn else []:
                    row["conversation_id"], row["turn"], row["source"] = "", 0, "generated"
        return rows

    # ------------------------------------------------------------ single turns
    def single_turns(self, needed: dict):
        rows = []
        for intent, count in needed.items():
            if count <= 0:
                continue
            for lang, share in LANG_SHARE.items():
                want = round(count * share)
                pool = [t for t in self.by_pool[(intent, lang, False, "*")]]
                if not pool:
                    continue
                per = max(1, math.ceil(want / len(pool)))
                got = 0
                for cap in (per, min(MAX_PER_TEMPLATE, per * 2), MAX_PER_TEMPLATE):
                    order = pool[:]
                    rng.shuffle(order)
                    for tpl in order:
                        while got < want and self.used[tpl["id"]] < cap:
                            res = self.try_unique(tpl)
                            if res is None:
                                break
                            rows.append(self.row(res[0], intent, res[1], tpl))
                            got += 1
                    if got >= want:
                        break
                self.stats[f"shortfall|{intent}|{lang}"] = max(0, want - got)
        return rows


# ======================================================================================
# 5. Quality control
# ======================================================================================

def quality_control(df: pd.DataFrame, stats: dict) -> pd.DataFrame:
    stats["qc_input_rows"] = int(len(df))
    # Schema / missing / malformed
    stats["missing_values"] = {c: int(df[c].isna().sum()) for c in ["text", "intent", "language"]}
    df = df.dropna(subset=["text", "intent", "language"]).copy()
    df["text"] = df["text"].astype(str).str.replace(r"\s+", " ", regex=True).str.strip()
    malformed = df["text"].str.len().lt(2) | ~df["text"].str.contains(r"[A-Za-zñÑ?]", regex=True) & \
        (df["intent"] != "fallback")
    stats["malformed_removed"] = int(malformed.sum())
    df = df[~malformed]
    unknown = ~df["intent"].isin(TARGETS)
    stats["unknown_intent_removed"] = int(unknown.sum())
    df = df[~unknown]

    # Exact duplicates (case/punctuation/spacing-insensitive)
    df["dedupe_key"] = df["text"].map(dedupe_key)
    exact = df.duplicated(subset=["dedupe_key"], keep="first")
    stats["exact_duplicates_removed"] = int(exact.sum())
    df = df[~exact]

    # Conflicting labels: same near-duplicate key, different intents -> all removed
    df["canonical_key"] = [canonical_key(t, i) for t, i in zip(df["text"], df["intent"])]
    labels_per_key = df.groupby("canonical_key")["intent"].nunique()
    conflict_keys = set(labels_per_key[labels_per_key > 1].index)
    conflicts = df[df["canonical_key"].isin(conflict_keys)]
    conflicts.sort_values("canonical_key")[["text", "intent", "source", "canonical_key"]].to_csv(
        f"{REPORTS}/label_conflicts_removed.csv", index=False, encoding="utf-8")
    stats["conflicting_label_rows_removed"] = int(len(conflicts))
    df = df[~df["canonical_key"].isin(conflict_keys)]

    # Near duplicates
    near = df.duplicated(subset=["canonical_key"], keep="first")
    stats["near_duplicates_removed"] = int(near.sum())
    stats["near_duplicates_removed_by_source"] = df[near]["source"].value_counts().to_dict()
    df = df[~near]

    # Conversations that lost turns: renumber; drop ones left with a single turn
    conv = df[df["conversation_id"] != ""].copy()
    conv["turn"] = conv.groupby("conversation_id").cumcount() + 1
    df.loc[conv.index, "turn"] = conv["turn"]
    sizes = df[df["conversation_id"] != ""].groupby("conversation_id").size()
    single = sizes[sizes < 2].index
    m = df["conversation_id"].isin(single)
    df.loc[m, ["conversation_id", "turn", "source"]] = ["", 0, "generated"]
    stats["final_rows"] = int(len(df))
    return df


def leakage_report(df: pd.DataFrame) -> dict:
    out = {}
    for a, b in [("train", "validation"), ("train", "test"), ("validation", "test")]:
        ka = set(df[df["split"] == a]["canonical_key"])
        kb = set(df[df["split"] == b]["canonical_key"])
        ga = set(df[df["split"] == a]["group_id"])
        gb = set(df[df["split"] == b]["group_id"])
        ca = set(df[(df["split"] == a) & (df["conversation_id"] != "")]["conversation_id"])
        cb = set(df[(df["split"] == b) & (df["conversation_id"] != "")]["conversation_id"])
        out[f"{a}_vs_{b}"] = {"shared_texts": len(ka & kb), "shared_frames": len(ga & gb),
                              "shared_conversations": len(ca & cb)}
    return out


# ======================================================================================
# main
# ======================================================================================

def main():
    os.makedirs(REPORTS, exist_ok=True)
    stats: dict = {"seed": SEED}

    original, legacy, relabels = load_legacy()
    relabels.to_csv(f"{REPORTS}/legacy_relabels.csv", index=False, encoding="utf-8")
    stats["original_rows"] = int(len(original))
    stats["original_intents"] = original["intent"].value_counts().sort_index().to_dict()
    stats["original_languages"] = original["language"].value_counts().to_dict()
    stats["legacy_relabelled"] = relabels.groupby(["from", "to"]).size().rename("rows").reset_index().to_dict("records")
    stats["legacy_language_changes"] = (legacy["language"] != legacy["original_language"]).sum().item()
    stats["legacy_groups"] = int(legacy["group_id"].nunique())

    # Legacy split: whole frame groups, stratified by intent x language.
    groups = legacy.groupby("group_id").agg(intent=("intent", "first"), language=("original_language", "first"),
                                            size=("text", "size")).reset_index()
    group_items = [{"id": g.group_id, "intent": g.intent, "lang": g.language, "size": g.size}
                   for g in groups.itertuples()]
    legacy_split = assign_splits(group_items, key=lambda g: g["intent"], weight=lambda g: g["size"])
    legacy["split"] = legacy["group_id"].map(legacy_split)

    seen = {}
    for t, i in zip(legacy["text"], legacy["intent"]):
        seen.setdefault(canonical_key(t, i), i)

    seen_legacy = dict(seen)
    gen = Generator(seen)
    conv_rows = gen.conversations(N_CONVERSATIONS)
    # Legacy rows that survive near-duplicate removal (one per canonical key).
    legacy_unique = Counter(seen_legacy.values())
    have = legacy_unique + Counter(r["intent"] for r in conv_rows)
    needed = {i: TARGETS[i] - have.get(i, 0) for i in TARGETS}
    single_rows = gen.single_turns(needed)
    stats["generation"] = dict(gen.stats)
    stats["templates"] = {"total": len(gen.registry),
                          "fragments": sum(t["fragment"] for t in gen.registry),
                          "by_split": Counter(gen.split_of.values())}

    generated = pd.DataFrame(conv_rows + single_rows)
    legacy_out = legacy.assign(template_language="")
    expanded = pd.concat([legacy_out.drop(columns=["original_language"]), generated], ignore_index=True)
    expanded["turn"] = expanded["turn"].astype(int)
    expanded[COLUMNS].to_csv(EXPANDED, index=False, encoding="utf-8")
    stats["expanded_rows"] = int(len(expanded))

    final = quality_control(expanded, stats)
    stats["leakage"] = leakage_report(final)

    # Schema validation
    assert set(final["intent"]) == set(TARGETS), set(TARGETS) ^ set(final["intent"])
    assert set(final["language"]) <= {"English", "Tagalog", "Taglish"}
    assert set(final["split"]) == set(SPLIT_RATIOS)
    assert final["text"].str.len().min() >= 2
    assert not final[COLUMNS].drop(columns=["conversation_id", "entities"]).isna().any().any()
    for k, v in stats["leakage"].items():
        assert v["shared_texts"] == 0 and v["shared_frames"] == 0 and v["shared_conversations"] == 0, (k, v)

    final = final.sort_values(["split", "source", "conversation_id", "turn"], kind="stable")
    final[COLUMNS].to_csv(FINAL, index=False, encoding="utf-8")

    stats["final_intents"] = final["intent"].value_counts().sort_index().to_dict()
    stats["final_languages"] = final["language"].value_counts().to_dict()
    stats["final_sources"] = final["source"].value_counts().to_dict()
    stats["final_splits"] = final["split"].value_counts().to_dict()
    stats["conversations"] = {
        "count": int(final.loc[final["conversation_id"] != "", "conversation_id"].nunique()),
        "turn_rows": int((final["conversation_id"] != "").sum()),
        "turns_per_conversation": final[final["conversation_id"] != ""].groupby("conversation_id").size()
        .describe().round(2).to_dict(),
    }
    gen_rows = final[final["source"] != "legacy"]
    stats["template_language_vs_detected"] = pd.crosstab(
        expanded.loc[gen_rows.index, "template_language"], gen_rows["language"]).to_dict()
    with open(f"{REPORTS}/build_stats.json", "w", encoding="utf-8") as f:
        json.dump(stats, f, indent=2, ensure_ascii=False, default=lambda o: dict(o) if isinstance(o, Counter) else str(o))

    print(f"original rows: {stats['original_rows']}")
    print(f"expanded rows (before QC): {stats['expanded_rows']}")
    print(f"final rows: {stats['final_rows']}")
    print("removed:", {k: stats[k] for k in ["malformed_removed", "exact_duplicates_removed",
                                             "conflicting_label_rows_removed", "near_duplicates_removed"]})
    print("intents:", stats["final_intents"])
    print("languages:", stats["final_languages"])
    print("splits:", stats["final_splits"])
    print("conversations:", stats["conversations"]["count"], "turn rows:", stats["conversations"]["turn_rows"])
    short = {k: v for k, v in stats["generation"].items() if k.startswith("shortfall") and v}
    if short:
        print("shortfalls:", short)


if __name__ == "__main__":
    main()
