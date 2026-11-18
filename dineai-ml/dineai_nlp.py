"""
Shared NLP helpers for the DineAI intent classifier.

Everything here is deterministic and rule-based:

- clean_text():      the text normalisation applied before TF-IDF (training and prediction).
- dedupe_key():      the key used to detect exact and near-exact duplicate samples.
- detect_language(): English / Tagalog / Taglish tagging from function-word lexicons.
- EntityExtractor:   budget, municipality, food category, dish, cuisine, dietary and
                     restaurant extraction. It mirrors the backend's
                     app/Services/Chatbot/MessageInterpreter.php so both agree on what
                     DineAI supports (the 7 municipalities of Oriental Mindoro's 2nd
                     District, the 12 seeded food categories, the FoodAttribute values).
- DialogueState:     carries entities across turns so follow-ups such as "In Gloria."
                     or "Below 150 pesos." refine the previous request instead of being
                     treated as independent messages.
"""

from __future__ import annotations

import re
import unicodedata
from dataclasses import dataclass, field

# --------------------------------------------------------------------------------------
# Supported domain values (kept in sync with the Laravel backend)
# --------------------------------------------------------------------------------------

# App\Enums\Municipality::secondDistrict()
SUPPORTED_MUNICIPALITIES = [
    "bansud", "bongabong", "bulalacao", "gloria", "mansalay", "pinamalayan", "roxas",
]

# MessageInterpreter::OUTSIDE_AREAS: places customers ask about that DineAI doesn't cover.
OUTSIDE_AREAS = [
    "calapan", "pola", "naujan", "victoria", "socorro", "puerto galera", "baco", "san teodoro",
    "manila", "batangas", "occidental mindoro", "san jose", "mamburao",
]

# Database\Seeders\FoodCategorySeeder slugs with the synonyms the backend uses
# (MessageInterpreter::CATEGORY_SYNONYMS) plus a few extra Tagalog and dish words.
CATEGORY_SYNONYMS = {
    "filipino-food": ["filipino food", "filipino", "pinoy", "lutong bahay", "lutong pinoy", "local food"],
    "chicken": ["chicken", "inasal", "manok", "wings", "fried chicken", "chicken joy"],
    "seafood": ["seafood", "seafoods", "fish", "shrimp", "prawn", "prawns", "crab", "squid", "tuna", "bangus",
                "tilapia", "shellfish", "isda", "hipon", "pusit", "alimango", "talaba", "kinilaw",
                "pagkaing-dagat", "lamang-dagat"],
    "pork": ["pork", "lechon", "liempo", "sisig", "baboy", "lechon kawali", "crispy pata", "porkchop", "pork chop"],
    "beef": ["beef", "steak", "baka", "bulalo", "tapa", "kare-kare", "beef tapa"],
    "noodles-and-pasta": ["noodle", "noodles", "pasta", "pancit", "pansit", "spaghetti", "ramen", "mami", "lomi",
                          "bihon", "canton", "carbonara", "lasagna", "miki", "udon", "soba", "pho"],
    "rice-meals": ["rice meal", "rice meals", "silog", "tapsilog", "longsilog", "tocilog", "rice bowl", "kanin",
                   "silog meals", "chaofan", "fried rice"],
    "vegetables": ["vegetable", "vegetables", "veggie", "veggies", "gulay", "pinakbet", "chopsuey", "chop suey",
                   "laing", "ginataang gulay"],
    "healthy-food": ["healthy", "salad", "salads", "diet", "low calorie", "low-calorie", "healthy food"],
    "desserts": ["dessert", "desserts", "halo-halo", "halo halo", "cake", "ice cream", "leche flan", "sweets",
                 "panghimagas", "kakanin", "bibingka", "puto", "suman", "maja blanca"],
    "snacks": ["snack", "snacks", "merienda", "fries", "siomai", "turon", "lumpia", "kwek-kwek", "fishball",
               "fishballs", "banana cue", "siopao"],
    "cafe-and-drinks": ["coffee", "cafe", "café", "tea", "milk tea", "milktea", "drinks", "juice", "shake",
                        "shakes", "kape", "iced coffee", "frappe", "beverage", "beverages", "inumin", "buko juice",
                        "smoothie", "palamig"],
}

