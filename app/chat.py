"""Logica principala: decide daca sa caute pe web, injecteaza context,
streameaza raspunsul si il salveaza pe server (chiar daca utilizatorul inchide
browserul).
"""
from __future__ import annotations
import asyncio
import json
import re
import time
import unicodedata
from datetime import datetime
from zoneinfo import ZoneInfo
from typing import AsyncIterator
from . import backend_llm, chats, config, rag, search

# ── Flag-uri de stop (buton Stop din interfata) ─────
_STOP_FLAGS: dict[str, bool] = {}


def request_stop(gen_id: str) -> None:
    _STOP_FLAGS[gen_id] = True


def _is_stopped(gen_id: str) -> bool:
    return _STOP_FLAGS.get(gen_id, False)


def _clear_stop(gen_id: str) -> None:
    _STOP_FLAGS.pop(gen_id, None)


# ── Utilitare ────────────────────────────────────────
def _strip_diacritics(s: str) -> str:
    return "".join(c for c in unicodedata.normalize("NFKD", s) if not unicodedata.combining(c))


def _is_social(text: str) -> bool:
    t = _strip_diacritics(text.lower())
    if len(t) >= 45:
        return False
    for pat in (
        r"^\s*(salut|buna|bun[ae]\s+(ziua|seara|dimineata)|hey|hei|noroc|servus|ciao)\b",
        r"\bce\s+(mai\s+)?faci\b",
        r"\bcum\s+(esti|te\s+simti|merge|o\s+duci|stai)\b",
        r"\b(multumesc|mersi|merci|pardon|scuze)\b",
        r"\bcine\s+(esti|te-?a\s+facut)\b",
        r"\bce\s+(esti|poti\s+sa\s+faci|stii\s+sa\s+faci)\b",
    ):
        if re.search(pat, t):
            return True
    return False


def _needs_search(text: str) -> bool:
    t = _strip_diacritics(text.lower())
    if re.match(r"^\s*(web:|cauta\b|search\b|google\b)", t):
        return True
    if re.search(r"\b(scrie|traduce|corecteaza|rezuma|calculeaza|poezie|poveste|email|genereaza)\b", t):
        return False
    if _is_social(text):
        return False
    if re.search(r"\bce\s+(parere|crezi|zici|spui)\b|\bcum\s+ti\s+se\s+pare\b", t):
        return False
    # data/ora: le stie modelul din context
    if re.search(r"\b(ce|in\s+ce)\s+(zi|data|an|luna|ora)\b|\bcat\s+e\s+ceasul\b|\bce\s+data\s+e\b|\bwhat\s+(day|date|time)\b", t):
        return False

    triggers = [
        "azi","astazi","acum","maine","ieri","recent","ultim","actual","curent","in prezent",
        "today","now","latest","current","2025","2026","2027",
        "vreme","meteo","temperatur","ploua","ninge","prognoz","weather",
        "pret","cost","curs","euro","dolar","bitcoin","bursa","benzina","motorina",
        "stiri","stire","news","eveniment","alegeri","presedinte","premier","guvern","razboi",
        "scor","meci","rezultat","clasament","campionat",
        "cine este","cine e ","ce s-a intamplat","cand apare","cand iese","lansare","program","orar",
        "unde gasesc","deschis","adresa","telefon",
        "instaleaza","instalare","install","download","descarca","configurare","config",
        "cum se foloseste","cum functioneaza","cum instalez","cum rulez",
        "comanda","terminal","linux","package","pachet","versiune","version","release",
        "github","gitlab","repo","npm","pip","apt","docker",
        "error","eroare","failed","nu merge","nu functioneaza","problema cu",
        "tutorial","ghid","documentatie","docs",
    ]
    for k in triggers:
        if k in t:
            return True
    if re.search(r"\b[a-z][a-z0-9]*[-_][a-z0-9][-a-z0-9]*\b", t):
        return True
    if re.search(r"\b(ce|cum)\s+(e|este|face|inseamna|reprezinta|functioneaza)\s+\S", t):
        return True
    if re.match(r"^(ce|cine|cum|cand|unde|de ce|pentru ce|care)\b.{3,60}\??\s*$", t):
        return True
    return False


