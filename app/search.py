"""Cautare web prin Firefox + geckodriver (DuckDuckGo).
Plus Wikidata pentru functii publice (presedinte, primar, premier).
"""
from __future__ import annotations
import asyncio
import json
import re
import unicodedata
from urllib.parse import quote, urlparse
import httpx
from bs4 import BeautifulSoup
from selenium import webdriver
from selenium.webdriver.firefox.options import Options
from . import config

# ── Firefox partajat ─────────────────────────────────
_DRIVER: webdriver.Remote | None = None
_LOCK   = asyncio.Lock()


async def _driver() -> webdriver.Remote:
    global _DRIVER
    async with _LOCK:
        if _DRIVER is None:
            opts = Options()
            opts.add_argument("--headless")
            _DRIVER = await asyncio.to_thread(
                webdriver.Remote,
                command_executor=config.GECKODRIVER_URL,
                options=opts,
            )
            await asyncio.to_thread(_DRIVER.set_page_load_timeout, 25)
        return _DRIVER


async def close_browser() -> None:
    global _DRIVER
    async with _LOCK:
        if _DRIVER is not None:
            try: await asyncio.to_thread(_DRIVER.quit)
            except Exception: pass
            _DRIVER = None


async def browser_get(url: str) -> str | None:
    try:
        d = await _driver()
        await asyncio.to_thread(d.get, url)
        return await asyncio.to_thread(lambda: d.page_source)
    except Exception:
        return None


# ── Util ──────────────────────────────────────────────
def _strip_diacritics(s: str) -> str:
    return "".join(c for c in unicodedata.normalize("NFKD", s) if not unicodedata.combining(c))


def _is_romanian(q: str) -> bool:
    if re.search(r"[ăâîșşțţĂÂÎȘŞȚŢ]", q):
        return True
    t = " " + q.lower() + " "
    for w in (" si ", " de ", " la ", " din ", " pentru ", " cu ", " pe ", " azi ",
              " acum ", " pret ", " vremea ", " stiri ", " primar ", " presedinte",
              " guvern", " judet", " romania", " bucuresti", " cine ", " cum ",
              " unde ", " care ", " este ", " sunt "):
        if w in t:
            return True
    return False


# ── Fetch pagina (intai cURL, apoi Firefox) ──────────
async def fetch_page(url: str) -> str | None:
    try:
        async with httpx.AsyncClient(timeout=10, follow_redirects=True,
                                     headers={"User-Agent": "Mozilla/5.0 (compatible; Asistent/1.0)"}) as c:
            r = await c.get(url)
            if r.status_code == 200 and len(r.text) > 500:
                return r.text
    except Exception:
        pass
    return await browser_get(url)


def html_to_text(html: str) -> str:
    try:
        soup = BeautifulSoup(html, "html.parser")
    except Exception:
        return ""
    for t in soup(["script", "style", "nav", "footer", "head", "noscript", "svg", "iframe"]):
        t.decompose()
    text = soup.get_text("\n", strip=True)
    text = re.sub(r"\n{2,}", "\n", text)
    return text


# ── DuckDuckGo via Firefox ──────────────────────────
async def ddg_search(query: str, region: str = "ro-ro", limit: int = 5) -> list[dict]:
    url = f"https://html.duckduckgo.com/html/?q={quote(query)}&kl={region}"
    html = await browser_get(url)
    if not html or "anomaly" in html.lower():
        return []
    soup = BeautifulSoup(html, "html.parser")
    out = []
    for result in soup.select("div.result, div.web-result")[:limit * 2]:
        a = result.select_one("a.result__a, h2 a")
        if not a:
            continue
        href = a.get("href", "")
        # DDG wraps URLs in a redirect; extract uddg param if present
        m = re.search(r"uddg=([^&]+)", href)
        if m:
            from urllib.parse import unquote
            href = unquote(m.group(1))
        if not href.startswith("http"):
            continue
        snippet_el = result.select_one(".result__snippet")
        out.append({
            "titlu":   a.get_text(strip=True),
            "url":     href,
            "snippet": snippet_el.get_text(" ", strip=True) if snippet_el else "",
        })
        if len(out) >= limit:
            break
    return out


# ── Wikidata: functii publice ───────────────────────
_FUNCTII = {
    "presedint": "P39",  # positia detinuta
    "primar":    "P6",
    "premier":   "P1308",  # head of government for RO (fallback P6/P39)
    "ministr":   "P39",
}


