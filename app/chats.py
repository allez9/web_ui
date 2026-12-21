"""Salvare conversatii ca fisiere JSON in CHATS_DIR."""
from __future__ import annotations
import json
import time
import asyncio
import re
from pathlib import Path
from . import config

_LOCKS: dict[str, asyncio.Lock] = {}


def _safe_id(cid: str) -> str:
    return re.sub(r"[^a-zA-Z0-9_-]", "", cid)


def _path(cid: str) -> Path:
    return config.CHATS_DIR / f"{_safe_id(cid)}.json"


def _lock(cid: str) -> asyncio.Lock:
    if cid not in _LOCKS:
        _LOCKS[cid] = asyncio.Lock()
    return _LOCKS[cid]


def list_chats() -> list[dict]:
    """Lista scurta pentru sidebar: id, title, updated."""
    out = []
    for f in config.CHATS_DIR.glob("*.json"):
        try:
            d = json.loads(f.read_text(encoding="utf-8"))
        except Exception:
            continue
        out.append({
            "id":      d.get("id", f.stem),
            "title":   d.get("title", "Conversatie"),
            "created": d.get("created", 0),
            "updated": d.get("updated", int(f.stat().st_mtime * 1000)),
        })
    out.sort(key=lambda x: x["updated"], reverse=True)
    return out


def load_chat(cid: str) -> dict | None:
    p = _path(cid)
    if not p.exists():
        return None
    try:
        return json.loads(p.read_text(encoding="utf-8"))
    except Exception:
        return None


async def save_chat(chat: dict) -> None:
    cid = _safe_id(str(chat.get("id", "")))
    if not cid:
        return
    chat["updated"] = int(time.time() * 1000)
    async with _lock(cid):
        p = _path(cid)
        tmp = p.with_suffix(".tmp")
        tmp.write_text(json.dumps(chat, ensure_ascii=False, indent=2), encoding="utf-8")
        tmp.replace(p)


async def update_chat(cid: str, fn) -> dict | None:
    """Citeste-modifica-scrie cu lock. fn(chat) -> chat. Returneaza chat-ul nou."""
    cid = _safe_id(cid)
    if not cid:
        return None
    async with _lock(cid):
        p = _path(cid)
        if not p.exists():
            return None
        try:
            chat = json.loads(p.read_text(encoding="utf-8"))
        except Exception:
            return None
        chat = fn(chat)
        if chat is None:
            return None
        chat["updated"] = int(time.time() * 1000)
        tmp = p.with_suffix(".tmp")
        tmp.write_text(json.dumps(chat, ensure_ascii=False, indent=2), encoding="utf-8")
        tmp.replace(p)
        return chat


def delete_chat(cid: str) -> bool:
    p = _path(cid)
    if p.exists():
        p.unlink()
        return True
    return False