# Dishes without a seeded category of their own. The backend searches these words in
# menu item names/descriptions.
DISH_WORDS = [
    "pizza", "burger", "burgers", "hamburger", "sandwich", "sandwiches", "tacos", "taco", "burrito", "nachos",
    "quesadilla", "sushi", "sashimi", "tempura", "katsu", "donburi", "samgyupsal", "samgyup", "bibimbap",
    "kimchi", "tteokbokki", "dimsum", "dim sum", "siomai", "siopao", "chowking", "adobo", "sinigang",
    "tinola", "bicol express", "pinakbet", "kare-kare", "bulalo", "sisig", "lechon", "lomi", "pancit",
    "halo-halo", "leche flan", "turon", "lumpia", "inasal", "tapsilog", "longsilog", "carbonara", "spaghetti",
    "lasagna", "ramen", "udon", "soba", "pho", "steak", "wings", "fries", "kinilaw", "paksiw", "ginataan", "laing", "chopsuey",
    "milk tea", "bibingka", "puto", "suman", "goto", "arroz caldo", "lugaw", "batchoy", "mami", "pares",
]

CUISINE_WORDS = {
    "filipino": ["filipino", "pinoy", "lutong pinoy", "lutong bahay", "local food"],
    # "hapon" is left out on purpose: it also means "afternoon" ("ngayong hapon").
    "japanese": ["japanese", "japanese food", "pagkaing hapon", "jap food"],
    "korean": ["korean", "k-food", "korean food", "kbbq", "k bbq", "samgyup", "samgyupsal"],
    "chinese": ["chinese", "chinese food", "intsik", "chinese-style"],
    "american": ["american", "american food", "western", "fast food", "american-style"],
    "italian": ["italian", "italian food"],
    "mexican": ["mexican", "mexican food", "tex-mex"],
}

# FoodAttribute values (spicy, vegetarian, no_pork, for_sharing, kid_friendly) plus
# preferences customers express that DineAI cannot filter on yet (flagged unsupported).
DIETARY_WORDS = {
    "spicy": ["spicy", "maanghang", "hot and spicy", "anghang", "sili", "may sili", "spice"],
    "not_spicy": ["not spicy", "hindi maanghang", "di maanghang", "walang anghang", "mild", "hindi spicy", "no spice",
                  "can't handle spicy", "can't eat spicy", "no spicy", "ayoko ng maanghang", "ayaw ko ng maanghang",
                  "di ako kumakain ng maanghang", "hindi ako kumakain ng maanghang", "not too spicy"],
    "vegetarian": ["vegetarian", "meatless", "vegan", "no meat", "walang karne", "plant-based", "plant based",
                   "veggie only", "gulay lang"],
    "no_pork": ["no pork", "pork-free", "pork free", "halal", "without pork", "walang baboy", "bawal ang baboy",
                "bawal baboy", "di kumakain ng baboy", "hindi kumakain ng baboy", "hindi ako kumakain ng baboy",
                "bawal sa akin ang baboy", "muslim-friendly", "muslim friendly", "don't eat pork", "do not eat pork",
                "avoid pork", "can't eat pork", "no pork for me", "di ako kumakain ng baboy", "bawal ako sa baboy"],
    "healthy": ["healthy", "low calorie", "low-calorie", "low fat", "low-fat", "less oil", "hindi mamantika",
                "di mamantika", "nagda-diet", "nagdadiet", "on a diet", "diet", "masustansya", "masustansiya",
                "low carb", "low-carb", "keto"],
    "low_sugar": ["low sugar", "low-sugar", "less sugar", "sugar-free", "sugar free", "no sugar",
                  "hindi masyadong matamis", "di masyadong matamis", "diabetic", "may diabetes", "walang asukal",
                  "konting asukal", "less sweet", "avoid sugar", "watching my sugar", "bawal sa matamis",
                  "bawal ako sa matamis"],
    "low_sodium": ["low sodium", "low salt", "less salt", "hindi maalat", "di maalat", "konting asin", "high blood",
                   "highblood", "high blood pressure", "bawal sa maalat", "bawal ako sa maalat"],
    "allergy": ["allergic", "allergy", "allergies", "allergic ako", "may allergy", "bawal sa akin ang hipon",
                "bawal ako sa seafood", "peanut-free", "nut-free", "lactose", "gluten-free", "gluten free"],
    "for_sharing": ["for sharing", "pang-share", "pangsharing", "platter", "bilao", "pang-grupo", "family size",
                    "pang-barkada", "pang barkada", "for the family"],
    "kid_friendly": ["kid-friendly", "kid friendly", "kids", "for my kids", "pambata", "para sa bata",
                     "para sa mga bata", "children"],
}

