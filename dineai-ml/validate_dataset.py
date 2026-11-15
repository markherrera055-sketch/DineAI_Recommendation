
import pandas as pd

# Load dataset
data = pd.read_csv("dataset/intents.csv")

print("===== DINEAI DATASET VALIDATION =====")

# 1. Check total records
print("\nTotal records:", len(data))

# 2. Check required columns
required_columns = ["text", "intent", "language"]

for column in required_columns:
    if column in data.columns:
        print(f"{column}: FOUND")
    else:
        print(f"{column}: MISSING")

# 3. Check missing values
print("\nMissing values:")
print(data[required_columns].isnull().sum())

# 4. Check duplicate messages
print("\nDuplicate messages:", data["text"].duplicated().sum())

# 5. Count each intent
print("\nIntent distribution:")
print(data["intent"].value_counts())

# 6. Count each language
print("\nLanguage distribution:")
print(data["language"].value_counts())

# 7. Check empty messages
print("\nEmpty messages:", (data["text"].str.strip() == "").sum())

# 8. Show sample records
print("\nSample records:")
print(data.sample(min(10, len(data))))

print("\n===== VALIDATION COMPLETE =====")
