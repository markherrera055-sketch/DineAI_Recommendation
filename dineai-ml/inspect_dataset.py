
import json

import pandas as pd

# Load dataset
data = pd.read_csv("dataset/intents_final.csv", keep_default_na=False)

print("===== DINEAI DATASET INSPECTION =====")

print("\nDataset Shape:")
print(data.shape)

print("\nColumn Names:")
print(data.columns.tolist())

print("\nIntent Distribution:")
print(data["intent"].value_counts())

print("\nLanguage Distribution:")
print(data["language"].value_counts())

print("\nIntent x Language:")
print(pd.crosstab(data["intent"], data["language"]))

print("\nSource Distribution:")
print(data["source"].value_counts())

print("\nSample Messages Per Intent:")
for intent in sorted(data["intent"].unique()):
    print(f"\nIntent: {intent}")
    print(data[data["intent"] == intent]["text"].sample(5, random_state=1).to_string(index=False))

print("\nSample Conversation:")
conv_id = data.loc[data["conversation_id"] != "", "conversation_id"].iloc[0]
for row in data[data["conversation_id"] == conv_id].sort_values("turn").itertuples():
    entities = json.loads(row.entities or "{}")
    print(f"  turn {row.turn}: [{row.intent}] {row.text}  {entities if entities else ''}")

print("\n===== INSPECTION COMPLETE =====")