# Attributes the recommendation engine can filter on (App\Enums\FoodAttribute) and
# the healthy-food category. Anything else is reported as unsupported.
SUPPORTED_DIETARY = {"spicy", "vegetarian", "no_pork", "for_sharing", "kid_friendly", "healthy"}

MEAL_TIME_WORDS = {
    "breakfast": ["breakfast", "almusal", "agahan", "brunch"],
    "lunch": ["lunch", "tanghalian", "pananghalian"],
    "dinner": ["dinner", "hapunan", "supper"],
    "merienda": ["merienda", "meryenda", "snack time", "afternoon snack"],
}

# MessageInterpreter::CHEAP_LIMIT: "cheap"/"affordable"/"mura" is taken as up to ₱150.
CHEAP_LIMIT = 150.0

CHEAP_WORDS = r"(cheap|cheaper|cheapest|affordable|budget-friendly|budget friendly|budget meal|budget meals|" \
              r"mura|murang|pinakamura|pinakamurang|tipid|matipid|sulit|pasok sa bulsa|student-friendly|" \
              r"student friendly|hindi mahal|di mahal|low-cost|low cost|inexpensive)"

# Tagalog and English number words used for prices ("dalawang daang piso", "one fifty").
NUMBER_WORDS = [
    (r"isang libo(ng)?", "1000"),
    (r"(isang daan|sandaan|isandaan)(g)?( at| at mga)? (singkwenta|limampu)", "150"),
    (r"dalawang daan(g)?( at| at mga)? (singkwenta|limampu)", "250"),
    (r"(isang daan|sandaan|isandaan)(g)?", "100"),
    (r"dalawang daan(g)?", "200"),
    (r"tatlong daan(g)?", "300"),
    (r"apat na raan(g)?", "400"),
    (r"limang daan(g)?", "500"),
    (r"dos(\s|-)?(siyentos|syentos)", "200"),
    (r"tres(\s|-)?(siyentos|syentos)", "300"),
    (r"(singkwenta|sinkwenta|limampu(ng)?)", "50"),
    (r"(otsenta|walumpu(ng)?)", "80"),
    (r"(one hundred and fifty|one fifty|a hundred fifty)", "150"),
    (r"(two hundred and fifty|two fifty)", "250"),
    (r"(one hundred|a hundred)", "100"),
    (r"two hundred", "200"),
    (r"three hundred", "300"),
    (r"fifty", "50"),
]

# --------------------------------------------------------------------------------------
# Text normalisation
# --------------------------------------------------------------------------------------

_EMOJI_AND_SYMBOLS = re.compile(r"[^\w\s₱'\-.,?!/]", re.UNICODE)


def _base_normalize(text: str) -> str:
    text = unicodedata.normalize("NFKC", str(text)).lower()
    text = text.replace("’", "'").replace("‘", "'").replace("–", "-").replace("—", "-")
    return text


