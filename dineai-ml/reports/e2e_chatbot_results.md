# DineAI chatbot end-to-end results

## Database ground truth (dineai_e2e)

- Listed Gloria restaurants with available dishes: ["Athena's Food Station", "M'S Eatery"]
- Available chicken dishes in Gloria: [("M'S Eatery", 'Chicken Adobo', '50.00')]
- Available chicken dishes ≤ ₱150 anywhere: [("M'S Eatery", 'Chicken Adobo', '50.00')]

### TEST 1 Greeting — PASS
**Customer:** Hello DineAI!
**HTTP 200**, 3119 ms round trip, intent `greeting`, language English, analyzer `model`

**DineAI:**

```
Hello Ana! Welcome to DineAI. Looking for something delicious today? Tell me what you’re craving, your budget, or which town you’re in, and I’ll find restaurants for you.
```

Checks:
- [x] intent greeting
- [x] no recommendations

### TEST 2 Restaurant search — PASS
**Customer:** Recommend restaurants in Gloria.
**HTTP 200**, 1348 ms round trip, intent `location_based_recommendation`, language English, analyzer `model`

**DineAI:**

```
Here’s what I found for restaurants in Gloria:
1. Athena's Food Station, Gloria — try the Tapsilog (₱110) · ★ 5 (1)
2. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: Athena's Food Station (Tapsilog ₱110, Pansit Palabok ₱650); M'S Eatery (Chicken Adobo ₱50)
Active search: restaurants in Gloria

Checks:
- [x] every card is a real listed Gloria restaurant
- [x] all Gloria restaurants with dishes shown (≤3)

### TEST 3 Food category — PASS
**Customer:** I want chicken meals.
**HTTP 200**, 448 ms round trip, intent `food_category`, language English, analyzer `model`

**DineAI:**

```
Got it! Narrowing it down to Chicken dishes in Gloria:
1. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: M'S Eatery (Chicken Adobo ₱50)
Active search: Chicken dishes in Gloria

Checks:
- [x] dishes shown are exactly the chicken dishes in Gloria (context kept)
- [x] search still in Gloria

### TEST 4 Budget — PASS
**Customer:** Below 150 pesos.
**HTTP 200**, 445 ms round trip, intent `budget_inquiry`, language English, analyzer `model`

**DineAI:**

```
Sure! Updated results for Chicken dishes up to ₱150 in Gloria:
1. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: M'S Eatery (Chicken Adobo ₱50)
Active search: Chicken dishes up to ₱150 in Gloria

Checks:
- [x] all dishes ≤ ₱150
- [x] still chicken in Gloria

### TEST 5 Combined preferences — PASS
**Customer:** Recommend affordable chicken meals in Gloria.
**HTTP 200**, 481 ms round trip, intent `location_based_recommendation`, language English, analyzer `model`

**DineAI:**

```
I found these for Chicken dishes up to ₱150 in Gloria (I took “affordable” to mean ₱150 or less per dish.):
1. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: M'S Eatery (Chicken Adobo ₱50)
Active search: Chicken dishes up to ₱150 in Gloria

Checks:
- [x] chicken dishes in Gloria ≤ ₱150 (affordable = ₱150)
- [x] reply explains the ₱150 assumption

### TEST 6 Tagalog — PASS
**Customer:** Saan may masarap na kainan sa Gloria?
**HTTP 200**, 862 ms round trip, intent `location_based_recommendation`, language Tagalog, analyzer `model`

**DineAI:**

```
Ito ang nahanap ko para sa mga kainan sa Gloria:
1. Athena's Food Station, Gloria — Tapsilog (₱110) · ★ 5 (1)
2. M'S Eatery, Gloria — Chicken Adobo (₱50)
Gusto mo bang makita ang menu, address, o iba pang options?
```
Recommendation cards: Athena's Food Station (Tapsilog ₱110, Pansit Palabok ₱650); M'S Eatery (Chicken Adobo ₱50)
Active search: mga kainan sa Gloria

Checks:
- [x] language detected as Tagalog
- [x] reply in Tagalog
- [x] real Gloria restaurants

### TEST 7 Taglish — PASS
**Customer:** May affordable chicken meal ba below 150?
**HTTP 200**, 442 ms round trip, intent `budget_inquiry`, language Taglish, analyzer `model`

**DineAI:**