async def wikidata_current_holder(location: str, prop_hint: str) -> dict | None:
    """Cauta cine detine functia publica <prop_hint> in <location>. Returneaza None la esec."""
    try:
        # cauta entitatea locului
        async with httpx.AsyncClient(timeout=8) as c:
            r = await c.get("https://www.wikidata.org/w/api.php", params={
                "action": "wbsearchentities", "search": location,
                "language": "ro", "format": "json", "limit": 3,
            })
            hits = r.json().get("search", [])
            if not hits:
                return None
            qid = hits[0]["id"]

            # SPARQL: cine e holder-ul curent al P6 (head of govt) pentru acest loc
            query = f"""
            SELECT ?person ?personLabel ?start WHERE {{
              wd:{qid} p:P6 ?statement .
              ?statement ps:P6 ?person .
              OPTIONAL {{ ?statement pq:P580 ?start . }}
              FILTER NOT EXISTS {{ ?statement pq:P582 ?end . }}
              SERVICE wikibase:label {{ bd:serviceParam wikibase:language "ro,en". }}
            }} LIMIT 1
            """
            r = await c.get("https://query.wikidata.org/sparql", params={"query": query, "format": "json"},
                            headers={"Accept": "application/sparql-results+json"})
            data = r.json().get("results", {}).get("bindings", [])
            if not data:
                return None
            row = data[0]
            name = row["personLabel"]["value"]
            start = row.get("start", {}).get("value", "")[:10]
            return {
                "name": name,
                "start": start,
                "url": f"https://www.wikidata.org/wiki/{qid}",
            }
    except Exception:
        return None


# ── Interfata publica ───────────────────────────────
async def web_search(query: str, n: int = 4, original_question: str = "") -> dict:
    """Intoarce {'query': q_used, 'results': [...]} pentru chat.py."""
    original = original_question or query
    region = "ro-ro" if _is_romanian(query) else "wt-wt"

    results = []

    # Wikidata pentru functii publice (dupa intrebarea in romana)
    orig_lower = _strip_diacritics(original.lower())
    for keyword, prop in _FUNCTII.items():
        if keyword in orig_lower:
            # extrage locul: tot ce vine dupa cuvantul-cheie
            m = re.search(rf"{keyword}\w*\s+(?:al|a|din|de\s+la|pentru)?\s*([A-ZĂÂÎȘȚ][\wăâîșț\- ]+)", original)
            if m:
                loc = m.group(1).strip().rstrip("?.!,")
                wd = await wikidata_current_holder(loc, prop)
                if wd:
                    results.append({
                        "title":   f"FAPT STRUCTURAT - {keyword} {loc}",
                        "snippet": f"{wd['name']} - in functie"
                                 + (f" din {wd['start']}" if wd['start'] else "")
                                 + ". Sursa: Wikidata (fapt structurat).",
                        "url":     wd["url"],
                    })
            break

    # DuckDuckGo pentru restul
    if len(results) < n:
        hits = await ddg_search(query, region=region, limit=n + 2)
        # Descarc toate paginile in paralel (cURL e paralel natural, Firefox se serializeaza
        # pe lock-ul lui, dar oricum e mult mai rapid decat sequential)
        htmls = await asyncio.gather(
            *(fetch_page(h["url"]) for h in hits),
            return_exceptions=True
        )
        for h, html in zip(hits, htmls):
            if len(results) >= n:
                break
            snippet = ""
            if isinstance(html, str) and html:
                text = html_to_text(html)
                if len(text) >= 120:
                    snippet = text[:700]
            if not snippet:
                snippet = h.get("snippet", "")
            if snippet.strip():
                results.append({
                    "title":   h["titlu"],
                    "snippet": snippet,
                    "url":     h["url"],
                })

    results = _filter_relevant(results, query)
    return {"query": query, "results": results[:n]}


# ── Filtru relevanta (ca in PHP) ────────────────────
_STOP = {"pentru","despre","care","este","sunt","cum","din","the","and","what","how",
         "with","from","that","this","does","work","works","azi","acum","actual","today",
         "latest","current","2024","2025","2026","2027"}


def _key_words(s: str) -> list[str]:
    s = _strip_diacritics(s.lower())
    words = re.findall(r"[a-z0-9]+", s)
    out = set()
    for w in words:
        if w in _STOP:
            continue
        if len(w) < 4 and not w.isdigit():
            continue
        out.add(w[:4])
    return list(out)


def _filter_relevant(results: list[dict], query: str) -> list[dict]:
    keys = _key_words(query)
    if len(keys) < 2:
        return results
    needed = int(len(keys) * 0.6 + 0.999)  # ceil
    out = []
    for r in results:
        title = r.get("title", "")
        if title.startswith("FAPT STRUCTURAT") or r.get("url", "").startswith("local://"):
            out.append(r)
            continue
        text_keys = set(_key_words(title + " " + r.get("snippet", "")))
        if sum(1 for k in keys if k in text_keys) >= needed:
            out.append(r)
    return out
