"""
Hand-written sentence frames and slot values for expanding the DineAI intent dataset.

Template syntax (expanded by build_dataset.py):
    (a|b|c)   pick one alternative; "(po|)" makes a word optional; groups may nest
    {slot}    filled from the SLOT values below, in the template's language
    ~ prefix  context-dependent follow-up ("In Gloria.", "Which has the highest rating?").
              These are only used as non-first turns inside generated conversations.

Languages: "en" English, "tl" Tagalog/Filipino, "tg" Taglish (natural code-switching).
The final language label of every row is re-derived from its text by
dineai_nlp.detect_language, so a Tagalog frame filled with "chicken meal below ₱150"
is labelled Taglish.

LABELLING POLICY (applied to every template and to the relabelled legacy rows)
-------------------------------------------------------------------------------
1. "Question" intents win over search filters: restaurant_rating, comparison,
   menu_inquiry, price_inquiry, restaurant_location, restaurant_information and
   food_information keep their label even when a town, dish or budget is mentioned
   ("How far is Bay Kitchen from Roxas?" is restaurant_location).
2. Among search filters the most specific one is the label:
   explicit budget amount > dietary need > named town / "near me" > cuisine >
   food category or dish > restaurant_search / food_recommendation.
   "Gusto ko ng chicken meal below 150 pesos" is budget_inquiry; every filter is
   still returned as an entity, so the chatbot loses nothing.
3. restaurant_search asks for places ("where can I eat", "affordable restaurants");
   food_recommendation asks what to eat. Vague words such as "affordable" or "good"
   do not make a message budget_inquiry; an amount, "pinakamura", or a request for
   cheap *meals* does.
4. price_inquiry asks what something costs; budget_inquiry states or asks about the
   customer's own spending limit.
5. follow_up_question asks for more results or more detail about results already
   shown; clarification asks the assistant to explain or repeat; fallback is
   anything outside food and dining, including gibberish.
"""

# --------------------------------------------------------------------------------------
# Slot values
# --------------------------------------------------------------------------------------

TOWNS = ["Gloria", "Bongabong", "Bansud", "Pinamalayan", "Roxas", "Mansalay", "Bulalacao"]

LANDMARKS = {
    "en": ["the public market", "the plaza", "the town hall", "the church", "the port", "the bus terminal",
           "the highway", "the school", "the poblacion", "the beach"],
    "tl": ["palengke", "plaza", "munisipyo", "simbahan", "pantalan", "terminal", "highway", "eskwelahan",
           "bayan", "dagat"],
}

# Fictional restaurant names: realistic for Oriental Mindoro but not tied to the live
# database, so the classifier does not memorise current listings. None contains a town
# or a food word, so they never leak municipality or category entities.
RESTAURANTS = [
    "Kusina ni Aling Rosa", "Tita Nena's Eatery", "Mang Ben's Lomihan", "Seaside Ihaw-Ihaw", "Bahay Kubo Kainan",
    "Lutong Bahay ni Lola Iska", "Bay Kitchen", "Kapehan sa Bayan", "Sizzling Plato", "Kainan sa Tabing-Dagat",
    "The Bamboo Table", "Isla Brew", "Dampa ni Mang Tony", "Tagpuan Grill", "Balay Lutuan", "Golden Wok House",
    "Sakura Bento", "La Mesa Verde", "Hapag Kainan", "Kambingan sa Kanto", "Ihaw Republic", "Lola's Turo-Turo",
    "Casa Amihan", "Kubo sa Burol", "Tambayan ni Kuya Jun",
]

# Food category surface forms, keyed by seeded category slug (pizza/burgers have no
# category; the backend searches them as dish keywords).
CATEGORY_TERMS = {
    "chicken": {"en": ["chicken", "fried chicken", "chicken wings", "grilled chicken", "chicken inasal"],
                "tl": ["manok", "pritong manok", "inasal na manok", "chicken"]},
    "beef": {"en": ["beef", "beef steak", "bulalo", "beef tapa"],
             "tl": ["karne ng baka", "bulalo", "tapa", "ulam na baka", "beef"]},
    "pork": {"en": ["pork", "pork chop", "sisig", "lechon kawali", "liempo"],
             "tl": ["baboy", "liempo", "sisig", "lechon kawali", "crispy pata"]},
    "seafood": {"en": ["seafood", "fish", "shrimp", "grilled fish", "squid", "crab"],
                "tl": ["isda", "hipon", "pusit", "inihaw na isda", "seafood", "bangus", "tilapia"]},
    "vegetables": {"en": ["vegetables", "veggie dishes", "vegetable dishes", "chopsuey", "pinakbet"],
                   "tl": ["gulay", "pinakbet", "laing", "ginataang gulay", "chopsuey"]},
    "noodles-and-pasta": {"en": ["pasta", "spaghetti", "noodles", "carbonara", "ramen", "pancit"],
                          "tl": ["pancit", "lomi", "mami", "bihon", "pancit canton", "spaghetti"]},
    "rice-meals": {"en": ["rice meals", "silog meals", "tapsilog", "rice bowls", "fried rice"],
                   "tl": ["silog", "tapsilog", "rice meal", "longsilog"]},
    "desserts": {"en": ["desserts", "halo-halo", "cake", "ice cream", "leche flan"],
                 "tl": ["panghimagas", "halo-halo", "leche flan", "kakanin", "bibingka", "dessert"]},
    "snacks": {"en": ["snacks", "fries", "siomai", "lumpia"],
               "tl": ["merienda", "turon", "banana cue", "fishball", "siomai", "kwek-kwek"]},
    "cafe-and-drinks": {"en": ["coffee", "milk tea", "fruit shakes", "iced coffee", "drinks", "juice"],
                        "tl": ["kape", "palamig", "inumin", "milk tea", "buko juice"]},
    "pizza": {"en": ["pizza"], "tl": ["pizza"]},
    "burgers": {"en": ["burgers", "burger"], "tl": ["burger"]},
}

DISHES = [
    "adobo", "sinigang", "kinilaw", "bicol express", "laing", "pinakbet", "kare-kare", "bulalo", "sisig",
    "lechon kawali", "halo-halo", "leche flan", "pancit canton", "lomi", "tinola", "tapsilog", "chicken inasal",
    "crispy pata", "lumpia", "turon", "bibingka", "arroz caldo", "goto", "batchoy", "pares", "carbonara", "ramen",
    "sushi", "bibimbap", "samgyupsal", "tacos", "pizza", "burger", "milk tea", "kwek-kwek", "paksiw",
]

CUISINES = {
    "en": ["Japanese", "Korean", "Chinese", "Filipino", "Pinoy", "American", "Italian", "Mexican"],
    "tl": ["Japanese", "Korean", "Chinese", "Pinoy", "American", "Italian", "Mexican"],
}