def clean_text(text: str) -> str:
    """Normalisation applied before TF-IDF.

    - lowercases and NFKC-normalises
    - maps every amount to the token "num" and the peso sign to "peso", so the model
      learns "below num pesos" rather than memorising particular prices
    - squeezes letters repeated 3+ times ("hiiii" -> "hii")
    - drops emoji and punctuation, collapses whitespace
    """
    text = _base_normalize(text)
    text = re.sub(r"(\d),(\d{3})\b", r"\1\2", text)
    text = text.replace("₱", " peso ")
    text = re.sub(r"\bphp(?=\d)", "php ", text)
    text = re.sub(r"\bp(?=\d)", "peso ", text)
    text = re.sub(r"\d+(?:\.\d+)?", " num ", text)
    text = re.sub(r"([a-z])\1{2,}", r"\1\1", text)
    text = re.sub(r"[^\w\s']", " ", text)
    text = re.sub(r"_", " ", text)
    return re.sub(r"\s+", " ", text).strip()


def legacy_clean_text(text: str) -> str:
    """The v1 normalisation (lowercase + whitespace only), kept for like-for-like comparison."""
    text = str(text).lower()
    text = re.sub(r"\s+", " ", text)
    return text.strip()


def dedupe_key(text: str) -> str:
    """Two samples with the same key are duplicates for training purposes.

    Case, punctuation, emoji, repeated letters and spacing are ignored; words,
    word order and amounts are not.
    """
    text = _base_normalize(text)
    text = re.sub(r"(\d),(\d{3})\b", r"\1\2", text)
    text = re.sub(r"([a-z])\1{2,}", r"\1\1", text)
    text = re.sub(r"[^\w\s₱]", " ", text)
    return re.sub(r"\s+", " ", text).strip()


def tokens(text: str) -> list[str]:
    return re.findall(r"[a-zñ']+|\d+", _base_normalize(text))


# --------------------------------------------------------------------------------------
# Language identification
# --------------------------------------------------------------------------------------

TAGALOG_WORDS = set("""
ang ng mga sa si ni kay ay ba po opo oo hindi di wala walang meron mayroon may ako ko ka mo siya niya kami
kayo ninyo nyo niyo sila nila tayo natin namin akin amin iyo inyo kanila ito iyan yan iyon yun yung nito
niyan noon dito diyan doon dun d'yan andito andiyan nandito nandiyan saan san ano anong ano'ng anu anung
alin aling sino paano pano bakit kailan magkano ilan gaano gusto ayaw kain kumain kainan kakain kainin
masarap masarp sarap mura murang mahal pinakamura pinakamurang pinaka naman lang lng nga din rin pa na nang
kasi para pang kung pag kapag talaga sana muna ulit lamang lahat iba ibang iyong yong ngayon mamaya bukas
kahapon tanghalian hapunan almusal ulam inumin gutom busog salamat maraming paalam ingat sige tara
kumusta kamusta magandang maganda ganda gandang umaga hapon gabi tanghali malapit malayo bayan banda daan
pwede puwede pwd puede kaya kasya sapat abot pera piso lang pag-usapan usap mag pumunta punta
galing papunta nasaan nasa andun nandun kanina natin tayong subukan subok gusto ko gustong ayoko bawal
anghang maanghang matamis maalat mainit malamig sabaw gulay baboy manok baka isda hipon kanin tinapay
meryenda panghimagas pagkain kakanin luto lutong bahay handaan barkada kami kaming tao bata pamilya
asawa mag-asawa naming aming kanilang inyong sobrang sobra medyo masyado konti kaunti marami dami
pinakamasarap mabilis matagal bago luma una pangalawa huli susunod ibig sabihin gets intindi
maintindihan alam hindi ko sigurado siguro baka parang ganun ganoon ganito eh ah oh uy huy hoy pare
tol bes beh manoy manay kuya ate tita tito lola lolo nanay tatay hanap hinahanap maghanap makakita
makikita makahanap ipakita pakita pakisabi sabihin sabi tanong tanungin ilista ituro magkano-magkano
pasok tipid matipid sulit nagtitipid nasa mga dyan jan dto pra nmn ung kc lng sna nga sya cla
nakakabusog malinamnam nagke-crave tikman matikman orderin mabibili makakain pumili piliin nakapili
dalawa tatlo apat lima anim pito walo siyam sampu isa dalawang tatlong apat na limang
bukas sarado nagsasara nagbubukas oras anong oras tumatanggap tanggap pa-suggest i-suggest irekomenda
mairerekomenda magrekomenda rekomendasyon suhestiyon pinakamataas mataas mababa bituin
lugar lokasyon direksyon papaano gaano kalayo malayo malapit kalapit tabi harap likod
""".split())

