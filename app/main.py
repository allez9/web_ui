"""FastAPI app. Toate rutele API + servirea fisierelor statice."""
from __future__ import annotations
from pathlib import Path
from fastapi import FastAPI, Request, UploadFile, File, Form, HTTPException
from fastapi.responses import StreamingResponse, JSONResponse, FileResponse
from fastapi.staticfiles import StaticFiles
from contextlib import asynccontextmanager
from . import backend_llm, chat as chat_mod, chats, config, files, rag, search


@asynccontextmanager
async def lifespan(app: FastAPI):
    # Porneste bot-ul Telegram in background daca are token in telegram-bot_data.json
    import asyncio, logging
    log = logging.getLogger("uvicorn.error")
    bot_task = None
    tg_cfg = config.load_tg_config()
    if tg_cfg.get("token"):
        from . import telegram_bot
        log.info("Pornesc bot-ul Telegram (config: %s)", config.TG_CONFIG_FILE)
        bot_task = asyncio.create_task(telegram_bot.main())
    else:
        log.info("Fara token Telegram in %s — bot-ul nu porneste", config.TG_CONFIG_FILE)

    yield

    # La oprire: anulez bot-ul si inchid browserul (cu timeout, ca sa nu blocheze)
    if bot_task:
        bot_task.cancel()
        try:
            await asyncio.wait_for(bot_task, timeout=3)
        except (asyncio.CancelledError, asyncio.TimeoutError, Exception):
            pass
    try:
        await search.close_browser()
    except Exception:
        pass


app = FastAPI(title="Asistent AI", lifespan=lifespan)


# ── Interfata (static) ──────────────────────────────
STATIC_DIR = Path(__file__).resolve().parent.parent / "static"


@app.get("/")
async def root():
    return FileResponse(STATIC_DIR / "index.html")


app.mount("/static", StaticFiles(directory=STATIC_DIR), name="static")


# ── Status ───────────────────────────────────────────
@app.get("/api/status")
async def api_status():
    return {
        "ok":      await backend_llm.ping(),
        "backend": config.BACKEND,
    }


# ── Modele ───────────────────────────────────────────
@app.get("/api/models")
async def api_models():
    return {"models": await backend_llm.list_models()}


# ── Conversatii ──────────────────────────────────────
@app.get("/api/chats")
async def api_chats_list(id: str | None = None):
    if id:
        c = chats.load_chat(id)
        if not c:
            raise HTTPException(404, "not found")
        return c
    return chats.list_chats()


@app.post("/api/chats")
async def api_chats_save(req: Request):
    body = await req.json()
    if not body.get("id"):
        raise HTTPException(400, "id required")
    await chats.save_chat(body)
    return {"ok": True}


@app.delete("/api/chats")
async def api_chats_delete(id: str):
    chats.delete_chat(id)
    return {"ok": True}


# ── Chat streaming ──────────────────────────────────
@app.post("/api/chat")
async def api_chat(req: Request):
    body = await req.json()
    model = body.get("model") or ""
    messages = body.get("messages") or []
    if not model or not messages:
        raise HTTPException(400, "model si messages sunt obligatorii")

    gen = chat_mod.run_chat(
        model=model,
        messages=messages,
        options=body.get("options") or {},
        use_search=bool(body.get("search")),
        use_rag=bool(body.get("rag")),
        search_n=max(1, min(20, int(body.get("search_n", 4)))),
        chat_id=str(body.get("chat_id", "")),
        gen_id=str(body.get("gen_id", "")),
    )
    return StreamingResponse(gen, media_type="application/x-ndjson", headers={
        "Cache-Control": "no-cache",
        "X-Accel-Buffering": "no",
    })


@app.get("/api/chat/stop")
async def api_chat_stop(gen_id: str):
    chat_mod.request_stop(gen_id)
    return {"ok": True}


# ── Files (docs manager) ────────────────────────────
@app.get("/api/files")
async def api_files_list():
    return {"files": files.list_files()}


@app.post("/api/files/upload")
async def api_files_upload(file: UploadFile = File(...)):
    data = await file.read()
    res = files.save_upload(file.filename, data)
    if not res.get("ok"):
        return JSONResponse(res, status_code=400)
    # Re-indexare automata
    idx = await rag.reindex()
    res["chunks"] = idx.get("chunks", 0)
    return res


@app.post("/api/files/url")
async def api_files_url(req: Request):
    """Descarca o pagina web si o adauga la docs/ + reindexeaza."""
    body = await req.json()
    url = (body.get("url") or "").strip()
    if not url:
        return JSONResponse({"ok": False, "error": "URL gol"}, status_code=400)
    res = await files.fetch_url(url)
    if not res.get("ok"):
        return JSONResponse(res, status_code=400)
    idx = await rag.reindex()
    res["chunks"] = idx.get("chunks", 0)
    return res


@app.post("/api/files/text")
async def api_files_text(req: Request):
    body = await req.json()
    res = files.save_text(body.get("name", ""), body.get("content", ""), overwrite=True)
    if not res.get("ok"):
        return JSONResponse(res, status_code=400)
    idx = await rag.reindex()
    res["chunks"] = idx.get("chunks", 0)
    return res


@app.delete("/api/files")
async def api_files_delete(name: str):
    ok = files.delete_file(name)
    if ok:
        await rag.reindex()
    return {"ok": ok}


@app.post("/api/files/rename")
async def api_files_rename(req: Request):
    body = await req.json()
    res = files.rename_file(body.get("old", ""), body.get("new", ""))
    if res.get("ok"):
        await rag.reindex()
    return res


@app.get("/api/files/read")
async def api_files_read(name: str):
    txt = files.read_text(name)
    if txt is None:
        raise HTTPException(404, "not found")
    return {"content": txt}


# ── RAG: reindexare manuala ─────────────────────────
@app.post("/api/rag/reindex")
async def api_rag_reindex():
    return await rag.reindex()