DIET_ADJ = {
    "en": ["vegetarian", "vegan", "pork-free", "halal", "low-sugar", "sugar-free", "healthy", "spicy",
           "low-calorie", "meatless", "mild", "low-fat", "low-sodium"],
    "tl": ["walang baboy", "walang karne", "maanghang", "hindi maanghang", "hindi masyadong matamis",
           "masustansya", "hindi mamantika", "hindi maalat"],
}

DIET_STATEMENT = {
    "en": ["I don't eat pork", "I'm vegetarian", "I'm vegan", "I'm diabetic", "I'm on a diet", "I avoid sugar",
           "I love spicy food", "I can't handle spicy food", "I have high blood pressure", "I have food allergies",
           "I'm watching my sugar", "I can't eat pork"],
    "tl": ["hindi ako kumakain ng baboy", "bawal sa akin ang baboy", "vegetarian ako", "nagda-diet ako",
           "diabetic ako", "may diabetes ako", "mahilig ako sa maanghang", "ayoko ng maanghang",
           "bawal ako sa maalat", "high blood ako", "may allergy ako", "bawal ako sa matamis"],
}

MEALS = {"en": ["breakfast", "lunch", "dinner", "brunch"], "tl": ["almusal", "tanghalian", "hapunan"]}

WHO = {
    "en": ["two people", "my family", "a group of five", "my barkada", "me and my partner", "my parents",
           "my officemates", "a date", "my classmates", "three people"],
    "tl": ["dalawang tao", "pamilya ko", "barkada ko", "kami ng asawa ko", "limang tao", "mga magulang ko",
           "mga katrabaho ko", "tatlong tao", "mga kaklase ko"],
}

AMOUNTS = [50, 60, 70, 75, 80, 99, 100, 120, 130, 150, 180, 200, 250, 300, 350, 400, 500]
RANGES = [(100, 200), (150, 250), (200, 300), (100, 150), (250, 350), (300, 500), (50, 100)]

# Amount formats. "{v}" is the number. Bare numbers only follow a budget keyword.
AMOUNT_FORMATS = {
    "en": ["₱{v}", "{v} pesos", "P{v}", "{v} php", "Php {v}", "₱{v}.00"],
    "tl": ["₱{v}", "{v} pesos", "{v} piso", "P{v}", "₱{v}"],
}
AMOUNT_WORDS_TL = {50: ["singkwenta pesos"], 100: ["isang daan", "sandaang piso"],
                   150: ["isang daan at singkwenta"], 200: ["dalawang daan", "dalawang daang piso"],
                   300: ["tatlong daang piso"], 500: ["limang daang piso"]}
AMOUNT_WORDS_EN = {150: ["one fifty"], 100: ["a hundred pesos"], 200: ["two hundred pesos"]}

BUDGET_PHRASES = {
    "en": ["under {a}", "below {a}", "less than {a}", "{a} or less", "within {a}", "not more than {a}",
           "up to {a}", "max {a}", "around {a}", "for {a}", "no more than {a}"],
    "tl": ["na hindi lalagpas sa {a}", "na wala pang {a}", "na pasok sa {a}", "na hanggang {a} lang",
           "na mga {a} lang", "na nasa {a}", "na hindi hihigit sa {a}"],
    "tg": ["below {a}", "under {a} lang", "na below {a}", "na pasok sa {a} budget", "within {a} lang",
           "na less than {a}", "na max {a}", "na around {a}"],
}

RANGE_FORMATS = {
    "en": ["₱{lo}–₱{hi}", "₱{lo}-{hi}", "{lo} to {hi} pesos", "between ₱{lo} and ₱{hi}", "{lo}-{hi} pesos"],
    "tl": ["{lo} hanggang {hi} pesos", "₱{lo} hanggang ₱{hi}", "₱{lo}–₱{hi}"],
}

# Optional politeness/opening words added in front of request messages, and endings.
PREFIXES = {
    "en": ["Hi, ", "Hey, ", "Hello, ", "Excuse me, ", "Quick question, ", "Um, ", "So, ", "DineAI, ", "Okay, ",
           "Hmm, ", "Hey DineAI, ", "Good evening, "],
    "tl": ["Uy, ", "Huy, ", "Ah, ", "Tanong lang po, ", "Pasensya na, ", "Manoy, ", "Manay, ", "Kuya, ", "Ate, ",
           "Ahm, ", "Teka, ", "Magandang umaga po, ", "Hello po, "],
    "tg": ["Hi po, ", "Hello po, ", "Uy, ", "Bes, ", "Boss, ", "Manoy, ", "Hey, ", "Excuse me po, ",
           "Quick question lang, ", "Ahm, ", "Pre, "],
}
SUFFIXES = {
    "en": [" please", " pls", " thanks", " thank you", " :)", " asap", " if any"],
    "tl": [" po", " naman", " nga", " sana", " po sana", " salamat"],
    "tg": [" po", " please", " naman", " pls", " thanks po", " sana"],
}

# --------------------------------------------------------------------------------------
# Templates
# --------------------------------------------------------------------------------------

