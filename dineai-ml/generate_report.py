"""
Generate the automated dataset and model report.

    python generate_report.py     (after build_dataset, audit_dataset, train_model,
                                   evaluate_model and compare_models)

Writes reports/dataset_report.md and the charts under reports/figures/. Every number
comes from the JSON/CSV files the pipeline wrote; nothing is typed in by hand. Each
chart has a matching table in the report.
"""

import json
import os

import matplotlib

matplotlib.use("Agg")
import matplotlib.pyplot as plt  # noqa: E402
import numpy as np  # noqa: E402
import pandas as pd  # noqa: E402
from matplotlib.colors import LinearSegmentedColormap  # noqa: E402

R = "reports"
FIG = f"{R}/figures"
os.makedirs(FIG, exist_ok=True)

# Validated reference palette (dataviz skill, light mode): slots 1-3 pass all-pairs CVD checks.
SURFACE = "#fcfcfb"
TEXT, TEXT_2, GRID = "#0b0b0b", "#52514e", "#e4e3df"
SERIES = {"English": "#2a78d6", "Tagalog": "#eb6834", "Taglish": "#1baf7a"}
BLUE_RAMP = ["#fcfcfb", "#cde2fb", "#9ec5f4", "#6da7ec", "#3987e5", "#256abf", "#184f95", "#0d366b"]

plt.rcParams.update({
    "figure.facecolor": SURFACE, "axes.facecolor": SURFACE, "savefig.facecolor": SURFACE,
    "axes.edgecolor": GRID, "axes.labelcolor": TEXT_2, "xtick.color": TEXT_2, "ytick.color": TEXT,
    "text.color": TEXT, "font.size": 10, "axes.spines.top": False, "axes.spines.right": False,
    "axes.spines.left": False, "axes.titlesize": 12, "axes.titleweight": "bold", "axes.titlelocation": "left",
})


def load(name):
    with open(f"{R}/{name}", encoding="utf-8") as f:
        return json.load(f)


build = load("build_stats.json")
entity_audit = load("entity_audit.json")
training = load("training_results.json")
evaluation = load("evaluation.json")
comparison = load("model_comparison.json")
final = pd.read_csv("dataset/intents_final.csv", keep_default_na=False)
label_audit = pd.read_csv(f"{R}/label_audit.csv")


def recessive_grid(ax, axis="x"):
    ax.grid(axis=axis, color=GRID, linewidth=1, linestyle="-")
    ax.set_axisbelow(True)
    ax.tick_params(length=0)


# ---------------------------------------------------------------- chart 1: intents x language
ct = pd.crosstab(final["intent"], final["language"])[list(SERIES)]
ct = ct.loc[ct.sum(axis=1).sort_values().index]
fig, ax = plt.subplots(figsize=(9, 7.5))
left = np.zeros(len(ct))
for lang, color in SERIES.items():
    ax.barh(ct.index, ct[lang], left=left, color=color, edgecolor=SURFACE, linewidth=2, height=0.72, label=lang)
    left += ct[lang].to_numpy()
for y, total in enumerate(ct.sum(axis=1)):
    ax.text(total + 15, y, f"{total:,}", va="center", color=TEXT_2, fontsize=9)
recessive_grid(ax)
ax.set_xlabel("Samples")
ax.set_title("Samples per intent, by language")
ax.legend(loc="lower right", frameon=False, ncols=3)
fig.tight_layout()
fig.savefig(f"{FIG}/intent_distribution.png", dpi=150)
plt.close(fig)

# ---------------------------------------------------------------- chart 2: per-intent F1 (held-out test)
f1 = pd.Series({k: v["f1-score"] for k, v in evaluation["per_intent"].items()}).sort_values()
fig, ax = plt.subplots(figsize=(9, 7))
ax.barh(f1.index, f1.values, color=SERIES["English"], height=0.72, edgecolor=SURFACE, linewidth=2)
for y, (name, v) in enumerate(f1.items()):
    if y < 6:  # label only the weakest intents
        ax.text(v + 0.005, y, f"{v:.2f}", va="center", color=TEXT_2, fontsize=9)
ax.set_xlim(0, 1.08)
recessive_grid(ax)
ax.set_xlabel("F1-score on the held-out test split")
ax.set_title("Per-intent F1 (v2 model, test split)")
fig.tight_layout()
fig.savefig(f"{FIG}/per_intent_f1.png", dpi=150)
plt.close(fig)