ENGLISH_WORDS = set("""
the a an is are was were be been am i me my mine you your yours we our us they their them he she it its
this that these those what where when which who whom whose why how can could would should will shall may
might must do does did done have has had having want wants wanted need needs like likes love looking look
find show tell give get recommend recommendation recommendations suggest suggestion suggestions please pls
plz any some something anything everything nothing more most less least much many few only just also
too very really so but and or not no yes yeah yep ok okay with without for from to of in on at by about near
nearby around under below above over less than within between up down there here now today tonight tomorrow
morning afternoon evening night lunch dinner breakfast food foods meal meals dish dishes place places
restaurant restaurants resto eat eating eats ate good best better great nice tasty delicious yummy cheap
cheaper cheapest affordable expensive price prices cost costs budget enough pesos peso open close closed
hours time menu serve serves serving order delivery deliver available option options choice choices kind kinds
type types category categories rating ratings rated review reviews stars star top highest lowest compare
versus vs difference same other another else again first second third last next one two three four five
thanks thank bye goodbye hello hi hey morning afternoon evening sure maybe still already yet go going went
come coming know think mean meaning explain understand sorry what's where's how's it's i'm i'd i'll don't
doesn't can't cannot isn't aren't wasn't got gonna wanna gotta let's lets try trying want craving crave
hungry starving family friends friend date kids group people person spicy sweet salty healthy fresh hot cold
location located address directions far close how many much tell about info information contact number phone
call reservation reserve book table parking wifi accept payment cash card gcash dine takeout take out
which's whats wheres hows im dont cant u ur r ya yo sup lol haha thx ty tnx
""".split())

# Words shared by both languages or that carry no language signal (dishes, towns,
# loanwords used everywhere in Filipino speech).
NEUTRAL_WORDS = set(SUPPORTED_MUNICIPALITIES) | {
    "dineai", "bot", "chatbot", "ok", "okay", "pizza", "burger", "pasta", "chicken", "pork", "beef", "seafood",
    "coffee", "spaghetti", "fries", "milk", "tea", "shake", "cake", "sisig", "adobo", "sinigang", "lomi",
    "pancit", "halo", "num", "php", "hi", "hello", "bye", "thanks", "vs", "gcash", "wifi", "sushi", "ramen",
}


def detect_language(text: str, ignore_phrases: list[str] | None = None) -> str:
    """Return "English", "Tagalog" or "Taglish".

    A message is Taglish when it has at least two English and two Tagalog signal
    words; otherwise the dominant language wins (one loanword such as "budget" in a
    Tagalog sentence keeps it Tagalog). Messages with no signal words default to
    English.
    """
    text = _base_normalize(text)
    for phrase in ignore_phrases or []:
        text = text.replace(_base_normalize(phrase), " ")
    words = [w for w in tokens(text) if w not in NEUTRAL_WORDS and not w.isdigit()]
    tl = sum(1 for w in words if w in TAGALOG_WORDS)
    en = sum(1 for w in words if w in ENGLISH_WORDS and w not in TAGALOG_WORDS)
    if tl >= 2 and en >= 2:
        return "Taglish"
    if tl > en:
        return "Tagalog"
    if en > tl:
        return "English"
    if tl == 0 and en == 0:
        return "English"
    return "Taglish"


# --------------------------------------------------------------------------------------
# Entity extraction
# --------------------------------------------------------------------------------------

