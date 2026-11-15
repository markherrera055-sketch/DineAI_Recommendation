
import pandas as pd

# Load dataset
data = pd.read_csv("dataset/intents.csv")

print("===== DINEAI DATASET INSPECTION =====")

# Dataset information
print("\nDataset Shape:")
print(data.shape)

print("\nColumn Names:")
print(data.columns.tolist())

print("\nData Types:")
print(data.dtypes)

# Intent distribution
print("\nIntent Distribution:")
print(data["intent"].value_counts())

# Language distribution
print("\nLanguage Distribution:")
print(data["language"].value_counts())

# Sample records per intent
print("\nSample Messages Per Intent:")

for intent in data["intent"].unique():
    print(f"\nIntent: {intent}")
    print(data[data["intent"] == intent]["text"].head(5).to_string(index=False))

print("\n===== INSPECTION COMPLETE =====")