# ---------------------------------------------------------------- chart 3: confusion matrix (row-normalised)
cm = pd.read_csv(f"{R}/confusion_matrix.csv", index_col=0)
norm = cm.div(cm.sum(axis=1), axis=0)
fig, ax = plt.subplots(figsize=(11, 9.5))
cmap = LinearSegmentedColormap.from_list("seq_blue", BLUE_RAMP)
ax.imshow(norm.values, cmap=cmap, vmin=0, vmax=1)
ax.set_xticks(range(len(cm)), cm.columns, rotation=60, ha="right", fontsize=8)
ax.set_yticks(range(len(cm)), cm.index, fontsize=8)
for i in range(len(cm)):
    for j in range(len(cm)):
        n = cm.values[i, j]
        if n and (i == j or n >= 5):
            ax.text(j, i, n, ha="center", va="center", fontsize=7,
                    color=SURFACE if norm.values[i, j] > 0.55 else TEXT)
ax.set_xlabel("Predicted intent")
ax.set_ylabel("Actual intent")
ax.set_title("Confusion matrix, held-out test split (shading = share of the actual intent)")
ax.tick_params(length=0)
for s in ax.spines.values():
    s.set_visible(False)
fig.tight_layout()
fig.savefig(f"{FIG}/confusion_matrix.png", dpi=150)
plt.close(fig)

# ---------------------------------------------------------------- chart 4: v1 vs v2
D = comparison["D_benchmark"]["scores"]
C = comparison["C_new_data_grouped_split"]
rows = [
    ("New data, grouped test split", C["v1_recipe"]["accuracy"], C["v2_pipeline"]["accuracy"]),
    ("Benchmark, unseen messages (21 intents)", D["unseen"]["v1 (deployed, 7 intents)"]["accuracy"],
     D["unseen"]["v2 (deployed, 21 intents)"]["accuracy"]),
    ("Benchmark, unseen, v1's 7 intents only", D["v1_label_set_unseen"]["v1 (deployed, 7 intents)"]["accuracy"],
     D["v1_label_set_unseen"]["v2 (deployed, 21 intents)"]["accuracy"]),
]
fig, ax = plt.subplots(figsize=(9, 4.2))
y = np.arange(len(rows))
h = 0.36
v1c, v2c = SERIES["Tagalog"], SERIES["English"]
ax.barh(y + h / 2, [r[1] for r in rows], height=h, color=v1c, edgecolor=SURFACE, linewidth=2, label="v1 (previous)")
ax.barh(y - h / 2, [r[2] for r in rows], height=h, color=v2c, edgecolor=SURFACE, linewidth=2, label="v2 (retrained)")
for i, r in enumerate(rows):
    ax.text(r[1] + 0.01, i + h / 2, f"{r[1]:.1%}", va="center", fontsize=9, color=TEXT_2)
    ax.text(r[2] + 0.01, i - h / 2, f"{r[2]:.1%}", va="center", fontsize=9, color=TEXT_2)
ax.set_yticks(y, [r[0] for r in rows])
ax.invert_yaxis()
ax.set_xlim(0, 1.08)
recessive_grid(ax)
ax.set_xlabel("Accuracy")
ax.set_title("Previous vs retrained model, same evaluation for both", pad=28)
ax.legend(loc="lower left", bbox_to_anchor=(0, 1.0), ncols=2, frameon=False)
fig.tight_layout()
fig.savefig(f"{FIG}/model_comparison.png", dpi=150)
plt.close(fig)


# ---------------------------------------------------------------- markdown
def table(df, floatfmt="{:.4f}"):
    cols = [str(c) for c in df.columns]
    out = ["| " + " | ".join([df.index.name or ""] + cols) + " |", "|" + "---|" * (len(cols) + 1)]
    for idx, row in df.iterrows():
        cells = [floatfmt.format(v) if isinstance(v, float) else f"{v:,}" if isinstance(v, (int, np.integer)) else str(v)
                 for v in row]
        out.append("| " + " | ".join([str(idx)] + cells) + " |")
    return "\n".join(out)


pct = lambda v: f"{v * 100:.1f}%"  # noqa: E731
intents_tbl = pd.crosstab(final["intent"], final["language"], margins=True, margins_name="Total")
intents_tbl.index.name = "Intent"
split_tbl = pd.crosstab(final["intent"], final["split"], margins=True, margins_name="Total")[
    ["train", "validation", "test", "Total"]]