```
Heto ang options for Chicken dishes up to ₱150:
1. M'S Eatery, Gloria — Chicken Adobo (₱50)
Gusto mo bang i-check ang menu, address, o more options?
```
Recommendation cards: M'S Eatery (Chicken Adobo ₱50)
Active search: Chicken dishes up to ₱150

Checks:
- [x] language detected as Taglish
- [x] chicken dishes ≤ ₱150 from the database

### Setup for 8-10 — PASS
**Customer:** Recommend restaurants in Gloria.
**HTTP 200**, 434 ms round trip, intent `location_based_recommendation`, language English, analyzer `model`

**DineAI:**

```
Good choice! These match restaurants in Gloria:
1. Athena's Food Station, Gloria — try the Tapsilog (₱110) · ★ 5 (1)
2. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: Athena's Food Station (Tapsilog ₱110, Pansit Palabok ₱650); M'S Eatery (Chicken Adobo ₱50)
Active search: restaurants in Gloria

Checks:
- [x] two or more results to compare

### TEST 8 Follow-up (cheaper) — PASS
**Customer:** Which one is cheaper?
**HTTP 200**, 427 ms round trip, intent `comparison`, language English, analyzer `model`

**DineAI:**

```
M'S Eatery is the cheaper option: Chicken Adobo at ₱50.
Cheapest matching dish at each:
• M'S Eatery: Chicken Adobo — ₱50
• Athena's Food Station: Tapsilog — ₱110
```
Active search: restaurants in Gloria

Checks:
- [x] compares the previous results
- [x] names the cheapest per database: M'S Eatery
- [x] did not add a budget or reset the search

### TEST 9 Restaurant location — PASS
**Customer:** Where is that restaurant?
**HTTP 200**, 414 ms round trip, intent `restaurant_location`, language English, analyzer `model`

**DineAI:**

```
Here’s where to find M'S Eatery:
• Municipality: Gloria, Oriental Mindoro
• It’s pinned on the Explore Map.
They haven’t added a street address to DineAI yet, only the municipality.
They haven't listed a phone number or email on DineAI.
```
Active search: restaurants in Gloria

Checks:
- [x] answers about the restaurant just discussed
- [x] address/municipality match the database

### TEST 10 Ratings — PASS
**Customer:** Which has the highest rating?
**HTTP 200**, 466 ms round trip, intent `restaurant_rating`, language English, analyzer `model`

**DineAI:**

```
Athena's Food Station has the highest rating (5★).
• Athena's Food Station: 5★ (1 review)
• M'S Eatery: not rated yet
```
Active search: restaurants in Gloria

Checks:
- [x] uses the previous results
- [x] database ratings: [("Athena's Food Station", '5.0', '1'), ("M'S Eatery", 'NULL', '0')]

### TEST 11 Unsupported location — PASS
**Customer:** Recommend restaurants in Calapan.
**HTTP 200**, 464 ms round trip, intent `outside_area`, language English, analyzer `model`

**DineAI:**

```
DineAI only covers the 2nd District of Oriental Mindoro (Bansud, Bongabong, Bulalacao, Gloria, Mansalay, Pinamalayan and Roxas), so I don’t have restaurants in Calapan. Want me to search one of those towns instead?
```

Checks:
- [x] explains the covered area
- [x] no invented results

### TEST 12 General food question — PASS
**Customer:** What is the difference between ramen and udon?
**HTTP 200**, 466 ms round trip, intent `food_information`, language English, analyzer `model`

**DineAI:**

```
Here’s how they differ:
• Ramen (Japanese): thin, springy wheat noodles (made with alkaline water) in a rich broth such as tonkotsu, shoyu, miso or shio, topped with pork, egg and scallions.
• Udon (Japanese): thick, soft and chewy wheat noodles, usually in a mild, light dashi-and-soy broth.
None of the restaurants on DineAI list it on their menu right now.
```
Active search: restaurants in Gloria

Checks:
- [x] explains both dishes
- [x] no restaurant cards
- [x] previous search kept

### TEST 13 No matching results — PASS
**Customer:** Find a meal below ₱1 in Gloria.
**HTTP 200**, 442 ms round trip, intent `budget_inquiry`, language English, analyzer `model`

**DineAI:**

```
Nothing fits up to ₱1 right now, so here are the closest options restaurants in Gloria if you can spend a bit more:
1. Athena's Food Station, Gloria — try the Tapsilog (₱110) · ★ 5 (1)
2. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: Athena's Food Station (Tapsilog ₱110, Pansit Palabok ₱650); M'S Eatery (Chicken Adobo ₱50)
Active search: restaurants up to ₱1 in Gloria