def _phrase_regex(phrases):
    ordered = sorted(set(phrases), key=len, reverse=True)
    return re.compile(r"(?<![\w-])(" + "|".join(re.escape(p) for p in ordered) + r")(?![\w-])")


_AMOUNT = r"(?:₱|php|p)?\s*(\d{2,5}(?:\.\d{1,2})?)\s*(?:pesos?|php|piso)?"
_NOT_TIME = r"(?!\s*(?:am|pm|a\.m|p\.m|ng (?:gabi|umaga|hapon|tanghali)|o'?clock|:\d|mins?|minutes?|minuto|km|kms|hrs?|hours?|oras|stars?|years?|taon|tao|people|persons?|pax|katao))"


@dataclass
class Entities:
    municipality: str | None = None
    outside_area: str | None = None
    near_me: bool = False
    open_now: bool = False
    max_price: float | None = None
    min_price: float | None = None
    budget_label: str | None = None
    assumed_budget: bool = False
    food_categories: list[str] = field(default_factory=list)
    dishes: list[str] = field(default_factory=list)
    cuisines: list[str] = field(default_factory=list)
    dietary: list[str] = field(default_factory=list)
    unsupported_dietary: list[str] = field(default_factory=list)
    meal_time: str | None = None
    restaurants: list[str] = field(default_factory=list)

    def as_dict(self, compact: bool = True) -> dict:
        data = {
            "municipality": self.municipality,
            "outside_area": self.outside_area,
            "near_me": self.near_me,
            "open_now": self.open_now,
            "max_price": self.max_price,
            "min_price": self.min_price,
            "budget_label": self.budget_label,
            "assumed_budget": self.assumed_budget,
            "food_categories": self.food_categories,
            "dishes": self.dishes,
            "cuisines": self.cuisines,
            "dietary": self.dietary,
            "unsupported_dietary": self.unsupported_dietary,
            "meal_time": self.meal_time,
            "restaurants": self.restaurants,
        }
        if compact:
            data = {k: v for k, v in data.items() if v not in (None, False, [], "")}
        return data


