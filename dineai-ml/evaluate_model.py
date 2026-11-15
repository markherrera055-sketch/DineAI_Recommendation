
import joblib
import re
import pandas as pd

from sklearn.metrics import (
    accuracy_score,
    classification_report,
    confusion_matrix
)

print("===== DINEAI MODEL EVALUATION =====")

# 1. Load trained model
saved_data = joblib.load("models/dineai_intent_model.joblib")

model = saved_data["model"]
vectorizer = saved_data["vectorizer"]

# 2. Load test data
test_data = joblib.load("models/preprocessed_data.joblib")

X_test = test_data["X_test"]
y_test = test_data["y_test"]
lang_test = test_data["lang_test"]

# 3. Predict test messages
predictions = model.predict(X_test)

# 4. Overall accuracy
accuracy = accuracy_score(y_test, predictions)

print("\n===== OVERALL ACCURACY =====")
print(f"Accuracy: {accuracy * 100:.2f}%")

# 5. Classification report
print("\n===== CLASSIFICATION REPORT =====")
print(classification_report(
    y_test,
    predictions,
    zero_division=0
))

# 6. Confusion matrix
labels = sorted(model.classes_)

matrix = confusion_matrix(
    y_test,
    predictions,
    labels=labels
)

print("\n===== CONFUSION MATRIX =====")
print("Rows = Actual intent")
print("Columns = Predicted intent")

print(pd.DataFrame(
    matrix,
    index=labels,
    columns=labels
))

# 7. Evaluate English and Tagalog separately
print("\n===== LANGUAGE EVALUATION =====")

test_results = pd.DataFrame({
    "language": lang_test.to_numpy(),
    "actual": y_test.to_numpy(),
    "predicted": predictions
})

for language in sorted(test_results["language"].unique()):
    language_data = test_results[
        test_results["language"] == language
    ]

    language_accuracy = accuracy_score(
        language_data["actual"],
        language_data["predicted"]
    )

    print(f"\n{language} Accuracy: {language_accuracy * 100:.2f}%")
    print("Records:", len(language_data))

    print(classification_report(
        language_data["actual"],
        language_data["predicted"],
        labels=labels,
        zero_division=0
    ))

# 8. Test unseen customer messages
def clean_text(text):
    text = str(text).lower()
    text = re.sub(r"\s+", " ", text)
    return text.strip()


unseen_messages = [
    ("Good morning, DineAI!", "greeting"),
    ("Hello po, nandiyan ka ba?", "greeting"),

    ("Can you suggest something delicious?", "food_recommendation"),
    ("Ano kaya ang masarap kainin ngayon?", "food_recommendation"),

    ("Do you have seafood dishes?", "food_category"),
    ("May mga gulay na pagkain ba kayo?", "food_category"),

    ("Can I eat with only 150 pesos?", "budget_inquiry"),
    ("Magkano ang pwede kong pagkasyahin sa 200 pesos?", "budget_inquiry"),

    ("Where can I find a restaurant in Calapan?", "restaurant_location"),
    ("Saan banda ang kainan ninyo?", "restaurant_location"),

    ("I appreciate your help!", "thanks"),
    ("Maraming salamat sa tulong mo!", "thanks"),

    ("Talk to you later!", "goodbye"),
    ("Sige, hanggang sa muli!", "goodbye")
]

print("\n===== UNSEEN MESSAGE TESTING =====")

correct = 0

for message, expected_intent in unseen_messages:

    cleaned = clean_text(message)

    features = vectorizer.transform([cleaned])

    predicted_intent = model.predict(features)[0]

    is_correct = predicted_intent == expected_intent

    if is_correct:
        correct += 1

    status = "PASS" if is_correct else "CHECK"

    print(f"\nMessage: {message}")
    print(f"Expected: {expected_intent}")
    print(f"Predicted: {predicted_intent}")
    print(f"Result: {status}")

unseen_accuracy = correct / len(unseen_messages)

print("\n===== UNSEEN TEST SUMMARY =====")
print(f"Correct: {correct}/{len(unseen_messages)}")
print(f"Accuracy: {unseen_accuracy * 100:.2f}%")

print("\n===== EVALUATION COMPLETE =====")
