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


# ── Apelul de cautare in format JSON (Lumi) ─────────
# Formate JSON pe care modelele le pot scrie cand vor sa caute pe web:
# 1. Format Lumi scurt:   {"web_search": "vremea Avrig"}
# 2. Format OpenAI-style: {"name": "web_search", "arguments": {"query": "vremea Avrig"}}
#    Numele functiei poate fi web_search / web_browse / search / browse.
_TOOL_RE = re.compile(r'\{\s*"web_search"\s*:\s*"((?:[^"\\\n]|\\.){1,200})"\s*\}')
_TOOL_OPENAI_RE = re.compile(
    r'\{\s*"name"\s*:\s*"(?:web_search|web_browse|search|browse)"\s*,\s*'
    r'"arguments"\s*:\s*\{\s*"(?:query|q|search|text)"\s*:\s*'
    r'"((?:[^"\\\n]|\\.){1,200})"\s*\}\s*\}',
    re.DOTALL,
)


def _tool_query(raw: str) -> str:
    try:
        return json.loads('"' + raw + '"').strip()
    except Exception:
        return raw.strip()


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

    # Nu mai injectam nimic predefinit (data/ora, instructiuni de limba, etc.).
    # Modelul vede doar ce trimite utilizatorul + rezultatele de cautare, atunci
    # cand cere [[CAUTA]]. Orice instructiune suplimentara pune utilizatorul in
    # System prompt din UI.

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

    # 1. RAG (daca e aprins)
    if use_rag and question:
        yield ndjson({"status": "rag", "chunks": 0})  # placeholder, update dupa
        chunks = await rag.query(question, k=4)
        if chunks:
            yield ndjson({"status": "rag", "chunks": len(chunks)})
            ctx = ""
            for i, ch in enumerate(chunks):
                src = f" [sursa: {ch['source']}]" if ch.get("source") else ""
                ctx += f"{i+1}. {ch['content']}{src}\n\n"
            _inject(messages, ctx.rstrip())
    else:
        yield ndjson({"status": "direct"})

    # Nu mai cautam proactiv pe baza de cuvinte-cheie. Modelul decide:
    # daca scrie [[CAUTA]] si web e aprins, pornim cautarea.

    # 3. Stream raspuns
    # Trimitem fiecare bucata de text catre user IMEDIAT, fara nicio intarziere
    # (zero latenta suplimentara pentru raspunsuri normale). In paralel, tinem
    # o coada (buffer_text, ultimele ~400 caractere) doar ca sa detectam
    # [[cuvinte cheie]] — oriunde apare in raspuns, chiar si dupa un preambul
    # gen "Caut: [[pisici]]". Daca modelul scrie efectiv bracket-ul, nu conteaza
    # ce halucineaza inainte — odata detectat, oprim generarea curenta (nu mai
    # asteptam sa-si termine povestea) si trecem la cautarea reala.
    buffer_text = []
    trigger_q   = ""
    trigger_fired = False
    trigger_kind  = "brackets"   # "brackets" = [[...]], "tool" = {"web_search": "..."}
    trigger_text  = ""           # textul exact al apelului (pentru formatul "tool")

    async for chunk in backend_llm.chat_stream(model, messages, options):
        if _is_stopped(gen_id):
            break
        if trigger_fired:
            break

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
            lines_to_emit.append(line)  # mereu trimitem catre user, fara conditii

            if content:
                buffer_text.append(content)
                full = "".join(buffer_text)
                if len(full) > 400:
                    full = full[-400:]
                    buffer_text[:] = [full]

                # Format Lumi: {"web_search": "cuvinte cheie"}
                mt = _TOOL_RE.search(full)
                if mt:
                    trigger_fired = True
                    trigger_kind  = "tool"
                    trigger_text  = mt.group(0)
                    trigger_q     = _tool_query(mt.group(1))
                    break

                # Format OpenAI: {"name": "web_search", "arguments": {"query": "..."}}
                mo = _TOOL_OPENAI_RE.search(full)
                if mo:
                    trigger_fired = True
                    trigger_kind  = "tool"
                    trigger_text  = mo.group(0)
                    trigger_q     = _tool_query(mo.group(1))
                    break

                # Trigger-ul e pur si simplu [[cuvinte cheie]] (dublu bracket).
                # Cuvantul "cauta" e optional/strip-uit daca apare, pentru
                # Format curat: [[cuvinte cheie]] la inceputul raspunsului
                m = re.search(r"\[\[\s*([^\]\[\n]{1,80}?)\s*\]\]", full)
                if m:
                    trigger_fired = True
                    trigger_q = (m.group(1) or "").strip()
                    break
                # Daca [[ s-a deschis dar n-a fost inchis dupa 200 caractere, luam ce avem
                m2 = re.search(r"\[\[", full)
                if m2 and len(full) - m2.start() >= 200:
                    m3 = re.search(r"\[\[\s*([^\]\[\n]{1,80})", full)
                    if m3:
                        trigger_q = (m3.group(1) or "").strip()
                        trigger_fired = True
                        break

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

    # 4. [[CAUTA]] — modelul cere cautare
    if trigger_fired and not _is_stopped(gen_id):
        target = (trigger_q or "").strip()

        async def _restream():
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

        if not target:
            # [[CAUTA]] fara niciun cuvant cheie in paranteza — nu cautam nimic
            yield ndjson({"status": "search_empty"})
            async for chunk in _restream():
                yield chunk
        elif use_search:
            yield ndjson({"status": "search_auto", "query": target})
            data = await search.web_search(target, n=search_n, original_question=question)
            results = data["results"]
            captured_query[0] = data["query"]
            if trigger_kind == "tool":
                # Exact ca la antrenarea lui Lumi: modelul isi vede propriul apel,
                # apoi rezultatele vin ca mesaj user intre <tool_response>...</tool_response>.
                # Alternanta user/assistant/user ramane corecta (cerinta Gemma).
                sources, lines = [], []
                for i, r in enumerate(results):
                    lines.append(f"[{i+1}] {r.get('title','')} — {r.get('url','')}\n{r.get('snippet') or ''}")
                    if r.get("url"):
                        sources.append({"title": r.get("title",""), "url": r["url"],
                                        "snippet": (r.get("snippet") or "")[:600]})
                body = "\n".join(lines) if lines else "Niciun rezultat relevant găsit."
                messages.append({"role": "assistant", "content": trigger_text})
                messages.append({"role": "user", "content": "<tool_response>\n" + body + "\n</tool_response>"})
                if sources:
                    captured_sources.extend(sources)
                    yield ndjson({"status": "sources", "list": sources})
            elif results:
                ctx = ""
                sources = []
                for i, r in enumerate(results):
                    ctx += f"{i+1}. {r['title']}\n{r['snippet']}\n"
                    if r.get("url"):
                        ctx += f"{r['url']}\n"
                        sources.append({"title": r.get("title",""), "url": r["url"],
                                        "snippet": (r.get("snippet") or "")[:600]})
                    ctx += "\n"
                _inject(messages, ctx.rstrip())
                captured_sources.extend(sources)
                yield ndjson({"status": "sources", "list": sources})
            # 0 rezultate: nu mai injectam nimic — modelul vede ca nu i-a venit nimic

            # Reface streaming cu rezultatele (sau nota de 0 rezultate)
            async for chunk in _restream():
                yield chunk
        else:
            yield ndjson({"status": "search_off", "query": target})
            msg = "Pentru asta am nevoie de internet, dar căutarea web e oprită.\n\nAprinde butonul **🔍 Web** și întreabă din nou."
            captured_text.append(msg)
            yield ndjson({"message": {"content": msg}})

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
