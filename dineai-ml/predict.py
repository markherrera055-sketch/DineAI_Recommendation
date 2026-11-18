"""
DineAI intent + entity prediction with multi-turn context.

    python predict.py            interactive chat (type 'reset' for a new conversation, 'exit' to quit)
    python predict.py --demo     run the demonstration conversations and messages

Each message returns:
  intent      the classifier's label, or "unknown" when its confidence is below the
              threshold chosen on the validation split
  entities    budget, municipality, food categories, dishes, cuisines, dietary needs,
              restaurants (rule-based, mirroring the backend MessageInterpreter)
  action      what the turn does in the conversation: search / refine_search /
              answer_about_previous_results / respond / reset
  state       the search criteria accumulated over the conversation so far
"""

import sys

import joblib

import dataset_templates as T
from dineai_nlp import DialogueState, EntityExtractor, clean_text, legacy_clean_text

saved = joblib.load("models/dineai_intent_model.joblib")
model = saved["model"]
vectorizer = saved["vectorizer"]
CLEAN = {"clean_text": clean_text, "legacy_clean_text": legacy_clean_text}[saved.get("cleaner", "legacy_clean_text")]
CONFIDENCE_THRESHOLD = saved.get("confidence_threshold", 0.60)

# In production the restaurant names come from the database (listed restaurants);
# the demo uses the dataset's fictional names.
extractor = EntityExtractor(T.RESTAURANTS)


def predict_intent(message: str) -> dict:
    if not message.strip():
        return {"intent": "unknown", "confidence": 0.0, "status": "empty_message"}
    probabilities = model.predict_proba(vectorizer.transform([CLEAN(message)]))[0]
    best = probabilities.argmax()
    confidence = float(probabilities[best])
    top3 = sorted(zip(model.classes_, probabilities), key=lambda x: -x[1])[:3]
    result = {"intent": model.classes_[best], "confidence": confidence,
              "alternatives": [(label, round(float(p), 3)) for label, p in top3[1:]]}
    if confidence < CONFIDENCE_THRESHOLD:
        result.update(intent="unknown", predicted=model.classes_[best], status="low_confidence")
    else:
        result["status"] = "success"
    return result


def analyse(message: str, state: DialogueState) -> dict:
    result = predict_intent(message)
    entities = extractor.extract(message)
    context = state.update(message, result.get("predicted", result["intent"]), entities)
    return {"message": message, **result, "entities": entities.as_dict(), **context}


def show(r: dict):
    conf = f"{r['confidence'] * 100:.1f}%"
    label = r["intent"] if r["status"] == "success" else f"unknown (best guess {r.get('predicted')})"
    print(f"\nCustomer : {r['message']}")
    print(f"Intent   : {label}  [{conf}]")
    print(f"Entities : {r['entities'] or '-'}")
    print(f"Action   : {r['action']}")
    if r["state"]:
        print(f"State    : {r['state']}")


DEMO_CONVERSATIONS = [
    ["Recommend affordable restaurants.", "In Gloria.", "What about chicken?", "Below 150 pesos.",
     "Which has the highest rating?", "Salamat!"],
    ["Hi po!", "Manoy, saan may masarap na kainan?", "sa Pinamalayan sana", "walang baboy ha",
     "yung mura lang", "ano pa?", "Magkano ang halo-halo nila?", "sige, bye!"],
    ["Gusto ko ng Japanese food tonight", "how about sa Roxas?", "₱200-₱300 lang kaya namin",
     "compare Sakura Bento and Golden Wok House", "where is Sakura Bento?", "open pa ba sila?"],
]

DEMO_SINGLE = [
    "Can you recommend affordable restaurants?", "Where can I find good pasta?",
    "I want something delicious for dinner.", "Saan may masarap na kainan?", "Ano ang magandang kainin ngayon?",
    "May murang chicken meal ba?", "Manoy, saan may affordable na food?", "Recommend ka naman ng restaurant sa Gloria.",
    "Gusto ko ng chicken meal below 150 pesos.", "Kasya ba ang tatlong daang piso para sa aming apat?",
    "diabetic ako, may low sugar ba?", "maanghang ba ang bicol express?", "di ko gets",
    "Uulan ba sa Bansud bukas?", "asdfgh",
]


def demo():
    print("===== DINEAI DEMO: multi-turn conversations =====")
    for n, turns in enumerate(DEMO_CONVERSATIONS, 1):
        print(f"\n----- Conversation {n} -----")
        state = DialogueState()
        for message in turns:
            show(analyse(message, state))
    print("\n\n===== DINEAI DEMO: single messages =====")
    for message in DEMO_SINGLE:
        show(analyse(message, DialogueState()))


def interactive():
    print("===== DINEAI INTENT PREDICTION =====")
    print("Type 'reset' to start a new conversation, 'exit' to stop.")
    state = DialogueState()
    while True:
        message = input("\nCustomer: ")
        if message.lower().strip() == "exit":
            print("DineAI prediction testing ended.")
            break
        if message.lower().strip() == "reset":
            state = DialogueState()
            print("(conversation reset)")
            continue
        result = analyse(message, state)
        show(result)
        if result["status"] == "low_confidence":
            print("DineAI: Sorry, could you rephrase your question?")
        elif result["status"] == "empty_message":
            print("DineAI: Please enter a message.")


if __name__ == "__main__":
    demo() if "--demo" in sys.argv else interactive()
