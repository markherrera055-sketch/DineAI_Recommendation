"""
End-to-end check of the DineAI chatbot: React's API path -> Laravel -> trained intent model -> MySQL.

    venv\\Scripts\\python tests\\e2e_chatbot.py --base http://127.0.0.1:8001 --db dineai_e2e

Run it against a throwaway copy of the database (it creates a restaurant and menu
items through the admin API). Every reply is checked against direct MySQL queries,
and the transcript is written to reports/e2e_chatbot_results.md.

    --phase main      the 13 conversation tests, dynamic-records test and latency
    --phase offline   test 14, with the model unavailable: restart Laravel with DINEAI_MODEL_PATH
                      pointing to an empty folder (or, with DINEAI_AI_DRIVER=service, stop the
                      Python service). The chatbot must refuse with HTTP 503, not guess.
"""

from __future__ import annotations

import argparse
import json
import statistics
import subprocess
import sys
import time
import urllib.parse
import uuid
from pathlib import Path

import httpx

MYSQL = r"C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin\mysql.exe"
ORIGIN = "http://localhost:5174"
PASSWORD = "Tamaraw#Trail2026"
RUN = uuid.uuid4().hex[:8]
REPORT = Path(__file__).resolve().parent.parent / "reports" / "e2e_chatbot_results.md"


def sql(db: str, query: str) -> list[dict]:
    out = subprocess.run([MYSQL, "-uroot", db, "--batch", "-e", query], capture_output=True, text=True, encoding="utf-8")
    if out.returncode != 0:
        raise RuntimeError(out.stderr)
    lines = [line.split("\t") for line in out.stdout.strip().splitlines()]
    return [dict(zip(lines[0], row)) for row in lines[1:]] if lines else []


LISTED = """r.status='active' and r.deleted_at is null and r.municipality in
 ('bansud','bongabong','bulalacao','gloria','mansalay','pinamalayan','roxas')
 and (r.owner_id is null or exists (select 1 from users u where u.id=r.owner_id and u.status='approved'))"""


class Client:
    def __init__(self, base: str, email: str):
        self.http = httpx.Client(base_url=base, headers={"Origin": ORIGIN, "Referer": ORIGIN + "/", "Accept": "application/json"}, timeout=30)
        self.http.get("/sanctum/csrf-cookie").raise_for_status()
        r = self.http.post("/api/login", json={"email": email, "password": PASSWORD}, headers=self.xsrf())
        r.raise_for_status()

    def xsrf(self) -> dict:
        return {"X-XSRF-TOKEN": urllib.parse.unquote(self.http.cookies.get("XSRF-TOKEN", ""))}

    def call(self, method: str, path: str, **kwargs):
        return self.http.request(method, path, headers=self.xsrf(), **kwargs)

    def chat(self, message: str, conversation: str):
        conversation = f"{conversation}-{RUN}"  # fresh server-side context on every run
        started = time.perf_counter()
        r = self.call("POST", "/api/customer/chatbot/messages", json={"message": message, "conversation_id": conversation})
        elapsed = (time.perf_counter() - started) * 1000
        return r, elapsed


class Report:
    def __init__(self):
        self.rows: list[dict] = []
        self.lines: list[str] = []

    def turn(self, test: str, message: str, response, elapsed: float, checks: list[tuple[str, bool]], expected_status: int = 200):
        data = response.json().get("data", {}) if response.status_code == 200 else {}
        ok = response.status_code == expected_status and all(passed for _, passed in checks)
        self.rows.append({"test": test, "ok": ok, "ms": round(elapsed), "server_ms": data.get("meta", {}).get("response_ms")})
        recs = [f"{r['restaurant']['name']} ({', '.join(d['name'] + ' ₱' + str(d['price']) for d in r['dishes'])})" for r in data.get("recommendations", [])]
        self.lines += [
            f"### {test} — {'PASS' if ok else 'FAIL'}",
            f"**Customer:** {message}",
            f"**HTTP {response.status_code}**, {elapsed:.0f} ms round trip, intent `{data.get('intent')}`, language {data.get('language')}, analyzer `{data.get('meta', {}).get('analyzer')}`",
            "", "**DineAI:**", "", "```", data.get("reply", response.text[:500]), "```",
        ]
        if recs:
            self.lines.append("Recommendation cards: " + "; ".join(recs))
        if data.get("context", {}).get("summary"):
            self.lines.append(f"Active search: {data['context']['summary']}")
        self.lines += ["", "Checks:"] + [f"- [{'x' if passed else ' '}] {label}" for label, passed in checks] + [""]
        print(f"{'PASS' if ok else 'FAIL'}  {test:42s} {elapsed:6.0f} ms  {data.get('intent')}")
        return data