# ── Interogare generata de model ────────────────────
async def _model_query(model: str, messages: list[dict], question: str, options: dict) -> str:
    hist = [m for m in messages if m.get("role") in ("user", "assistant")]
    if hist and hist[-1].get("role") == "user":
        hist = hist[:-1]
    hist = hist[-4:]
    conv = ""
    for m in hist:
        who = "Utilizator" if m["role"] == "user" else "Asistent"
        txt = re.sub(r"\s+", " ", str(m.get("content", "")))[:300]
        conv += f"{who}: {txt}\n"

    today = datetime.now(ZoneInfo(config.TIMEZONE)).strftime("%d.%m.%Y")
    sys = (
        f"Scrii interogari pentru un motor de cautare web. Data de azi: {today}.\n"
        "Raspunde DOAR cu interogarea, pe un singur rand: 2-8 cuvinte cheie, fara ghilimele, "
        "fara explicatii, fara punct la final.\n"
        "- Pastreaza exact numele proprii, cifrele si termenii tehnici.\n"
        "- Scoate cuvintele de conversatie (bro, stii, poti sa-mi spui, te rog).\n"
        "- Daca intrebarea continua conversatia, completeaz-o din context.\n"
        "- LIMBA: scrie interogarea in ENGLEZA, pentru ca acolo sunt cele mai multe informatii.\n"
        "- Scrie in ROMANA doar daca subiectul e despre Romania: politica, stiri locale, "
        "orase si institutii din Romania, preturi sau legi din Romania, vremea in Romania.\n"
        "Exemple:\n"
        "cum functioneaza un motor electric -> how electric motor works\n"
        "efectele cafelei asupra somnului -> caffeine effects on sleep\n"
        "cine e primarul Sibiului -> primar Sibiu 2026"
    )
    prompt = (f"Conversatia de pana acum:\n{conv}\n" if conv else "") + f"Ultima intrebare: {question}\n\nInterogarea de cautare:"

    opts = {**options, "temperature": 0, "num_predict": 40}
    raw = await backend_llm.chat_once(model, [
        {"role": "system", "content": sys},
        {"role": "user",   "content": prompt},
    ], opts, timeout=60)

    q = re.sub(r"<think>.*?</think>", "", raw, flags=re.S)
    q = q.strip().split("\n", 1)[0].strip()
    q = re.sub(r"^\s*(interogare(a)?( de cautare)?|query|cautare)\s*:\s*", "", q, flags=re.I)
    q = re.sub(r"^\[{1,2}\s*cauta\b[\s:,.\-]*|\]{1,2}$", "", q, flags=re.I)
    q = q.strip(" \t\"'`*.„”“")
    if not q or len(q) > 100 or len(q.split()) > 12:
        return ""
    return q


def _inject(messages: list[dict], text: str) -> None:
    """Adauga context (RAG, rezultate web, note interne) direct in continutul
    ultimului mesaj 'user', in loc sa intercaleze un mesaj separat cu rol
    'system' in mijlocul conversatiei.

    Unele sabloane de chat (Gemma 3, si altele stricte) cer alternanta
    user/assistant/user/assistant... si nu au deloc rol 'system' separat;
    cand apar mesaje 'system' suplimentare intercalate, llama-server respinge
    cererea cu "Conversation roles must alternate user/assistant/...". Lipind
    contextul in mesajul user existent, alternanta ramane intacta oricare ar
    fi backend-ul sau sablonul.
    """
    for m in reversed(messages):
        if m.get("role") == "user":
            original = m.get("content", "")
            m["content"] = (text.rstrip() + "\n\n" + original).strip()
            return
    # Nu exista niciun mesaj 'user' (caz neobisnuit) — pastram vechiul
    # comportament ca plasa de siguranta.
    messages.insert(0, {"role": "system", "content": text})


