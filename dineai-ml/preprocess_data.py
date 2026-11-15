
import pandas as pd
import re
import os
import joblib

from sklearn.model_selection import train_test_split
from sklearn.feature_extraction.text import TfidfVectorizer

# 1. Load dataset
data = pd.read_csv("dataset/intents.csv")

print("===== DINEAI PREPROCESSING =====")

# 2. Basic text cleaning
def clean_text(text):
    text = str(text).lower()
    text = re.sub(r"\s+", " ", text)
    return text.strip()

data["cleaned_text"] = data["text"].apply(clean_text)

print("\nOriginal text:")
print(data["text"].head())

print("\nCleaned text:")
print(data["cleaned_text"].head())

# 3. Separate input, labels, and language
X = data["cleaned_text"]
y = data["intent"]
language = data["language"]

# 4. Split dataset into training and testing sets
# Keep intent-language groups represented in both sets.
stratify_labels = data["intent"] + "_" + data["language"]

X_train, X_test, y_train, y_test, lang_train, lang_test = train_test_split(
    X,
    y,
    language,
    test_size=0.20,
    random_state=42,
    stratify=stratify_labels
)

print("\nTraining records:", len(X_train))
print("Testing records:", len(X_test))

# 5. Convert text into numerical features using TF-IDF
vectorizer = TfidfVectorizer(
    ngram_range=(1, 2),
    max_features=10000,
    min_df=2,
    sublinear_tf=True
)

X_train_tfidf = vectorizer.fit_transform(X_train)

# Only transform test data; do not fit again.
X_test_tfidf = vectorizer.transform(X_test)

print("\nTraining feature shape:", X_train_tfidf.shape)
print("Testing feature shape:", X_test_tfidf.shape)

# 6. Display sample TF-IDF vocabulary
print("\nSample vocabulary:")
print(list(vectorizer.vocabulary_.keys())[:20])

# 7. Save processed data
os.makedirs("models", exist_ok=True)

processed_data = {
    "X_train": X_train_tfidf,
    "X_test": X_test_tfidf,
    "y_train": y_train,
    "y_test": y_test,
    "lang_train": lang_train,
    "lang_test": lang_test,
    "vectorizer": vectorizer
}

joblib.dump(processed_data, "models/preprocessed_data.joblib")

print("\nPreprocessed data saved successfully!")
print("Location: models/preprocessed_data.joblib")

print("\n===== PREPROCESSING COMPLETE =====")