Checks:
- [x] says nothing fits ₱1
- [x] any alternatives shown are clearly labelled as over budget

## Dynamic restaurant and menu records

Before: 3 eligible restaurants, 6 available menu items.
Admin API: POST /api/admin/restaurants → HTTP 201 (id 20); POST /api/admin/menu-items → HTTP 201 (id 22, ₱120, Chicken).
After: 4 eligible restaurants, 7 available menu items.

### DYNAMIC 1 new restaurant appears — PASS
**Customer:** Recommend chicken meals in Gloria below 150 pesos.
**HTTP 200**, 463 ms round trip, intent `budget_inquiry`, language English, analyzer `model`

**DineAI:**

```
I found these for Chicken dishes up to ₱150 in Gloria:
1. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
2. Kainan ni Aling Petra, Gloria — try the Chicken Sisig Rice (₱120)
Want the menu, directions, or more options?
```
Recommendation cards: M'S Eatery (Chicken Adobo ₱50); Kainan ni Aling Petra (Chicken Sisig Rice ₱120)
Active search: Chicken dishes up to ₱150 in Gloria

Checks:
- [x] Kainan ni Aling Petra with Chicken Sisig Rice ₱120

### DYNAMIC 2 new name recognised (no retraining) — PASS
**Customer:** What's on the menu at Kainan ni Aling Petra?
**HTTP 200**, 390 ms round trip, intent `menu_inquiry`, language Taglish, analyzer `model`

**DineAI:**

```
Available dishes at Kainan ni Aling Petra:
• Chicken Sisig Rice — ₱120
```

Checks:
- [x] menu answer for the new restaurant

### DYNAMIC 3 price → ₱180 (PUT HTTP 200) — PASS
**Customer:** Recommend chicken meals in Gloria below 150 pesos.
**HTTP 200**, 442 ms round trip, intent `budget_inquiry`, language English, analyzer `model`

**DineAI:**

```
I found these for Chicken dishes up to ₱150 in Gloria:
1. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: M'S Eatery (Chicken Adobo ₱50)
Active search: Chicken dishes up to ₱150 in Gloria

Checks:
- [x] no longer listed under ₱150

### DYNAMIC 4 back to ₱120 but unavailable (PUT HTTP 200) — PASS
**Customer:** Recommend chicken meals in Gloria below 150 pesos.
**HTTP 200**, 436 ms round trip, intent `budget_inquiry`, language English, analyzer `model`

**DineAI:**

```
I found these for Chicken dishes up to ₱150 in Gloria:
1. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: M'S Eatery (Chicken Adobo ₱50)
Active search: Chicken dishes up to ₱150 in Gloria

Checks:
- [x] unavailable dish excluded

## Latency (15 identical requests, local machine)

- Client round trip: median 450 ms, min 415 ms, max 489 ms
- Laravel ChatbotService time (meta.response_ms, includes the AI call and DB queries): median 120 ms

## Python AI service stopped

### TEST 14a service down — PASS
**Customer:** Recommend chicken meals in Gloria
**HTTP 200**, 2069 ms round trip, intent `restaurant_search`, language English, analyzer `rules`

**DineAI:**

```
I found these for Chicken dishes in Gloria:
1. M'S Eatery, Gloria — try the Chicken Adobo (₱50)
Want the menu, directions, or more options?
```
Recommendation cards: M'S Eatery (Chicken Adobo ₱50)
Active search: Chicken dishes in Gloria

Checks:
- [x] HTTP 200, no crash
- [x] fell back to the rule-based interpreter

### TEST 14b still answering — PASS
**Customer:** Hello DineAI!
**HTTP 200**, 407 ms round trip, intent `greeting`, language English, analyzer `rules`

**DineAI:**

```
Hi again Ana! We were looking at Chicken dishes in Gloria. Want to continue, or try something new?
```
Active search: Chicken dishes in Gloria

Checks:
- [x] HTTP 200, no crash
- [x] fell back to the rule-based interpreter