def names(data) -> set[str]:
    return {r["restaurant"]["name"] for r in data.get("recommendations", [])}


def dishes(data) -> list[tuple[str, float]]:
    return [(d["name"], float(d["price"])) for r in data.get("recommendations", []) for d in r["dishes"]]


def main_phase(base: str, db: str, report: Report):
    customer = Client(base, "e2e.customer@dineai.test")
    gloria = {row["name"] for row in sql(db, f"select r.name from restaurants r where {LISTED} and r.municipality='gloria' and exists (select 1 from menu_items m where m.restaurant_id=r.id and m.is_available=1 and m.deleted_at is null)")}
    chicken_gloria = sql(db, f"""select r.name restaurant, m.name dish, m.price from menu_items m join restaurants r on r.id=m.restaurant_id
        join food_categories c on c.id=m.food_category_id where {LISTED} and r.municipality='gloria' and c.slug='chicken'
        and m.is_available=1 and m.deleted_at is null""")
    chicken_all_150 = sql(db, f"""select r.name restaurant, m.name dish, m.price from menu_items m join restaurants r on r.id=m.restaurant_id
        join food_categories c on c.id=m.food_category_id where {LISTED} and c.slug='chicken' and m.price<=150
        and m.is_available=1 and m.deleted_at is null""")
    report.lines += ["## Database ground truth (dineai_e2e)", "",
                     f"- Listed Gloria restaurants with available dishes: {sorted(gloria)}",
                     f"- Available chicken dishes in Gloria: {[(r['restaurant'], r['dish'], r['price']) for r in chicken_gloria]}",
                     f"- Available chicken dishes ≤ ₱150 anywhere: {[(r['restaurant'], r['dish'], r['price']) for r in chicken_all_150]}", ""]

    conv = "e2e-main"
    r, ms = customer.chat("Hello DineAI!", conv)
    d = report.turn("TEST 1 Greeting", "Hello DineAI!", r, ms, [("intent greeting", r.json()["data"]["intent"] == "greeting"),
                                                              ("no recommendations", r.json()["data"]["recommendations"] == [])])

    r, ms = customer.chat("Recommend restaurants in Gloria.", conv)
    d = r.json()["data"]
    report.turn("TEST 2 Restaurant search", "Recommend restaurants in Gloria.", r, ms,
                [("every card is a real listed Gloria restaurant", names(d) and names(d) <= gloria),
                 ("all Gloria restaurants with dishes shown (≤3)", names(d) == gloria or len(names(d)) == 3)])

    r, ms = customer.chat("I want chicken meals.", conv)
    d = r.json()["data"]
    expected = {(x["dish"], float(x["price"])) for x in chicken_gloria}
    report.turn("TEST 3 Food category", "I want chicken meals.", r, ms,
                [("dishes shown are exactly the chicken dishes in Gloria (context kept)", set(dishes(d)) == expected),
                 ("search still in Gloria", "Gloria" in (d.get("context", {}).get("summary") or ""))])

    r, ms = customer.chat("Below 150 pesos.", conv)
    d = r.json()["data"]
    report.turn("TEST 4 Budget", "Below 150 pesos.", r, ms,
                [("all dishes ≤ ₱150", all(p <= 150 for _, p in dishes(d)) and dishes(d) != []),
                 ("still chicken in Gloria", set(dishes(d)) == {x for x in expected if x[1] <= 150})])

    r, ms = customer.chat("Recommend affordable chicken meals in Gloria.", "e2e-combined")
    d = r.json()["data"]
    report.turn("TEST 5 Combined preferences", "Recommend affordable chicken meals in Gloria.", r, ms,
                [("chicken dishes in Gloria ≤ ₱150 (affordable = ₱150)", set(dishes(d)) == {x for x in expected if x[1] <= 150}),
                 ("reply explains the ₱150 assumption", "₱150" in d["reply"])])

    r, ms = customer.chat("Saan may masarap na kainan sa Gloria?", "e2e-tagalog")
    d = r.json()["data"]
    report.turn("TEST 6 Tagalog", "Saan may masarap na kainan sa Gloria?", r, ms,
                [("language detected as Tagalog", d["language"] == "Tagalog"),
                 ("reply in Tagalog", any(w in d["reply"] for w in ("Ito ang", "Heto", "Gusto mo bang"))),
                 ("real Gloria restaurants", names(d) and names(d) <= gloria)])

    r, ms = customer.chat("May affordable chicken meal ba below 150?", "e2e-taglish")
    d = r.json()["data"]
    expected_all = {(x["dish"], float(x["price"])) for x in chicken_all_150}
    report.turn("TEST 7 Taglish", "May affordable chicken meal ba below 150?", r, ms,
                [("language detected as Taglish", d["language"] == "Taglish"),
                 ("chicken dishes ≤ ₱150 from the database", set(dishes(d)) == expected_all)])

    # Tests 8-10 need several earlier results to refer to; the setup turn lists Gloria restaurants.
    conv = "e2e-followups"
    r, ms = customer.chat("Recommend restaurants in Gloria.", conv)
    shown = [x["restaurant"]["name"] for x in r.json()["data"]["recommendations"]]
    report.turn("Setup for 8-10", "Recommend restaurants in Gloria.", r, ms, [("two or more results to compare", len(shown) >= 2)])
    cheapest = sql(db, f"""select r.name, min(m.price) p from restaurants r join menu_items m on m.restaurant_id=r.id
        where r.name in ({','.join(repr(s) for s in shown)}) and m.is_available=1 and m.deleted_at is null group by r.name order by p limit 1""")

    r, ms = customer.chat("Which one is cheaper?", conv)
    d = r.json()["data"]
    report.turn("TEST 8 Follow-up (cheaper)", "Which one is cheaper?", r, ms,
                [("compares the previous results", d["intent"] == "comparison"),
                 (f"names the cheapest per database: {cheapest[0]['name']}", d["reply"].startswith(cheapest[0]["name"]) if cheapest else False),
                 ("did not add a budget or reset the search", d["context"]["summary"] == "restaurants in Gloria")])

    r, ms = customer.chat("Where is that restaurant?", conv)
    d = r.json()["data"]
    focus = d.get("restaurant") or {}
    row = sql(db, f"select name, address, municipality, contact_number from restaurants where id={int(focus.get('id', 0))}")
    addr = row[0]["address"] if row else None
    report.turn("TEST 9 Restaurant location", "Where is that restaurant?", r, ms,
                [("answers about the restaurant just discussed", focus.get("name") == (cheapest[0]["name"] if cheapest else None)),
                 ("address/municipality match the database", (addr in d["reply"]) if addr not in (None, "NULL") else ("street address" in d["reply"] and "Gloria" in d["reply"]))])

    r, ms = customer.chat("Which has the highest rating?", conv)
    d = r.json()["data"]
    ratings = sql(db, f"""select r.name, round(avg(v.rating),1) a, count(v.id) n from restaurants r left join reviews v on v.restaurant_id=r.id and v.hidden_at is null
        where r.name in ({','.join(repr(s) for s in shown)}) group by r.name order by a desc""")
    best = next((x for x in ratings if x["a"] not in ("NULL", None)), None)
    report.turn("TEST 10 Ratings", "Which has the highest rating?", r, ms,
                [("uses the previous results", d["intent"] == "restaurant_rating"),
                 (f"database ratings: {[(x['name'], x['a'], x['n']) for x in ratings]}",
                  (d["reply"].startswith(best["name"]) and f"{float(best['a']):g}★" in d["reply"]) if best else "not rated" in d["reply"].lower() or "None of those" in d["reply"])])

    r, ms = customer.chat("Recommend restaurants in Calapan.", "e2e-calapan")
    d = r.json()["data"]
    report.turn("TEST 11 Unsupported location", "Recommend restaurants in Calapan.", r, ms,
                [("explains the covered area", "2nd District" in d["reply"] and "Calapan" in d["reply"]),
                 ("no invented results", d["recommendations"] == [])])

    r, ms = customer.chat("What is the difference between ramen and udon?", conv)
    d = r.json()["data"]
    report.turn("TEST 12 General food question", "What is the difference between ramen and udon?", r, ms,
                [("explains both dishes", "Ramen" in d["reply"] and "Udon" in d["reply"]),
                 ("no restaurant cards", d["recommendations"] == []),
                 ("previous search kept", d["context"]["summary"] == "restaurants in Gloria")])

    r, ms = customer.chat("Find a meal below ₱1 in Gloria.", "e2e-one-peso")
    d = r.json()["data"]
    report.turn("TEST 13 No matching results", "Find a meal below ₱1 in Gloria.", r, ms,
                [("says nothing fits ₱1", "Nothing fits up to ₱1" in d["reply"] or "couldn’t find" in d["reply"]),
                 ("any alternatives shown are clearly labelled as over budget", d["recommendations"] == [] or "spend a bit more" in d["reply"])])

    dynamic_phase(base, db, customer, report)
    latency(customer, report)