class EntityExtractor:
    """Rule-based entity extraction that mirrors the backend MessageInterpreter."""

    def __init__(self, restaurant_names: list[str] | None = None):
        self.restaurant_names = sorted(restaurant_names or [], key=len, reverse=True)
        self._towns = _phrase_regex(SUPPORTED_MUNICIPALITIES)
        self._outside = _phrase_regex(OUTSIDE_AREAS)
        self._categories = {slug: _phrase_regex(words) for slug, words in CATEGORY_SYNONYMS.items()}
        self._dishes = _phrase_regex(DISH_WORDS)
        self._cuisines = {name: _phrase_regex(words) for name, words in CUISINE_WORDS.items()}
        self._dietary = {name: _phrase_regex(words) for name, words in DIETARY_WORDS.items()}
        self._meals = {name: _phrase_regex(words) for name, words in MEAL_TIME_WORDS.items()}

    @staticmethod
    def _normalize(text: str) -> str:
        text = _base_normalize(text)
        text = re.sub(r"(\d),(\d{3})\b", r"\1\2", text)
        # "mag-korean", "taga-bansud", "pang-merienda": separate the prefix from the word
        text = re.sub(r"\b(mag|taga|pang|pam|maka)-(?=[a-z])", r"\1 ", text)
        # common informal spellings
        for informal, formal in (("dont", "don't"), ("cant", "can't"), ("im", "i'm"), ("doesnt", "doesn't")):
            text = re.sub(rf"\b{informal}\b", formal, text)
        for pattern, value in NUMBER_WORDS:
            text = re.sub(r"\b" + pattern + r"(?=\s|$|[^\w])(\s*(?:pesos?|piso))?", value + r" pesos", text)
        text = re.sub(r"\s+", " ", text)
        return text

    def _budget(self, text: str):
        rng = re.search(
            rf"(?:between\s+)?{_AMOUNT}\s*(?:-|to|hanggang|and|at)\s*{_AMOUNT}{_NOT_TIME}", text)
        if rng and (re.search(r"₱|php|pesos?|piso|budget|price|presyo|between|range", text)):
            low, high = sorted([float(rng.group(1)), float(rng.group(2))])
            if 20 <= low < high:
                return low, high, f"₱{low:g}–₱{high:g}", False

        limit = re.search(
            r"\b(?:under|below|less than|cheaper than|max(?:imum)?|up to|within|not more than|no more than|"
            r"hanggang|hindi lalagpas(?: sa| ng)?|di lalagpas(?: sa| ng)?|hindi hihigit(?: sa)?|wala pang|"
            r"pasok sa|kasya sa|budget(?: ko| namin| is| of)?(?: ay| lang| ay nasa| nasa)?|around|about|"
            r"mga|nasa|for|sa halagang|worth|only|lang ang|abot ng|sapat na ba ang|kasya ba ang)\s*"
            + _AMOUNT + _NOT_TIME, text)
        if not limit:
            limit = re.search(r"(?:₱|php\s?|\bp)(\d{2,5}(?:\.\d{1,2})?)\b" + _NOT_TIME, text)
        if not limit:
            limit = re.search(r"\b(\d{2,5})\s*(?:pesos?|php|piso)\b", text)
        if not limit:
            limit = re.search(r"\b(\d{2,5})\s*(?:lang|lng|only|max|budget)\b" + _NOT_TIME, text)
        if limit:
            value = float(limit.group(1))
            if value >= 20:
                return None, value, f"up to ₱{value:g}", False

        # An explicit peso sign makes any amount a price, even "below ₱1"; without one,
        # small numbers are more likely counts or times ("for 2", "until 9").
        tiny = re.search(r"(?:₱|php\s?)(\d{1,2}(?:\.\d{1,2})?)\b" + _NOT_TIME, text)
        if tiny and float(tiny.group(1)) > 0:
            value = float(tiny.group(1))
            return None, value, f"up to ₱{value:g}", False

        if re.search(r"(?<![\w-])" + CHEAP_WORDS + r"(?![\w-])", text):
            return None, CHEAP_LIMIT, f"up to ₱{CHEAP_LIMIT:g}", True
        return None, None, None, False

    def extract(self, message: str) -> Entities:
        text = self._normalize(message)
        ent = Entities()

        town = self._towns.search(text)
        ent.municipality = town.group(1) if town else None
        outside = self._outside.search(text)
        ent.outside_area = outside.group(1).title() if outside else None
        ent.near_me = bool(re.search(r"\b(near me|nearby|around here|close to me|malapit sa akin|malapit dito|"
                                     r"malapit lang|dito lang|pinakamalapit|nearest)\b", text))
        ent.open_now = bool(re.search(r"\b(open now|open today|still open|bukas pa|open right now|open pa|"
                                      r"bukas ngayon|bukas na ba)\b", text))

        ent.min_price, ent.max_price, ent.budget_label, ent.assumed_budget = self._budget(text)

        # Dietary first, so "no pork" / "walang baboy" does not also count as a pork craving.
        scrubbed = text
        for name, regex in self._dietary.items():
            hit = regex.search(scrubbed)
            if hit:
                if name in SUPPORTED_DIETARY:
                    ent.dietary.append(name)
                else:
                    ent.unsupported_dietary.append(name)
                if name in ("no_pork", "vegetarian", "allergy", "not_spicy"):
                    scrubbed = regex.sub(" ", scrubbed)
        if "not_spicy" in ent.unsupported_dietary and "spicy" in ent.dietary:
            ent.dietary.remove("spicy")

        for slug, regex in self._categories.items():
            if slug == "healthy-food" and "healthy" in ent.dietary:
                continue
            if regex.search(scrubbed):
                ent.food_categories.append(slug)
        ent.dishes = sorted({m.group(1) for m in self._dishes.finditer(scrubbed)})
        for name, regex in self._cuisines.items():
            if regex.search(text):
                ent.cuisines.append(name)
        for name, regex in self._meals.items():
            if regex.search(text):
                ent.meal_time = name
                break

        for name in self.restaurant_names:
            if re.search(r"(?<!\w)" + re.escape(_base_normalize(name)) + r"(?!\w)", text):
                ent.restaurants.append(name)
        return ent