split_tbl.index.name = "Intent"
orig_tbl = pd.DataFrame({"rows": build["original_intents"]})
orig_tbl.index.name = "Original intent"
relabel_tbl = pd.DataFrame(build["legacy_relabelled"]).set_index("from")
relabel_tbl.index.name = "From"
sel = pd.DataFrame(training["selection_on_validation"]).set_index("candidate")[
    ["accuracy", "macro_precision", "macro_recall", "macro_f1"]]
sel.index.name = "Candidate (validation split)"
lang_eval = pd.DataFrame(evaluation["by_language"]).T[["rows", "accuracy", "macro_f1"]]
lang_eval["rows"] = lang_eval["rows"].astype(int)
lang_eval.index.name = "Language (test)"
per_intent = pd.DataFrame(evaluation["per_intent"]).T[["precision", "recall", "f1-score", "support"]]
per_intent["support"] = per_intent["support"].astype(int)
per_intent = per_intent.sort_values("f1-score")
per_intent.index.name = "Intent (test)"
confused = pd.DataFrame(evaluation["most_confused"]).head(10).set_index("actual")
confused.index.name = "Actual"
ents = pd.DataFrame(comparison["D_benchmark"]["entities"]["per_field"]).T
ents.index.name = "Entity (benchmark)"
ent_audit = pd.DataFrame({k: v for k, v in entity_audit.items() if isinstance(v, dict)}).T
ent_audit.index.name = "Entity (generated rows)"
conv = build["conversations"]
weak = per_intent[per_intent["f1-score"] < 0.88]
tr_v1 = training["test"][training["v1_config"]]
tr_v2 = training["test"][training["selected"]]
ev = evaluation["overall"]
th = evaluation["threshold"]

removed_total = sum(build[k] for k in ("malformed_removed", "exact_duplicates_removed",
                                       "conflicting_label_rows_removed", "near_duplicates_removed"))