def dynamic_phase(base: str, db: str, customer: Client, report: Report):
    report.lines += ["## Dynamic restaurant and menu records", ""]
    before = sql(db, f"select (select count(*) from restaurants r where {LISTED}) restaurants, (select count(*) from menu_items m join restaurants r on r.id=m.restaurant_id where {LISTED} and m.is_available=1 and m.deleted_at is null) dishes")[0]
    report.lines.append(f"Before: {before['restaurants']} eligible restaurants, {before['dishes']} available menu items.")
    admin = Client(base, "e2e.admin@dineai.test")
    chicken = sql(db, "select id from food_categories where slug='chicken'")[0]["id"]
    created = admin.call("POST", "/api/admin/restaurants", json={"name": "Kainan ni Aling Petra", "municipality": "gloria", "cuisine": "Filipino",
                                                               "address": "Brgy. Maligaya, Gloria"})
    rid = created.json()["data"]["id"]
    item = admin.call("POST", "/api/admin/menu-items", json={"restaurant_id": rid, "name": "Chicken Sisig Rice", "price": 120, "is_available": True,
                                                           "food_category_id": int(chicken)})
    iid = item.json()["data"]["id"]
    after = sql(db, f"select (select count(*) from restaurants r where {LISTED}) restaurants, (select count(*) from menu_items m join restaurants r on r.id=m.restaurant_id where {LISTED} and m.is_available=1 and m.deleted_at is null) dishes")[0]
    report.lines.append(f"Admin API: POST /api/admin/restaurants → HTTP {created.status_code} (id {rid}); POST /api/admin/menu-items → HTTP {item.status_code} (id {iid}, ₱120, Chicken).")
    report.lines.append(f"After: {after['restaurants']} eligible restaurants, {after['dishes']} available menu items.\n")

    q = "Recommend chicken meals in Gloria below 150 pesos."
    r, ms = customer.chat(q, "e2e-dynamic-1")
    d = r.json()["data"]
    report.turn("DYNAMIC 1 new restaurant appears", q, r, ms, [("Kainan ni Aling Petra with Chicken Sisig Rice ₱120", ("Chicken Sisig Rice", 120.0) in dishes(d))])

    r, ms = customer.chat("What's on the menu at Kainan ni Aling Petra?", "e2e-dynamic-name")
    d = r.json()["data"]
    report.turn("DYNAMIC 2 new name recognised (no retraining)", "What's on the menu at Kainan ni Aling Petra?", r, ms,
                [("menu answer for the new restaurant", "Chicken Sisig Rice — ₱120" in d["reply"])])

    upd = {"restaurant_id": rid, "name": "Chicken Sisig Rice", "price": 180, "is_available": True, "food_category_id": int(chicken)}
    put = admin.call("PUT", f"/api/admin/menu-items/{iid}", json=upd)
    r, ms = customer.chat(q, "e2e-dynamic-2")
    d = r.json()["data"]
    report.turn(f"DYNAMIC 3 price → ₱180 (PUT HTTP {put.status_code})", q, r, ms, [("no longer listed under ₱150", "Kainan ni Aling Petra" not in names(d))])

    put = admin.call("PUT", f"/api/admin/menu-items/{iid}", json={**upd, "price": 120, "is_available": False})
    r, ms = customer.chat(q, "e2e-dynamic-3")
    d = r.json()["data"]
    report.turn(f"DYNAMIC 4 back to ₱120 but unavailable (PUT HTTP {put.status_code})", q, r, ms, [("unavailable dish excluded", "Kainan ni Aling Petra" not in names(d))])