# --------------------------------------------------------------------------------------
# Multi-turn dialogue state
# --------------------------------------------------------------------------------------

# Intents whose message adds or changes a search filter.
REFINEMENT_INTENTS = {
    "location_based_recommendation", "budget_inquiry", "food_category", "cuisine_preference",
    "dietary_preference",
}
SEARCH_INTENTS = REFINEMENT_INTENTS | {"restaurant_search", "food_recommendation"}
# Intents that ask about restaurants already being discussed.
CONTEXTUAL_INTENTS = {
    "restaurant_rating", "comparison", "menu_inquiry", "price_inquiry", "restaurant_location",
    "restaurant_information", "follow_up_question", "clarification",
}
RESET_INTENTS = {"greeting", "goodbye"}
_RESET_PHRASES = re.compile(r"\b(start over|new search|ibang usapan|never mind|nevermind|kalimutan mo na)\b")


class DialogueState:
    """Accumulates search criteria across a conversation.

    Single-valued slots (municipality, budget, meal time) are replaced by newer values,
    so "Sa Roxas naman" after "In Gloria" moves the search. List slots (categories,
    dishes, cuisines, dietary) are replaced when the new turn is a food/cuisine
    refinement ("What about chicken?") and kept otherwise.
    """

    def __init__(self):
        self.reset()

    def reset(self):
        self.slots: dict = {}
        self.active_search = False
        self.last_restaurants: list[str] = []
        self.turns = 0

    def update(self, message: str, intent: str, entities: Entities) -> dict:
        self.turns += 1
        if intent in RESET_INTENTS or _RESET_PHRASES.search(_base_normalize(message)):
            previous = self.active_search
            self.reset()
            self.turns = 1
            return {"action": "reset" if previous else "none", "state": {}}

        new = entities.as_dict()
        # Only search turns change the search filters. Questions about results
        # ("Magkano ang halo-halo nila?") and off-topic messages ("Uulan ba sa Bansud?")
        # must not rewrite them.
        if intent in SEARCH_INTENTS:
            self._merge_filters(new, intent)
        if entities.restaurants:
            self.last_restaurants = list(entities.restaurants)

        if intent in SEARCH_INTENTS:
            action = "refine_search" if (self.active_search and intent in REFINEMENT_INTENTS) else "search"
            self.active_search = True
        elif intent in CONTEXTUAL_INTENTS:
            action = "answer_about_previous_results" if (self.active_search or self.last_restaurants) else "answer"
        else:
            action = "respond"

        state = dict(self.slots)
        if self.last_restaurants:
            state["restaurants_in_focus"] = self.last_restaurants
        return {"action": action, "state": state}

    def _merge_filters(self, new: dict, intent: str):
        for key in ("municipality", "meal_time"):
            if key in new:
                self.slots[key] = new[key]
        if "max_price" in new:
            self.slots["max_price"] = new["max_price"]
            self.slots["budget_label"] = new.get("budget_label")
            self.slots.pop("min_price", None)
            if "min_price" in new:
                self.slots["min_price"] = new["min_price"]
        for key in ("food_categories", "dishes", "cuisines", "dietary", "unsupported_dietary"):
            if key in new:
                if intent in ("food_category", "cuisine_preference") and key in ("food_categories", "dishes", "cuisines"):
                    # "What about chicken?" replaces the food being searched for
                    self.slots[key] = list(new[key])
                else:
                    self.slots[key] = list(dict.fromkeys(self.slots.get(key, []) + new[key]))
        if intent == "food_category" and "food_categories" in new and "dishes" not in new:
            self.slots.pop("dishes", None)