TEMPLATES = {
    # ---------------------------------------------------------------- social
    "greeting": {
        "en": [
            "(hi|hello|hey|hiya|heyy)( there|)( dineai| bot|)(!|)",
            "good (morning|afternoon|evening)( dineai| bot| everyone|)(!|.)",
            "(yo|sup|wassup)( dineai|)(!|)",
            "hello, (anyone there|is anyone here|are you online)?",
            "hi! (first time here|new user here|just signed up)(.|!)",
            "hey, (how's it going|what's up|how are you)?",
            "(hi|hello) dineai, (nice to meet you|good to see you)(!|)",
            "morning! (is the bot awake|are you up)?",
        ],
        "tl": [
            "(magandang|gandang) (umaga|hapon|gabi|tanghali)( po|)( dineai|)(!|)",
            "(kumusta|kamusta)( po|)( dineai|)(!|?)",
            "(uy|huy|oy)( dineai|), (nandyan ka ba|gising ka pa ba|andyan ka)?",
            "(hello|hi) po, (pwede po bang magtanong|may tao po ba diyan)?",
            "musta na( dineai|)(!|?)",
            "magandang (umaga|gabi) po, (bago lang po ako dito|unang beses ko po rito)",
            "uy, (balik ako|ako ulit 'to)!",
            "(tao po|tao po!)( may sasagot ba?|)",
        ],
        "tg": [
            "hi po!( good (morning|evening|afternoon) po|)",
            "hello dineai, (first time ko dito|bago lang ako dito|first time ko gumamit)",
            "good (morning|evening) po, (andyan po kayo|online po ba kayo)?",
            "(hey|hi) po( dineai|)!",
            "hi hi! (musta|kumusta) ka (today|ngayon)?",
            "(hello|hi) (po|), (pwede magtanong|can I ask something)?",
            "good (morning|evening) dineai! (musta|kumusta) ang (araw|day) mo?",
            "uy hello! (online ka ba|available ka ba) (now|ngayon)?",
        ],
    },
    "goodbye": {
        "en": [
            "(okay|alright|ok), (bye|goodbye)( for now|)(!|)",
            "(gotta go|i have to go|time to go)(, see you| bye|, talk later)(!|)",
            "that's all for now(, bye| thanks bye| see ya)(!|)",
            "(good night|gnight|night)( dineai| bot|)(!|)",
            "(see you|catch you|talk to you) (later|soon|next time)(!|)",
            "i'm (logging off|signing off|heading out) now(. bye|. see ya|)(!|)",
            "(ttyl|bye bye|byeee|later)(!|)",
            "we're going to eat now, (bye|see you)(!|)",
            "~(okay|alright), thanks, bye(!|)",
            "~that's all I need, (bye|goodbye)(!|)",
        ],
        "tl": [
            "sige, (paalam|babay|aalis na ako)( po|)(!|)",
            "(una na ako|mauna na ako)( ha| po|)(, salamat|)(!|)",
            "(log out na ako|alis na ako|tapos na ako)( po|)(. babay|. paalam|)(!|)",
            "sige, (hanggang sa susunod|kita-kits|kitakits)( po|)(!|)",
            "(sige|cge), kakain na kami(. babay|. paalam|)(!|)",
            "(ingat|ingat po)( kayo|)(, babay|, paalam)(!|)",
            "~sige, dun na lang kami (kakain|pupunta)(. babay|. salamat, paalam)(!|)",
            "~sige po, (babay|paalam) na po",
        ],
        "tg": [
            "(okay|sige) na ako, (bye|bye po|babay)(!|)",
            "(gotta go na|alis na ako|log off na ako)(, bye| po, bye|, thanks)(!|)",
            "sige, (see you next time|next time ulit|usap ulit tayo)(!|)",
            "(bye na|babush|babye) dineai(!|)",
            "that's all po, (bye|salamat, bye)(!|)",
            "sige, kain na kami, (bye|see ya)(!|)",
            "~ok na po, (bye|bye po)(!|)",
            "~sige, punta na kami (dun|there), (bye|thanks bye)(!|)",
        ],
    },
    "thanks": {
        "en": [
            "(thank you|thanks|thx|ty|tysm)( so much| a lot|)( dineai| bot|)(!|.)",
            "(nice|great|perfect|awesome|cool), (thanks|thank you)(!|)",
            "thanks, (that helps|that's helpful|that's exactly what i needed)(!|.)",
            "(appreciate it|much appreciated|really appreciate the help)(!|.)",
            "thanks for the (suggestions|recommendations|help|info)(!|)",
            "~thanks, that (helps|works)(!|)",
            "~(perfect|great|nice), thank you(!|)",
        ],
        "tl": [
            "salamat( po|)( ng marami| nang marami| sa tulong| talaga|)(!|)",
            "maraming salamat( po|)( sa tulong| sa rekomendasyon|)(!|)",
            "(ayos|galing|astig), salamat( po|)(!|)",
            "laking tulong( po|), salamat(!|)",
            "salamat sa (sagot|tulong|mga suhestiyon)( mo| ninyo|)(!|)",
            "~ayos( yan|), salamat( po|)(!|)",
            "~sige, salamat( po|)(!|)",
        ],
        "tg": [
            "(salamuch|tenkyu|tenks|thank you po|thanks po)(!|)",
            "thank you sa (reco|recommendation|suggestion|help)( mo|)(!|)",
            "(nice|ang galing), thanks po(!|)",
            "(noted|okay), salamat po(!|)",
            "thank you( so much|) dineai, (laking tulong|very helpful)(!|)",
            "~ok, thanks po(!|)",
            "~ayos, thank you(!|)",
        ],
    },
    "general_conversation": {
        "en": [
            "who are you?", "what are you?", "are you a (bot|robot|real person|human)?",
            "what can you (do|help me with)?", "how does (this|dineai|this app) work?",
            "how do I use (this|you|dineai)?", "what's your name?", "who (made|created|built) you?",
            "are you an AI?", "can you understand (Tagalog|Filipino)?", "do you speak (Filipino|Tagalog)?",
            "tell me about yourself", "what is dineai?", "is (dineai|this app) free to use?",
            "how accurate are your (recommendations|suggestions)?", "where do you get your (data|information)?",
            "are the restaurants on dineai verified?", "I'm just browsing( for now|)",
            "can we just chat( for a bit|)?", "I'm bored", "nothing, just checking( you out|)",
            "~(ok|okay|alright)( then|)", "~(i see|got it|noted|makes sense)", "~(cool|nice)( nice|)",
            "~(haha|hahaha|lol)( ok|)", "~hmm( okay|)",
        ],
        "tl": [
            "sino ka?", "ano ka, bot ba?", "tao ka ba o robot?", "ano ang (kaya|pwede) mong gawin?",
            "paano (ka gamitin|gumagana ang dineai|gamitin ang app na ito)?", "ano ang pangalan mo?",
            "sino ang gumawa sa'yo?", "marunong ka bang mag-tagalog?", "nakakaintindi ka ba ng tagalog?",
            "libre ba gamitin (ito|ang dineai)?", "saan galing ang mga (impormasyon|info) mo?",
            "wala lang, (nagtitingin lang ako|nagtatanong lang)", "naiinip ako, kwentuhan tayo",
            "ano ba ang dineai?", "totoo ba ang mga kainan dito?",
            "~(sige|ok lang|okay lang)", "~(ah ganun ba|ah ganon|ah okay)", "~(ayos|gets|gets ko)",
            "~(hehe|hihi|haha)", "~(oo nga|talaga?)",
        ],
        "tg": [
            "who are you ba?", "bot ka ba talaga?", "ano pwede mong gawin for me?",
            "paano ka gamitin, step by step?", "can you speak tagalog ba?", "ano ba purpose mo?",
            "libre lang ba ang dineai app?", "legit ba ang mga info mo?", "AI ka ba or tao?",
            "chill lang, nagtitingin lang ako", "sino nag-develop sa'yo?",
            "~(ah okay|okay po), (gets|noted)", "~(nice nice|galing ah)", "~(hm okay|i see po)",
            "~(ok noted|noted po)",
        ],
    },
    # ---------------------------------------------------------------- recommendations
    "food_recommendation": {
        "en": [
            "what should (I|we) eat (today|tonight|for {meal}|right now)?",
            "can you recommend something (delicious|tasty|filling|good) (to eat|for {meal})?",
            "I want something (delicious|tasty|filling) for {meal}.",
            "I'm (hungry|starving). (Any ideas|What should I eat|Suggest something)?",
            "what's good to eat (today|right now|for {meal})?",
            "suggest a (good|nice|hearty) meal for {who}.",
            "I can't decide what to eat. (Help me choose|Any suggestions|What do you suggest)?",
            "what do you recommend (for {who}|for {meal}|today)?",
            "give me (some|a few) food (ideas|suggestions)( for {meal}|)",
            "what's a must-try dish (around here|in the area)?",
            "what dish would you recommend for a (rainy day|hot day|celebration|date night)?",
            "I'm craving something (warm|savory|soupy|filling|comforting). What do you suggest?",
            "surprise me with a (dish|meal) recommendation",
            "what's the best food to try (here|in the area|on dineai)?",
            "any comfort food recommendations( for {meal}|)?",
            "help me pick a (dish|meal) for {who}",
            "what's popular to eat (these days|right now)?",
        ],
        "tl": [
            "ano (kaya|ba) ang masarap kainin (ngayon|mamaya|ngayong {meal})?",
            "ano ang magandang kainin para sa {meal}?",
            "gutom na ako, ano (kaya|ba) ang masarap?",
            "pa-suggest naman ng (masarap na ulam|makakain|pagkain)( para sa {meal}|)",
            "ano ang mairerekomenda mong (ulam|pagkain) para sa {who}?",
            "hindi ako makapagdesisyon kung ano ang kakainin( ko|)",
            "ano ang pwede naming kainin (ngayong {meal}|mamaya)?",
            "may maisa-suggest ka bang (masarap|nakakabusog|mainit) na pagkain?",
            "tulungan mo akong pumili ng kakainin( para sa {meal}|)",
            "ano ang patok na ulam (ngayon|sa ngayon)?",
            "ano ang dapat kong tikman (dito|sa lugar na ito)?",
            "nagugutom (ako|na kami), ano ang masarap?",
            "ano ang masarap na ulam (pag umuulan|kapag malamig|kapag mainit ang panahon)?",
            "may (bago|kakaibang) pagkain ba na pwede kong subukan?",
            "ano ang masarap na pang-{meal}?",
        ],
        "tg": [
            "ano masarap na food (today|ngayon|for {meal})?",
            "suggest ka naman ng food (for {meal}|for {who}|na masarap)",
            "gutom na ako, any (suggestions|ideas)?",
            "I want something (masarap|filling|mainit) for {meal}, ano kaya?",
            "can you recommend (masarap|good) na ulam( for {meal}|)?",
            "help me decide (ano kakainin ko|what to eat ngayon)",
            "ano ang best na kainin for {meal}?",
            "craving ako ng (something warm|masabaw|something savory), ano (marecommend|ma-suggest) mo?",
            "food reco naman (dyan|please|for {meal})",
            "ano pwede kainin for {who}?",
            "di ako makapili ng food, help naman",
            "ano yung must-try na ulam (dito|sa area)?",
            "any food recommendations (for tonight|for {meal}|ngayon)?",
        ],
    },
    "restaurant_search": {
        "en": [
            "can you recommend (good|affordable|popular|nice|family-friendly|cozy|new) restaurants?",
            "where can (I|we) eat( today| tonight|)?",
            "where's a (good|nice|decent) place to eat?",
            "any (good|nice) restaurants you can recommend?",
            "find me a (restaurant|place to eat)( please|)",
            "show me (restaurants|places to eat|some restaurants)",
            "I'm looking for a (good|nice|cozy|quiet|cheap) place to eat",
            "where should we eat (tonight|today|for {meal})?",
            "what restaurants are (available|listed|on dineai)?",
            "recommend a restaurant for {who}",
            "which restaurants do you recommend?",
            "where do locals (eat|usually eat)?",
            "any hidden gem restaurants?",
            "I need a place for a (date|birthday dinner|family dinner|barkada night)",
            "what are the (best|most popular|newest) restaurants (right now|on dineai|these days)?",
            "suggest a restaurant (for {meal}|for tonight|for us)",
            "list some (good|affordable) restaurants",
        ],
        "tl": [
            "saan may masarap na kainan?",
            "saan (pwede|magandang) kumain( ngayon| mamaya|)?",
            "may (marerekomenda|mairerekomenda) ka bang kainan?",
            "saan masarap kumain (ngayon|mamaya|para sa {meal})?",
            "pakita mo nga ang mga kainan",
            "ano ang mga magagandang kainan?",
            "saan kami pwedeng kumain ng {who}?",
            "naghahanap ako ng (masarap|murang|maayos|tahimik) na kainan",
            "ano ang mga restawran na pwede mong irekomenda?",
            "saan ang sikat na kainan (dito|ngayon)?",
            "saan madalas kumain ang mga taga-rito?",
            "may alam ka bang magandang kainan para sa {who}?",
            "hanapan mo nga ako ng kainan",
            "saan pwedeng kumain na (maganda ang lugar|sulit)?",
        ],
        "tg": [
            "recommend ka naman ng restaurant( please|)",
            "saan may affordable na food?",
            "(saan|san) may masarap na resto?",
            "any resto na (masarap|sulit|okay) (dito|dyan)?",
            "looking for a (good|nice) kainan",
            "saan best kumain for {meal}?",
            "pa-recommend naman ng resto for {who}",
            "anong resto ang (okay|maganda) puntahan?",
            "may alam ka bang (good|nice) na restaurant?",
            "where pwede kumain na (sulit|masarap)?",
            "list mo nga yung mga resto (dito|na okay)",
            "saan ang best na restaurant (ngayon|for us)?",
            "may new restaurants ba na (okay|worth it)?",
        ],
    },
    "food_category": {
        "en": [
            "where can I find (good|the best|) {cat}?",
            "do you have {cat}?",
            "any {cat} (dishes|options|places)?",
            "I want {cat}( today| tonight|).",
            "I'm craving {cat}( right now|).",
            "show me {cat} (dishes|meals|places)",
            "who serves (good|) {cat}?",
            "where can I get {dish}?",
            "is there {dish} (anywhere|available)?",
            "looking for {cat}",
            "recommend some {cat} (dishes|places)",
            "which restaurants serve {dish}?",
            "I'd like {cat} or {cat2}",
            "any place that has good {dish}?",
            "what {cat} dishes are available?",
            "I feel like having {cat}",
            "~what about {cat}?", "~how about {cat}?", "~{cat} please", "~any {cat}?",
            "~do they have {cat}?", "~{cat} or {cat2}?",
        ],
        "tl": [
            "saan may (masarap na|) {cat}?",
            "may {cat} ba (kayo|dito|sila)?",
            "meron bang {cat}?",
            "gusto ko ng {cat}",
            "nagke-crave ako ng {cat}",
            "saan makakabili ng {dish}?",
            "sino ang may {dish}?",
            "may nagbebenta ba ng {dish}?",
            "pakita mo ang mga {cat}",
            "hanap ako ng {cat}",
            "may {cat} o {cat2} ba?",
            "anong mga {cat} ang meron?",
            "saan masarap ang {dish}?",
            "gusto kong kumain ng {cat}",
            "~{cat} naman", "~pano kung {cat}?", "~{cat} sana", "~may {cat} ba sila?",
            "~yung may {cat}", "~gusto ko {cat}",
        ],
        "tg": [
            "(saan|san) may masarap na {cat}?",
            "craving ako ng {cat}",
            "gusto ko ng {cat}, saan meron?",
            "any {cat} dyan?",
            "may alam ka bang masarap na {dish}?",
            "pa-suggest ng {cat} dishes",
            "saan pwede maka-order ng {dish}?",
            "looking for {cat}, meron ba?",
            "may {cat} options ba?",
            "where can I find (masarap na|legit na) {dish}?",
            "~what about {cat} naman?", "~{cat} naman please", "~how about {cat} na lang?",
            "~{cat} na lang", "~meron bang {cat} sila?",
        ],
    },
    "cuisine_preference": {
        "en": [
            "I want {cuisine} food( tonight| today|).",
            "any {cuisine} restaurants?",
            "where can I get {cuisine} food?",
            "I'm craving {cuisine}( food|).",
            "do you know a good {cuisine} (place|restaurant)?",
            "I'm in the mood for {cuisine}( food|).",
            "is there {cuisine} food (anywhere|around|on dineai)?",
            "recommend some {cuisine} dishes",
            "something {cuisine} please",
            "what {cuisine} restaurants are there?",
            "I'd love some {cuisine} cuisine",
            "~what about {cuisine}?", "~how about {cuisine} food?", "~any {cuisine} place?",
            "~{cuisine} would be nice",
        ],
        "tl": [
            "may {cuisine} food ba?",
            "gusto ko ng {cuisine} na pagkain",
            "saan may {cuisine} na kainan?",
            "may {cuisine} restaurant ba (dito|sa listahan)?",
            "trip ko ng {cuisine} (ngayon|ngayong gabi)",
            "saan masarap ang {cuisine} food?",
            "naghahanap ako ng {cuisine} na kainan",
            "may alam ka bang {cuisine} na kainan?",
            "~{cuisine} naman", "~{cuisine} food sana", "~pano kung {cuisine}?",
        ],
        "tg": [
            "craving ako ng {cuisine} food",
            "may {cuisine} resto ba?",
            "saan may legit na {cuisine} food?",
            "gusto ko ng {cuisine} cuisine, meron ba?",
            "{cuisine} food naman (please|sana)",
            "any {cuisine} na kainan (dito|dyan)?",
            "looking for {cuisine} food, saan meron?",
            "~{cuisine} naman please", "~how about {cuisine} na lang?",
        ],
    },
    "budget_inquiry": {
        "en": [
            "I only have {amt}. What can I get?",
            "food {budget}?",
            "any meals {budget}?",
            "what can I eat with {amt}?",
            "my budget is {amt}( only|).",
            "is {amt} enough for {who}?",
            "what's the cheapest (meal|food) (you can find|available)?",
            "I'm on a tight budget. Any cheap meals?",
            "cheap eats please",
            "budget meals {budget}",
            "something around {amt}( please|)",
            "I want a meal {budget}",
            "can I eat well with just {amt}?",
            "any options in the {range} range?",
            "what can {amt} buy me?",
            "{cat} {budget}?",
            "I want {cat} {budget}",
            "food {budget} in {town}?",
            "where can I eat {budget} in {town}?",
            "any {cuisine} food {budget}?",
            "~below {amt}.", "~under {amt}", "~something cheaper?", "~cheaper options please",
            "~within {amt} please", "~{budget} please", "~{range} only",
        ],
        "tl": [
            "may pagkain ba {budget}?",
            "{amt} lang ang budget ko, ano ang pwede?",
            "ano ang mabibili ko sa {amt}?",
            "kasya ba ang {amt} para sa {who}?",
            "may murang pagkain ba?",
            "ano ang pinakamurang ulam?",
            "nagtitipid ako, may mura ba?",
            "ano ang pasok sa {amt}?",
            "may budget meal ba {budget}?",
            "gusto ko ng {cat} {budget}",
            "may {cat} ba {budget}?",
            "saan may kainan sa {town} {budget}?",
            "sapat na ba ang {amt} para sa {who}?",
            "~yung mura lang sana", "~{amt} lang", "~mga {amt} lang", "~wala pang {amt}",
            "~mas mura sana", "~hanggang {amt} lang kaya ko", "~kahit {amt} lang",
        ],
        "tg": [
            "may meal ba {budget}?",
            "{amt} lang budget ko, ano pwede?",
            "gusto ko ng food {budget}",
            "budget meal naman (dyan|please)",
            "something cheap lang, {budget}",
            "tipid mode ako, any budget meals?",
            "pasok ba ang {amt} for {who}?",
            "ano best na food for {amt}?",
            "{range} lang kaya namin, may options ba?",
            "gusto ko ng {cat} meal {budget}",
            "any {cat} {budget}?",
            "may resto ba sa {town} {budget}?",
            "pinakamura na meal dyan?",
            "~below {amt} lang sana", "~{amt} max", "~cheaper naman please", "~yung mura lang please",
            "~budget ko {amt}", "~{range} lang",
        ],
    },
    "location_based_recommendation": {
        "en": [
            "restaurants in {town}",
            "where can I eat in {town}?",
            "any good places to eat in {town}?",
            "recommend restaurants in {town}",
            "I'm in {town}. Where should I eat?",
            "what's good to eat in {town}?",
            "show me places near {landmark} in {town}",
            "restaurants near me",
            "anything (nearby|near me|around here)?",
            "what's the nearest restaurant?",
            "places to eat around here",
            "I'm staying in {town}. Any food spots?",
            "food spots in {town}?",
            "is there a restaurant in {town}?",
            "which restaurants are in {town}?",
            "I'm near {landmark} in {town}. Where can I eat?",
            "{cat} places in {town}?",
            "where can I get {cat} in {town}?",
            "any {cuisine} restaurants in {town}?",
            "~in {town}.", "~{town}.", "~how about in {town}?", "~what about {town}?",
            "~somewhere in {town}", "~near {landmark} in {town}", "~preferably in {town}",
            "~around {town} please", "~something nearby",
        ],
        "tl": [
            "saan may kainan sa {town}?",
            "may kainan ba sa {town}?",
            "anong masarap na kainan sa {town}?",
            "nasa {town} ako, saan pwedeng kumain?",
            "malapit sa {landmark} ng {town}, may kainan ba?",
            "ano ang malapit na kainan dito?",
            "may malapit bang kainan?",
            "taga-{town} ako, saan masarap kumain dito?",
            "pakita mo ang mga kainan sa {town}",
            "saan may {cat} sa {town}?",
            "may {cuisine} na kainan ba sa {town}?",
            "ano ang pinakamalapit na kainan?",
            "~sa {town}.", "~sa {town} naman", "~{town} lang sana", "~dito lang sa {town}",
            "~yung malapit lang sana", "~sa may {landmark} ng {town}",
        ],
        "tg": [
            "resto sa {town}?",
            "any resto sa {town}?",
            "recommend ka naman ng restaurant sa {town}",
            "saan masarap kumain sa {town}?",
            "nasa {town} ako ngayon, any food spots?",
            "may malapit ba na resto dito?",
            "food trip sa {town}, saan maganda?",
            "any {cat} place sa {town}?",
            "looking for resto near {landmark} sa {town}",
            "saan ang nearest na kainan?",
            "~{town} naman please", "~how about sa {town}?", "~sa {town} na lang",
            "~nearby lang sana", "~yung near {landmark} sa {town}",
        ],
    },
    "dietary_preference": {
        "en": [
            "any {diet} options?",
            "do you have {diet} dishes?",
            "{dstmt}. What can I eat?",
            "{dstmt}, any suggestions?",
            "I need something {diet}( for {meal}|)",
            "{diet} meals please",
            "where can I find {diet} food?",
            "is there anything {diet}?",
            "I prefer {diet} food",
            "recommend {diet} restaurants",
            "{dstmt}. Which restaurants are safe for me?",
            "{diet} food in {town}?",
            "~something {diet} please", "~oh, and {diet} please", "~{dstmt}, by the way",
            "~{diet} options only",
        ],
        "tl": [
            "may pagkain bang {diet}?",
            "gusto ko ng pagkain na {diet}",
            "{dstmt}, ano ang pwede sa akin?",
            "{dstmt}. May mairerekomenda ka ba?",
            "saan may {diet} na pagkain?",
            "may ulam ba na {diet}?",
            "{dstmt}, saan ako pwedeng kumain?",
            "hanap ako ng pagkaing {diet}",
            "~yung {diet} sana", "~{dstmt} pala", "~dapat {diet} ha",
        ],
        "tg": [
            "any {diet} options dyan?",
            "may {diet} food ba?",
            "{dstmt} eh, any suggestions?",
            "looking for {diet} na food",
            "{dstmt}, saan pwede kumain?",
            "may resto ba na may {diet} options?",
            "gusto ko ng {diet} meal for {meal}",
            "~{diet} sana please", "~{dstmt} pala, okay lang ba?", "~{diet} options lang please",
        ],
    },
    # ---------------------------------------------------------------- restaurant questions
    "restaurant_location": {
        "en": [
            "where is {resto}?", "where is {resto} located?", "what's the address of {resto}?",
            "how do I get to {resto}?", "how far is {resto} from {town}?",
            "can you give me directions to {resto}?", "is {resto} near {landmark}?",
            "send me the location of {resto}", "can you show {resto} on the map?",
            "what town is {resto} in?", "which barangay is {resto} in?", "is {resto} along the highway?",
            "how long is the ride from {town} to {resto}?",
            "~where is it?", "~where exactly is it?", "~how do I get there?", "~is it far from {town}?",
            "~send me the location", "~where's that restaurant?",
        ],
        "tl": [
            "saan ang {resto}?", "saan banda ang {resto}?", "saan matatagpuan ang {resto}?",
            "paano pumunta sa {resto} galing {town}?", "malayo ba ang {resto} sa {landmark}?",
            "ano ang address ng {resto}?", "ituro mo nga kung saan ang {resto}",
            "nasaang bayan ang {resto}?", "gaano kalayo ang {resto} mula {town}?",
            "~saan banda yun?", "~paano pumunta dun?", "~malapit ba yun sa {landmark}?",
            "~saan yun eksakto?", "~malayo ba yun sa {town}?",
        ],
        "tg": [
            "san banda ang {resto}?", "pa-send ng location ng {resto}", "how far ang {resto} from {town}?",
            "may map ba ng {resto}?", "address ng {resto} please",
            "paano pumunta sa {resto} from {landmark}?", "saan located ang {resto}?",
            "~saan exactly yung resto?", "~pa-send ng location please", "~how far yun from {town}?",
            "~directions papunta dun?",
        ],
    },
    "restaurant_information": {
        "en": [
            "what time does {resto} open?", "is {resto} open now?", "what are {resto}'s opening hours?",
            "when does {resto} close?", "is {resto} open on Sundays?", "does {resto} deliver?",
            "does {resto} accept GCash?", "can I make a reservation at {resto}?",
            "what's the contact number of {resto}?", "does {resto} have (wifi|aircon|a function room)?",
            "is {resto} open (today|tonight|right now)?", "tell me about {resto}",
            "does {resto} offer takeout?", "is {resto} pet-friendly?", "how can I contact {resto}?",
            "does {resto} have a Facebook page?", "does {resto} cater events?",
            "is dine-in available at {resto}?",
            "~are they open now?", "~what time do they close?", "~do they deliver?",
            "~can I reserve a table?", "~do they accept GCash?", "~what are their hours?",
        ],
        "tl": [
            "anong oras bukas ang {resto}?", "bukas pa ba ang {resto}?", "anong oras nagsasara ang {resto}?",
            "bukas ba ang {resto} tuwing linggo?", "nagde-deliver ba ang {resto}?",
            "tumatanggap ba ng gcash ang {resto}?", "pwede bang magpa-reserve sa {resto}?",
            "ano ang numero ng {resto}?", "may aircon ba sa {resto}?",
            "pwede bang mag-takeout sa {resto}?", "ano ang oras ng {resto}?",
            "ikwento mo nga ang tungkol sa {resto}",
            "~bukas pa ba sila?", "~anong oras sila nagsasara?", "~nagde-deliver ba sila?",
            "~pwede bang magpa-reserve dun?", "~ano ang numero nila?",
        ],
        "tg": [
            "open pa ba ang {resto}?", "what time nagsasara ang {resto}?", "may delivery ba ang {resto}?",
            "pwede ba mag-reserve sa {resto} for {who}?", "contact number ng {resto} please",
            "open ba ang {resto} ng sunday?", "may wifi ba sa {resto}?", "accept ba ng {resto} ang gcash?",
            "dine-in ba or takeout lang sa {resto}?", "ano ang store hours ng {resto}?",
            "~open pa ba sila now?", "~what time sila nagsasara?", "~may delivery ba sila?",
            "~contact number nila please", "~pwede ba mag-reserve?",
        ],
    },
    "menu_inquiry": {
        "en": [
            "what's on the menu at {resto}?", "can I see the menu of {resto}?", "what does {resto} serve?",
            "show me {resto}'s menu", "what dishes does {resto} have?", "what's available at {resto} today?",
            "does {resto} have a menu online?", "menu of {resto} please",
            "what kind of food does {resto} offer?", "list the dishes at {resto}",
            "what are the menu options at {resto}?", "what can I order at {resto}?",
            "~what's on their menu?", "~can I see the menu?", "~what do they serve?", "~menu please",
            "~what can I order there?",
        ],
        "tl": [
            "ano ang menu ng {resto}?", "pakita mo nga ang menu ng {resto}", "ano ang mga ulam sa {resto}?",
            "ano ang hinahain sa {resto}?", "ano ang meron sa {resto}?",
            "pwede ko bang makita ang menu ng {resto}?", "ano ang available sa {resto} ngayon?",
            "ano ang pwedeng orderin sa {resto}?",
            "~ano ang menu nila?", "~ano ang mga ulam nila?", "~pwede ko bang makita ang menu nila?",
            "~ano ang hinahain nila?",
        ],
        "tg": [
            "patingin ng menu ng {resto}", "what's on the menu ng {resto}?", "may menu ba ang {resto} dito?",
            "ano ang mga food sa {resto}?", "ano ang mga dishes ng {resto}?",
            "pa-check naman ng menu ng {resto}", "ano pwede i-order sa {resto}?",
            "~ano menu nila?", "~patingin ng menu please", "~pa-check naman ng menu nila",
            "~ano mga dishes nila?",
        ],
    },
    "price_inquiry": {
        "en": [
            "how much is the {dish} at {resto}?", "how much is {dish}?", "what's the price of {dish}?",
            "how much does a meal at {resto} cost?", "is {resto} expensive?",
            "what's the price range at {resto}?", "how much per person at {resto}?",
            "are the prices at {resto} reasonable?", "what are the prices at {resto}?",
            "any promos at {resto}?", "does {resto} have student discounts?",
            "how much would {who} spend at {resto}?", "how much is a {dish} (meal|order) usually?",
            "~how much is it?", "~how much does it cost?", "~how much is their {dish}?",
            "~is it expensive?", "~what's their price range?", "~how much per person?",
        ],
        "tl": [
            "magkano ang {dish}?", "magkano ang {dish} sa {resto}?", "magkano ang isang order ng {dish}?",
            "mahal ba sa {resto}?", "magkano ang presyo ng {dish} sa {resto}?",
            "magkano kaya ang magagastos namin sa {resto}?", "magkano ang average na gastos sa {resto}?",
            "may promo ba sa {resto}?", "may discount ba para sa senior sa {resto}?",
            "magkano ang pinakamahal sa menu ng {resto}?",
            "magkano ang dapat kong dalhin para sa {who} sa {resto}?",
            "~magkano po yun?", "~magkano ang {dish} nila?", "~mahal ba dun?", "~magkano ang presyo nila?",
        ],
        "tg": [
            "how much ang {dish} sa {resto}?", "magkano ang price ng {dish}?", "pricey ba sa {resto}?",
            "magkano per head sa {resto}?", "price range ng {resto}?", "may promo ba ngayon sa {resto}?",
            "magkano yung {dish} sa {resto}?", "expensive ba ang food sa {resto}?",
            "~how much yun?", "~magkano yung {dish} nila?", "~pricey ba sila?", "~price range nila?",
        ],
    },
    "restaurant_rating": {
        "en": [
            "what are the reviews of {resto}?", "is {resto} good?", "how many stars does {resto} have?",
            "what's the rating of {resto}?", "top rated restaurants( in {town}| near me|)",
            "which restaurant has the best reviews?", "are the reviews for {resto} good?",
            "what do people say about {resto}?", "show me the highest rated restaurants( in {town}|)",
            "is {resto} worth it?", "best reviewed {cat} place?", "which {cuisine} restaurant has the best rating?",
            "~which has the highest rating?", "~which one is the best rated?", "~which one has good reviews?",
            "~are they rated well?", "~sort by rating please", "~which of those has the best reviews?",
            "~top rated only",
        ],
        "tl": [
            "alin ang may pinakamataas na rating?", "ano ang rating ng {resto}?",
            "maganda ba ang reviews ng {resto}?", "ilang stars ang {resto}?",
            "ano ang sabi ng mga tao tungkol sa {resto}?", "alin ang may pinakamaraming magandang review sa {town}?",
            "masarap ba talaga sa {resto}?", "may magagandang review ba ang {resto}?",
            "alin ang may pinakamagandang review sa {town}?",
            "~alin dun ang pinakamataas ang rating?", "~ano ang rating nila?", "~ilan ang stars nila?",
            "~alin sa kanila ang pinakamaganda ang review?",
        ],
        "tg": [
            "which one ang may highest rating?", "rating ng {resto}?", "legit ba ang reviews ng {resto}?",
            "ano ang top rated na resto sa {town}?", "okay ba ang {resto} based sa reviews?",
            "worth it ba sa {resto}?", "ilang stars ang {resto} sa dineai?",
            "best rated na {cat} place dito?",
            "~yung highest rated lang", "~alin dyan ang may best reviews?", "~top rated lang please",
            "~ano ratings nila?",
        ],
    },
    "comparison": {
        "en": [
            "compare {resto} and {resto2}", "which is better, {resto} or {resto2}?", "{resto} vs {resto2}?",
            "what's the difference between {resto} and {resto2}?", "which is cheaper, {resto} or {resto2}?",
            "which is closer to {town}, {resto} or {resto2}?", "{resto} or {resto2} for {who}?",
            "is {resto} better than {resto2}?", "how does {resto} compare to {resto2}?",
            "which has more options, {resto} or {resto2}?", "who has better {dish}, {resto} or {resto2}?",
            "~between the two, which is cheaper?", "~which of them has better food?",
            "~which one should I choose?", "~compare their prices", "~which of the two is closer?",
        ],
        "tl": [
            "alin ang mas masarap, {resto} o {resto2}?", "ikumpara mo nga ang {resto} at {resto2}",
            "ano ang pinagkaiba ng {resto} at {resto2}?", "mas maganda ba ang {resto} kaysa sa {resto2}?",
            "alin ang mas malapit sa {town}, {resto} o {resto2}?", "alin ang mas mura, {resto} o {resto2}?",
            "mas masarap ba ang {dish} sa {resto} kaysa sa {resto2}?",
            "~alin ang mas mura sa dalawa?", "~alin sa dalawa ang mas masarap?", "~alin ang pipiliin ko?",
            "~alin ang mas malapit sa kanila?",
        ],
        "tg": [
            "{resto} or {resto2}, alin mas okay?", "compare mo nga ang {resto} at {resto2}",
            "mas cheap ba sa {resto} kaysa sa {resto2}?", "alin ang mas sulit, {resto} or {resto2}?",
            "alin mas masarap ang {dish}, {resto} or {resto2}?", "{resto} vs {resto2}, alin mas maganda?",
            "~which is better sa dalawa?", "~alin mas worth it sa kanila?", "~compare mo nga yung dalawa",
            "~alin mas near sa dalawa?",
        ],
    },
    "food_information": {
        "en": [
            "what is {dish}?", "what's in {dish}?", "is {dish} spicy?", "what are the ingredients of {dish}?",
            "how is {dish} cooked?", "is {dish} healthy?", "what does {dish} taste like?",
            "how big is a serving of {dish}?", "can you describe {dish}?", "is {dish} sweet or salty?",
            "what goes well with {dish}?", "is {dish} a Filipino dish?", "is {dish} served hot or cold?",
            "how many people can one order of {dish} feed?", "what's the origin of {dish}?",
        ],
        "tl": [
            "ano ang {dish}?", "ano ang sangkap ng {dish}?", "maanghang ba ang {dish}?",
            "paano niluluto ang {dish}?", "ano ang lasa ng {dish}?", "may gata ba ang {dish}?",
            "sabaw ba ang {dish}?", "matamis ba ang {dish}?", "pang-ilang tao ang isang order ng {dish}?",
            "ano ang kapares ng {dish}?", "saan nagmula ang {dish}?", "ano ang laman ng {dish}?",
        ],
        "tg": [
            "what is {dish} ba?", "ano ingredients ng {dish}?", "spicy ba ang {dish}?",
            "ano lasa ng {dish}, sweet ba?", "good for how many people ang {dish}?", "may sabaw ba ang {dish}?",
            "healthy ba ang {dish}?", "paano niluluto ang {dish}, fried ba?", "ano ang ka-partner ng {dish}?",
        ],
    },
    # ---------------------------------------------------------------- conversation management
    "follow_up_question": {
        "en": [
            "can you show me other restaurants?", "are there other options?", "what else do you have?",
            "any alternatives?", "can you give me more suggestions?", "show me more results",
            "~any others?", "~anything else?", "~what else?", "~show me more", "~more options please",
            "~tell me more about the first one", "~what about the second one?", "~tell me more about it",
            "~next", "~I'll go with the second one", "~and the third one?", "~okay, what's next?",
            "~something different please", "~not that one, another please", "~can I see the rest?",
        ],
        "tl": [
            "may iba pa bang kainan?", "may iba pa bang pagpipilian?", "magbigay ka pa ng ibang suhestiyon",
            "~ano pa?", "~may iba pa ba?", "~iba pa?", "~meron pa bang iba?", "~yung una, ano meron dun?",
            "~yung pangalawa naman?", "~ikwento mo pa tungkol dun", "~dagdagan mo pa",
            "~ano pa ang pwede?", "~iba naman", "~sige, yung pangalawa na lang", "~may kasunod pa?",
            "~bukod dyan, ano pa?",
        ],
        "tg": [
            "may iba pa bang options?", "show me other restaurants naman", "give me more suggestions please",
            "~may iba pa ba options?", "~more pa please", "~ano pa other choices?",
            "~yung first one, tell me more", "~how about yung pangalawa?", "~next please",
            "~iba naman please", "~may others pa ba?", "~show more naman", "~yung third, ano meron?",
        ],
    },
    "clarification": {
        "en": [
            "what do you mean?", "I don't understand( your answer|).", "can you explain that( again|)?",
            "huh?", "sorry, what?", "can you repeat that?", "can you say that again?", "I'm confused.",
            "what does that mean?", "could you clarify?", "say that in simpler words please",
            "I didn't get that", "come again?", "which one do you mean?", "what are you talking about?",
        ],
        "tl": [
            "ano'ng ibig mong sabihin?", "hindi ko maintindihan", "di ko gets", "pakiulit nga",
            "ano ulit?", "ha?", "paki-explain nga", "naguguluhan ako", "ano yun?", "hindi ko naintindihan",
            "pwede mo bang ipaliwanag?", "alin doon ang tinutukoy mo?", "pakilinaw naman",
        ],
        "tg": [
            "what do you mean ba?", "di ko gets, pakiexplain", "huh? ano ulit?",
            "medyo confusing, paki-clarify", "sorry, di ko na-gets", "can you explain ulit?",
            "ano meaning nun?", "anong ibig sabihin nun?", "wait, di ko naintindihan",
        ],
    },
    "fallback": {
        "en": [
            "what's the weather (today|tomorrow)?", "who won the game last night?",
            "can you help me with my homework?", "what's (25 times 4|the square root of 81)?", "tell me the news",
            "how do I fix my phone?", "what's the capital of Japan?", "play some music",
            "I need a job", "what time is it?", "translate this to English", "write me a poem",
            "what's the bitcoin price?", "recommend a good (movie|phone|laptop|song|book)",
            "where can I buy (shoes|a phone|load|clothes)?", "how do I get a driver's license?",
            "asdfghjkl", "test", "???", "qwerty", "lorem ipsum", "can you send money?",
            "how do I reset my password on facebook?", "what's a good gift for my mom?",
        ],
        "tl": [
            "anong panahon (ngayon|bukas)?", "uulan ba bukas?", "pakigawa ng assignment ko",
            "sino ang nanalo sa laro kagabi?", "magkano ang pamasahe papuntang bayan?",
            "saan makakabili ng cellphone?", "pa-load naman", "kumanta ka nga", "ano ang balita ngayon?",
            "paano mag-apply ng passport?", "sino ang crush mo?", "anong oras na?", "asdasd",
            "pautang naman", "ano ang magandang regalo sa nanay ko?", "saan may bentahan ng damit?",
            "paano mag-enroll sa kolehiyo?",
        ],
        "tg": [
            "can you help me sa homework ko?", "ano weather today?", "recommend ka naman ng good movie",
            "saan pwede bumili ng shoes?", "magkano ang load?", "play music naman", "anong news today?",
            "test test", "pa-translate naman nito", "may tips ka ba sa job interview?",
            "paano mag-download ng games?", "ano magandang phone ngayon?",
        ],
    },
}