# ── Fluxul principal ─────────────────────────────────
async def run_chat(
    *, model: str, messages: list[dict], options: dict,
    use_search: bool, use_rag: bool, search_n: int,
    chat_id: str, gen_id: str,
) -> AsyncIterator[bytes]:
    """Generator asincron care produce linii NDJSON pentru client."""

    def ndjson(obj) -> bytes:
        return (json.dumps(obj, ensure_ascii=False) + "\n").encode()

    # Marcheaza pending pe server, cu callback de flush pentru salvare
    captured_text = []
    captured_sources = []
    captured_query = [""]   # ultima interogare folosita la cautare
    last_save = [0.0]

    async def save_pending():
        if not chat_id:
            return
        if time.time() - last_save[0] < 2:
            return
        last_save[0] = time.time()
        txt = "".join(captured_text)
        def mut(c):
            if c.get("pending", {}).get("gen_id") == gen_id:
                c["pending"]["text"] = txt
            return c
        await chats.update_chat(chat_id, mut)

    # ── Context mereu primit de model: data si ora ───
    now = datetime.now(ZoneInfo(config.TIMEZONE))
    date_ctx = (f"Data si ora curente (ceasul acestui calculator, {config.TIMEZONE}): "
                f"{now.strftime('%A, %Y-%m-%d, %H:%M')}. Foloseste-le cand te intreaba de data, "
                f"zi sau ora; raspunde in romana.")
    if messages and messages[0].get("role") == "system":
        messages[0]["content"] = (messages[0].get("content", "").rstrip() + "\n\n" + date_ctx)
    else:
        messages = [{"role": "system", "content": date_ctx}] + messages

    # Ultima intrebare (pentru decizii)
    last_user = next((m for m in reversed(messages) if m.get("role") == "user"), None)
    question = (last_user or {}).get("content", "").strip()
    # Daca mesajul are imagini atasate, nu cautam pe web — modelul primeste
    # imaginile si raspunde direct (de obicei descriere/analiza vizuala).
    has_images = bool((last_user or {}).get("images"))
    if has_images:
        use_search = False
        use_rag    = False

    # Initializeaza slotul pending in conversatie
    def init_pending(c):
        c["pending"] = {"gen_id": gen_id, "model": model, "started": int(time.time() * 1000), "text": ""}
        return c
    if chat_id:
        await chats.update_chat(chat_id, init_pending)

    social = question and _is_social(question)

    # 1. RAG
    if use_rag and question:
        yield ndjson({"status": "rag", "chunks": 0})  # placeholder, update dupa
        chunks = await rag.query(question, k=4)
        if chunks:
            yield ndjson({"status": "rag", "chunks": len(chunks)})
            ctx = "Informatii din documentele tale locale:\n\n"
            for i, ch in enumerate(chunks):
                src = f" [sursa: {ch['source']}]" if ch.get("source") else ""
                ctx += f"{i+1}. {ch['content']}{src}\n\n"
            ctx += "Foloseste informatiile daca sunt relevante. Daca nu, ignora-le."
            _inject(messages, ctx)

    # 2. Web search (daca e cazul)
    web_searched = False
    if use_search and question and not social and _needs_search(question):
        yield ndjson({"status": "query_gen"})
        q = await _model_query(model, messages, question, options)
        search_target = q or question
        yield ndjson({"status": "search", "query": search_target, "count": 0})
        data = await search.web_search(search_target, n=search_n, original_question=question)
        results = data["results"]
        captured_query[0] = data["query"]
        yield ndjson({"status": "search", "query": data["query"], "count": len(results)})

        sources = []
        if results:
            today = datetime.now(ZoneInfo(config.TIMEZONE)).strftime("%d.%m.%Y")
            ctx = f'Rezultate web actuale pentru "{data["query"]}" ({today}):\n'
            for i, r in enumerate(results):
                ctx += f"\n{i+1}. {r['title']}\n{r['snippet']}\n"
                if r.get("url"):
                    ctx += f"Sursa: {r['url']}\n"
                    sources.append({
                        "title":   r.get("title", ""),
                        "url":     r["url"],
                        "snippet": (r.get("snippet") or "")[:600],
                    })
            ctx += ("\nSursele pot fi in engleza. Raspunde OBLIGATORIU in romana. "
                    "TRADU informatia, nu o copia. Pastreaza numele proprii, cifrele si datele exact. "
                    "Daca informatiile nu sunt relevante pentru intrebare, ignora-le si spune scurt "
                    "ca nu ai gasit. Nu scrie URL-uri sau liste de surse in raspuns.")
            _inject(messages, ctx)
            captured_sources.extend(sources)
            yield ndjson({"status": "sources", "list": sources})
        else:
            # 0 rezultate: ii spunem modelului, altfel raspunde ca si cum nu s-ar fi cautat
            _inject(messages, "Am cautat pe web dar nu am gasit nimic.")
        web_searched = True
    elif not use_rag:
        yield ndjson({"status": "direct"})

    # 3. Stream raspuns
    buffer_text = []  # text brut acumulat, pentru detectie [[CAUTA]]
    # Bufferam DOAR daca modelul incepe cu '[' — altfel [[CAUTA]] e imposibil
    # si nu mai asteptam degeaba primele caractere.
    buffering   = question and not web_searched
    trigger_q   = ""
    trigger_fired = False
    BUFFER_LIMIT = 60
    first_char_seen = False

    async for chunk in backend_llm.chat_stream(model, messages, options):
        if _is_stopped(gen_id):
            break
        if trigger_fired:
            break

        # Parse fiecare linie NDJSON pentru text si detectie
        text_buf = chunk.decode("utf-8", errors="replace")
        lines_to_emit = []
        for line in text_buf.splitlines(keepends=True):
            if not line.strip():
                continue
            try:
                j = json.loads(line)
            except Exception:
                lines_to_emit.append(line)
                continue
            content = j.get("message", {}).get("content", "")

            if buffering and content:
                buffer_text.append(content)
                full = "".join(buffer_text)
                # Daca primul caracter semnificativ nu e '[', scoatem buffering-ul
                # si eliberam tot ce am acumulat pana acum.
                if not first_char_seen:
                    stripped = full.lstrip()
                    if stripped:
                        first_char_seen = True
                        if not stripped.startswith("["):
                            buffering = False
                            for b in buffer_text:
                                lines_to_emit.append(json.dumps({"message": {"content": b}}, ensure_ascii=False) + "\n")
                            buffer_text.clear()
                            continue
                # Daca primul caracter non-alb NU e '[', atunci [[CAUTA]] e imposibil
                # si putem renunta imediat la buffering (user vede primul token
                # pe loc in loc sa astepte ~7s pana se umple buffer-ul).
                stripped = full.lstrip()
                if stripped and stripped[0] != "[":
                    buffering = False
                    for b in buffer_text:
                        lines_to_emit.append(json.dumps({"message": {"content": b}}, ensure_ascii=False) + "\n")
                    buffer_text.clear()
                else:
                    m = re.search(r"\[{1,2}\s*cauta\b[\s:,.\-]*([^\]\[\n]{0,80}?)\s*\]{1,2}", full, re.I)
                    if m:
                        trigger_fired = True
                        trigger_q = (m.group(1) or "").strip()
                        buffer_text.clear()
                        break
                    m2 = re.search(r"\[{1,2}\s*cauta\b", full, re.I)
                    if m2:
                        if len(full) < 200:
                            continue  # mai asteptam inchiderea
                        m3 = re.search(r"\[{1,2}\s*cauta\b[\s:,.\-]*([^\]\[\n]{0,80})", full, re.I)
                        if m3:
                            trigger_q = (m3.group(1) or "").strip()
                        trigger_fired = True
                        buffer_text.clear()
                        break
                    if len(full) >= BUFFER_LIMIT:
                        buffering = False
                        for b in buffer_text:
                            lines_to_emit.append(json.dumps({"message": {"content": b}}, ensure_ascii=False) + "\n")
                        buffer_text.clear()
            else:
                lines_to_emit.append(line)

        for line in lines_to_emit:
            try:
                j = json.loads(line)
                content = j.get("message", {}).get("content", "")
                if content:
                    captured_text.append(content)
            except Exception:
                pass
            yield line.encode() if isinstance(line, str) else line

        await save_pending()

    # Flush buffer daca nu s-a declansat trigger
    if buffer_text and not trigger_fired:
        text = "".join(buffer_text)
        captured_text.append(text)
        yield ndjson({"message": {"content": text}})

    # 4. [[CAUTA]] — modelul cere cautare dupa primele tokeni
    if trigger_fired and not _is_stopped(gen_id):
        target = trigger_q or question
        if web_searched or social:
            # avem deja rezultate sau e salut: refacem raspunsul fara [[CAUTA]]
            note = ("Rezultatele cautarii sunt deja mai sus. Raspunde ACUM direct la intrebare "
                    "folosindu-le. Nu scrie [[CAUTA]].") if web_searched else (
                "Mesajul utilizatorului este doar conversatie. Raspunde natural si scurt, fara cautare.")
            _inject(messages, note)
        elif use_search:
            yield ndjson({"status": "search_auto", "query": target})
            data = await search.web_search(target, n=search_n, original_question=question)
            results = data["results"]
            captured_query[0] = data["query"]
            if results:
                today = datetime.now(ZoneInfo(config.TIMEZONE)).strftime("%d.%m.%Y")
                ctx = f'Rezultate web actuale pentru "{data["query"]}" ({today}):\n'
                sources = []
                for i, r in enumerate(results):
                    ctx += f"\n{i+1}. {r['title']}\n{r['snippet']}\n"
                    if r.get("url"):
                        ctx += f"Sursa: {r['url']}\n"
                        sources.append({"title": r.get("title",""), "url": r["url"],
                                        "snippet": (r.get("snippet") or "")[:600]})
                ctx += "\nRaspunde in romana, folosind informatiile de mai sus. Nu scrie [[CAUTA]]."
                _inject(messages, ctx)
                captured_sources.extend(sources)
                yield ndjson({"status": "sources", "list": sources})
        else:
            yield ndjson({"status": "search_off", "query": target})
            yield ndjson({"message": {"content":
                "Pentru asta am nevoie de internet, dar căutarea web e oprită.\n\n"
                "Aprinde butonul **🔍 Web** și întreabă din nou."}})

        # Reface streaming
        if use_search or web_searched or social:
            async for chunk in backend_llm.chat_stream(model, messages, options):
                if _is_stopped(gen_id):
                    break
                try:
                    for line in chunk.decode("utf-8", errors="replace").splitlines(keepends=True):
                        if line.strip():
                            try:
                                j = json.loads(line)
                                content = j.get("message", {}).get("content", "")
                                if content:
                                    captured_text.append(content)
                            except Exception:
                                pass
                    yield chunk
                except Exception:
                    yield chunk
                await save_pending()

    # 5. Salvare finala in conversatie
    final_text = "".join(captured_text).strip()
    if not final_text:
        final_text = "(oprit)" if _is_stopped(gen_id) else "⚠ Raspunsul s-a intrerupt."

    if chat_id:
        def finalize(c):
            c.pop("pending", None)
            msg = {"role": "ai", "content": final_text, "model": model,
                   "sources": captured_sources, "gen_id": gen_id}
            if captured_query[0]:
                msg["search_query"] = captured_query[0]
            replaced = False
            for i, m in enumerate(c.get("messages", [])):
                if m.get("gen_id") == gen_id:
                    c["messages"][i] = msg
                    replaced = True
                    break
            if not replaced:
                c.setdefault("messages", []).append(msg)
            return c
        await chats.update_chat(chat_id, finalize)

    _clear_stop(gen_id)
