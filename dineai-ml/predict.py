
import joblib
import re

# 1. Load the trained model and vectorizer
saved_data = joblib.load("models/dineai_intent_model.joblib")

model = saved_data["model"]
vectorizer = saved_data["vectorizer"]

# 2. Set an initial confidence threshold
CONFIDENCE_THRESHOLD = 0.60


# 3. Clean customer messages
def clean_text(text):
    text = str(text).lower()
    text = re.sub(r"\s+", " ", text)
    return text.strip()


# 4. Predict customer intent
def predict_intent(message):

    if not message.strip():
        return {
            "intent": "unknown",
            "confidence": 0.0,
            "status": "empty_message"
        }

    cleaned_message = clean_text(message)

    # Convert message into TF-IDF features
    features = vectorizer.transform([cleaned_message])

    # Predict probabilities for each intent
    probabilities = model.predict_proba(features)[0]

    # Find the intent with the highest probability
    best_index = probabilities.argmax()

    predicted_intent = model.classes_[best_index]
    confidence = probabilities[best_index]

    # Check confidence threshold
    if confidence < CONFIDENCE_THRESHOLD:
        return {
            "intent": "unknown",
            "confidence": float(confidence),
            "status": "low_confidence"
        }

    return {
        "intent": predicted_intent,
        "confidence": float(confidence),
        "status": "success"
    }


# 5. Interactive chatbot testing
print("===== DINEAI INTENT PREDICTION =====")
print("Type 'exit' to stop testing.")

while True:

    message = input("\nCustomer: ")

    if message.lower().strip() == "exit":
        print("DineAI prediction testing ended.")
        break

    result = predict_intent(message)

    print("\n===== PREDICTION RESULT =====")
    print("Intent:", result["intent"])
    print("Confidence:", f"{result['confidence'] * 100:.2f}%")
    print("Status:", result["status"])

    if result["status"] == "low_confidence":
        print("DineAI: Sorry, could you rephrase your question?")

    elif result["status"] == "empty_message":
        print("DineAI: Please enter a message.")

    else:
        print("DineAI successfully identified your intent!")