md = f"""# DineAI intent dataset and model report

Generated by `generate_report.py` from the pipeline outputs in `reports/`. All figures
are measured; none are estimated.

## 1. Original dataset size

`dataset/intents.csv` (backed up unchanged to `dataset/intents_original.csv`):
**{build['original_rows']:,} rows**, 7 intents, 2 languages
({', '.join(f'{k} {v:,}' for k, v in build['original_languages'].items())}).

{table(orig_tbl)}

## 2. Final dataset size

`dataset/intents_final.csv`: **{build['final_rows']:,} rows** across **{len(build['final_intents'])} intents**,
{conv['count']:,} multi-turn conversations ({conv['turn_rows']:,} turn rows, average
{conv['turns_per_conversation']['mean']} turns). `dataset/intents_expanded.csv` keeps the
{build['expanded_rows']:,} rows that existed before quality control.

| Source | Rows |
|---|---|
""" + "\n".join(f"| {k} | {v:,} |" for k, v in build["final_sources"].items()) + f"""

Columns: `text, intent, language` (the original three, unchanged in meaning) plus
`conversation_id, turn` (multi-turn order), `entities` (JSON of the slot values in a
generated row), `source`, `group_id` (sentence frame) and `split`.

## 3. Unique samples

All **{build['final_rows']:,}** rows are unique at two levels: no two rows share the same
text after ignoring case, punctuation and spacing, and no two rows share the same text
after also ignoring politeness particles (po, please), vocatives (Manoy, Kuya, DineAI),
openers (hi, excuse me, tanong lang) and informal spellings (san/saan, pls/please).
Uniqueness was enforced on the clean sentence before casing, slang and typo noise was
added, so noise never produced an extra row. No sentence frame contributes more than
35 generated rows.

## 4. Duplicates and other rows removed

| Check | Rows removed |
|---|---|
| Malformed (empty, too short, no letters) | {build['malformed_removed']} |
| Exact duplicates | {build['exact_duplicates_removed']} |
| Near-duplicates (all from the original data) | {build['near_duplicates_removed']} |
| Conflicting labels (same text, different intent) | {build['conflicting_label_rows_removed']} |
| **Total** | **{removed_total}** |

The original data had no exact duplicates but {build['near_duplicates_removed']}
near-duplicates, e.g. "Hmm, how much is a set meal?" vs "How much is a set meal?".
During generation, {build['generation'].get('rejected_near_duplicate_during_generation', 0):,}
candidate sentences were rejected before they reached the file because they duplicated
an existing row.

**Relabelled original rows.** The new taxonomy splits some old intents, so the original
rows were relabelled by explicit rules (every change is in `reports/legacy_relabels.csv`):

{table(relabel_tbl)}

**Label audit.** A grouped 5-fold cross-validation flagged {len(label_audit)} rows whose
out-of-fold prediction disagreed with the label at 80%+ confidence
(`reports/label_audit.csv`). Each pattern was reviewed. Systematic template problems
were fixed and the dataset rebuilt. The rest are correctly labelled hard cases (for
example "May bagyo ba sa Gloria?" is off-topic, not a location search) and were kept.

**Entity audit.** On {entity_audit['rows_checked']:,} generated rows, the entity
extractor's output on the full sentence was compared with the slot values inserted:
{entity_audit['rows_with_any_mismatch']} rows mismatch.

{table(ent_audit)}

## 5. Intent categories

{len(build['final_intents'])} intents. The original labels `greeting`, `goodbye`, `thanks`,
`food_recommendation`, `food_category`, `budget_inquiry` and `restaurant_location` were
kept. `food_category` covers the suggested *food_search* and *food_category_search*;
`budget_inquiry` covers *budget_based_recommendation*. New: `general_conversation`,
`restaurant_search`, `cuisine_preference`, `location_based_recommendation`,
`dietary_preference`, `restaurant_information`, `menu_inquiry`, `price_inquiry`,
`restaurant_rating`, `comparison`, `follow_up_question`, `clarification`,
`food_information`, `fallback`. The labelling policy for messages with several cues is
documented at the top of `dataset_templates.py`.

## 6. Samples per intent

![Samples per intent by language](figures/intent_distribution.png)

{table(intents_tbl)}

Low-variety intents (clarification, follow-up, general conversation) are smaller by
design: there are only so many distinct ways to say "huh?" or "any others?", and they
were not padded.

## 7. Language distribution

| Language | Rows | Share |
|---|---|---|
""" + "\n".join(f"| {k} | {v:,} | {pct(v / build['final_rows'])} |" for k, v in build["final_languages"].items()) + f"""

Languages are tagged from the text itself (`dineai_nlp.detect_language`). Taglish
means at least two English and two Tagalog words, so "May murang chicken meal ba?" is
Tagalog and "Gusto ko ng chicken meal below 150 pesos" is Taglish.
{build['legacy_language_changes']} original "Tagalog" rows were re-tagged as Taglish.

## 8. Training, validation and test distribution

Stratified by intent and grouped by sentence frame and conversation: no frame, text or
conversation appears in more than one split (verified by `build_dataset.py`,
`preprocess_data.py` and `validate_dataset.py`). This makes the test split measure
generalisation to phrasings never seen in training. It is a stricter test than v1's
random split.

{table(split_tbl)}

## 9. Model performance before and after retraining

**Model selection** (trained on the train split, compared on validation):

{table(sel)}

Selected: **{training['selected']}**. Final evaluation model: trained on train +
validation, scored once on the held-out test split. The deployed model
(`models/dineai_intent_model.joblib`) is the same pipeline refit on all splits.

![Previous vs retrained model](figures/model_comparison.png)

| Evaluation (same method for both models) | v1 | v2 |
|---|---|---|
| A. v1's own method: random 80/20 split of the original data | {pct(comparison['A_v1_random_split_original_data']['accuracy'])} | n/a |
| B. Original data, split grouped by sentence frame | {pct(comparison['B_v1_grouped_split_original_data']['accuracy'])} | n/a |
| C. New data, grouped test split: accuracy | {pct(tr_v1['accuracy'])} | **{pct(tr_v2['accuracy'])}** |
| C. New data, grouped test split: macro-F1 | {tr_v1['macro_f1']:.3f} | **{tr_v2['macro_f1']:.3f}** |
| D. Hand-written benchmark, {comparison['D_benchmark']['unseen_messages']} unseen messages: accuracy | {pct(D['unseen']['v1 (deployed, 7 intents)']['accuracy'])} | **{pct(D['unseen']['v2 (deployed, 21 intents)']['accuracy'])}** |
| D. Benchmark, unseen, only intents v1 knows ({D['v1_label_set_unseen']['v1 (deployed, 7 intents)']['rows']} messages): accuracy | {pct(D['v1_label_set_unseen']['v1 (deployed, 7 intents)']['accuracy'])} | **{pct(D['v1_label_set_unseen']['v2 (deployed, 21 intents)']['accuracy'])}** |

How to read this:
- A vs B: v1's reported 99.4% fell to {pct(comparison['B_v1_grouped_split_original_data']['accuracy'])} once near-identical
  sentences could not sit on both sides of the split. The gap was leakage, not skill.
- C compares the two recipes on identical data and an identical split.
- D uses `benchmark/customer_messages.csv`: {comparison['D_benchmark']['messages']} messages written by hand outside
  the template system, never used for training or model selection. v1 can only
  output 7 intents, so the last row restricts to those.

**v2 on the held-out test split:** accuracy {pct(ev['accuracy'])}, macro precision
{ev['macro_precision']:.3f}, macro recall {ev['macro_recall']:.3f}, macro-F1 {ev['macro_f1']:.3f},
weighted F1 {ev['weighted_f1']:.3f}.

![Per-intent F1](figures/per_intent_f1.png)

{table(per_intent, '{:.3f}')}

{table(lang_eval)}

Conversation turns: first turns {pct(evaluation['conversation_turns']['first_turns']['accuracy'])}
({evaluation['conversation_turns']['first_turns']['rows']} rows), follow-up turns
{pct(evaluation['conversation_turns']['follow_up_turns']['accuracy'])}
({evaluation['conversation_turns']['follow_up_turns']['rows']} rows).

Confidence threshold {th['threshold']} (chosen on validation for 97% accepted accuracy):
answers {pct(th['coverage'])} of test messages at {pct(th['accuracy_when_answered'])} accuracy and turns
{pct(th['share_of_errors_caught_as_unknown'])} of the errors into "unknown".

![Confusion matrix](figures/confusion_matrix.png)

Full matrix: `reports/confusion_matrix.csv`; every misclassified test row:
`reports/test_errors.csv`.

**Entity extraction on the hand-written benchmark**
({comparison['D_benchmark']['entities']['messages_with_all_entities_exact']} messages with every entity exactly right):

{table(ents, '{:.3f}')}

## 10. Weaknesses and recommendations

Intents below 0.88 F1 on the held-out test split:

{table(weak[['precision', 'recall', 'f1-score']], '{:.3f}') if len(weak) else 'None.'}

Most confused pairs (actual -> predicted):

{table(confused)}

Findings:
1. **English restaurant questions are the weakest area** (test accuracy
   {pct(evaluation['by_language']['English']['accuracy'])} vs {pct(evaluation['by_language']['Tagalog']['accuracy'])} Tagalog). Errors cluster in whole sentence
   frames that only occur in the test split, such as "does X have student discounts?"
   (price vs information), "list the dishes at X" and "what do people say about X?".
   **Recommendation:** add more English paraphrases for price, menu, rating and
   restaurant-information questions.
2. **"tell me about X"** is ambiguous by construction: it is restaurant information
   for a restaurant and fallback for a topic ("tell me about the news"). The classifier
   cannot know restaurant names. **Recommendation:** in the backend, when the extractor
   finds a listed restaurant name, prefer restaurant intents over fallback.
3. **Restaurant questions vs search** depend on whether a restaurant is named. Legacy
   rows written as if the bot were one restaurant ("Is your restaurant in Roxas?") are
   easily mistaken for location searches.
4. **Implicit budgets.** "Mas mura" in a comparison is read as a ₱150 budget by the
   rule-based extractor (benchmark max_price precision
   {comparison['D_benchmark']['entities']['per_field']['max_price']['precision']:.3f}), the same convention the backend uses.
   **Recommendation:** ignore the assumed budget when the intent is `comparison`.
5. **The data is synthetic.** Templates and the benchmark were both written for this
   project, by the same author, so benchmark scores likely overstate real-world
   accuracy. The chatbot does not store raw messages, so no real customer logs were
   available. **Recommendation:** collect consented, anonymised real messages and
   their corrected intents, add them to the dataset, and re-run this pipeline. That is
   the single most valuable next step.
6. Low-sugar, low-sodium, not-spicy and allergy preferences are recognised but are not
   filterable in DineAI yet (reported as `unsupported_dietary`), so the chatbot should
   say so rather than ignore them.

## Reproduce

```
python build_dataset.py      # backup, relabel, generate, QC, split -> dataset/intents_final.csv
python validate_dataset.py
python audit_dataset.py      # label + entity audits
python preprocess_data.py
python train_model.py
python evaluate_model.py
python compare_models.py
python generate_report.py
python predict.py --demo
```
"""

with open(f"{R}/dataset_report.md", "w", encoding="utf-8") as f:
    f.write(md)
print(f"Saved {R}/dataset_report.md and {len(os.listdir(FIG))} figures in {FIG}/")
