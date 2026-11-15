
import joblib
import os

from sklearn.naive_bayes import MultinomialNB
from sklearn.metrics import accuracy_score, classification_report

print("===== DINEAI MODEL TRAINING =====")

# 1. Load preprocessed data
data = joblib.load("models/preprocessed_data.joblib")

X_train = data["X_train"]
X_test = data["X_test"]
y_train = data["y_train"]
y_test = data["y_test"]
vectorizer = data["vectorizer"]

print("\nTraining records:", X_train.shape[0])
print("Testing records:", X_test.shape[0])

# 2. Initialize the Naive Bayes classifier
model = MultinomialNB(alpha=0.5)

# 3. Train the model
print("\nTraining DineAI model...")

model.fit(X_train, y_train)

print("Model training completed!")

# 4. Make predictions using test data
predictions = model.predict(X_test)

# 5. Evaluate model accuracy
accuracy = accuracy_score(y_test, predictions)

print("\n===== MODEL ACCURACY =====")
print(f"Accuracy: {accuracy * 100:.2f}%")

# 6. Generate classification report
print("\n===== CLASSIFICATION REPORT =====")

print(
    classification_report(
        y_test,
        predictions,
        zero_division=0
    )
)

# 7. Save trained model and vectorizer
os.makedirs("models", exist_ok=True)

model_data = {
    "model": model,
    "vectorizer": vectorizer
}

joblib.dump(model_data, "models/dineai_intent_model.joblib")

print("\nTrained model saved successfully!")
print("Location: models/dineai_intent_model.joblib")

print("\n===== TRAINING COMPLETE =====")