# Conversations: the first turn is one of these (weights), refinements and follow-ups
# come after it.
CONVERSATION_OPENERS = {
    "restaurant_search": 0.26, "food_recommendation": 0.16, "food_category": 0.18, "cuisine_preference": 0.08,
    "budget_inquiry": 0.12, "location_based_recommendation": 0.12, "dietary_preference": 0.08,
}
CONVERSATION_REFINEMENTS = {
    "location_based_recommendation": 0.27, "budget_inquiry": 0.27, "food_category": 0.22,
    "cuisine_preference": 0.1, "dietary_preference": 0.14,
}
CONVERSATION_FOLLOW_UPS = {
    "restaurant_rating": 0.15, "follow_up_question": 0.27, "menu_inquiry": 0.12, "price_inquiry": 0.11,
    "restaurant_location": 0.11, "restaurant_information": 0.11, "comparison": 0.08, "clarification": 0.1,
}

# Merge the second-pass templates and slots.
from dataset_templates_extra import (  # noqa: E402
    ADJECTIVES, COUNTS, EXTRA_TEMPLATES, OCCASIONS, ORDINALS, PRODUCTS, SUBJECTS, TERMS, TOPICS,
)

for _intent, _by_lang in EXTRA_TEMPLATES.items():
    for _lang, _items in _by_lang.items():
        TEMPLATES[_intent].setdefault(_lang, []).extend(_items)

from dataset_templates_extra2 import CONTEXT_CLAUSES, EXTRA_TEMPLATES_2  # noqa: E402

for _intent, _by_lang in EXTRA_TEMPLATES_2.items():
    for _lang, _items in _by_lang.items():
        TEMPLATES[_intent].setdefault(_lang, []).extend(_items)

from dataset_templates_extra3 import EXTRA_TEMPLATES_3  # noqa: E402

for _intent, _by_lang in EXTRA_TEMPLATES_3.items():
    for _lang, _items in _by_lang.items():
        TEMPLATES[_intent].setdefault(_lang, []).extend(_items)