def latency(customer: Client, report: Report):
    # The chatbot is rate limited to 30 messages a minute per customer; wait out the window.
    time.sleep(61)
    samples, server = [], []
    for i in range(15):
        r, ms = customer.chat("Recommend affordable chicken meals in Gloria.", f"e2e-latency-{i}")
        samples.append(ms)
        server.append(r.json()["data"]["meta"]["response_ms"])
    report.lines += ["## Latency (15 identical requests, local machine)", "",
                     f"- Client round trip: median {statistics.median(samples):.0f} ms, min {min(samples):.0f} ms, max {max(samples):.0f} ms",
                     f"- Laravel ChatbotService time (meta.response_ms, includes intent-model inference and DB queries): median {statistics.median(server):.0f} ms", ""]
    print(f"latency median {statistics.median(samples):.0f} ms (server {statistics.median(server):.0f} ms)")


def offline_phase(base: str, report: Report):
    customer = Client(base, "e2e.customer@dineai.test")
    for label, message in (("TEST 14a model unavailable", "Recommend chicken meals in Gloria"), ("TEST 14b still refusing", "Hello DineAI!")):
        r, ms = customer.chat(message, "e2e-offline")
        body = r.json()
        report.turn(label, message, r, ms, [("HTTP 503, no crash", r.status_code == 503),
                                            ("explains the assistant is unavailable", body.get("code") == "assistant_unavailable"),
                                            ("tells the client when to retry", r.headers.get("retry-after") is not None),
                                            ("no rule-based guess", "data" not in body)], expected_status=503)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--base", default="http://127.0.0.1:8001")
    parser.add_argument("--db", default="dineai_e2e")
    parser.add_argument("--phase", choices=["main", "offline"], default="main")
    args = parser.parse_args()
    report = Report()
    if args.phase == "main":
        main_phase(args.base, args.db, report)
        REPORT.write_text("# DineAI chatbot end-to-end results\n\n" + "\n".join(report.lines), encoding="utf-8")
    else:
        offline_phase(args.base, report)
        with REPORT.open("a", encoding="utf-8") as f:
            f.write("\n## Intent model unavailable\n\n" + "\n".join(report.lines))
    failed = [row for row in report.rows if not row["ok"]]
    print(f"\n{len(report.rows) - len(failed)}/{len(report.rows)} passed")
    sys.exit(1 if failed else 0)
