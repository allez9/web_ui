"""Adaptor pentru backend-ul LLM: Ollama sau llama.cpp. Normalizeaza totul la
stil Ollama: fiecare rand NDJSON e {"message":{"content":"..."}}.

API:
    list_models() -> list[dict]
    chat_stream(model, messages, options) -> async generator cu bucati NDJSON
    chat_once(model, messages, options, timeout) -> str  (raspuns intreg)
"""
from __future__ import annotations
import json
import httpx
from typing import AsyncIterator
from . import config


def _base_url() -> str:
    return config.OLLAMA_URL if config.BACKEND == "ollama" else config.LLAMACPP_URL


async def list_models() -> list[dict]:
    """Lista de modele disponibile. Format: [{'name': 'gemma3:4b', 'size': ...}]."""
    try:
        async with httpx.AsyncClient(timeout=10) as c:
            if config.BACKEND == "ollama":
                r = await c.get(f"{_base_url()}/api/tags")
                return r.json().get("models", [])
            r = await c.get(f"{_base_url()}/v1/models")
            return [{"name": m["id"]} for m in r.json().get("data", [])]
    except Exception:
        return []


async def ping() -> bool:
    try:
        async with httpx.AsyncClient(timeout=3) as c:
            await c.get(_base_url())
        return True
    except Exception:
        return False


async def chat_stream(model: str, messages: list[dict], options: dict | None = None) -> AsyncIterator[bytes]:
    """Streameaza raspunsul model-ului, bucata cu bucata, in format Ollama NDJSON."""
    options = options or {}

    if config.BACKEND == "ollama":
        payload = {
            "model":    model,
            "messages": messages,
            "stream":   True,
            "options":  options,
        }
        async with httpx.AsyncClient(timeout=None) as c:
            async with c.stream("POST", f"{_base_url()}/api/chat", json=payload) as r:
                async for chunk in r.aiter_bytes():
                    yield chunk
        return

    # llama.cpp: SSE -> NDJSON stil Ollama
    payload = {
        "model":       model,
        "messages":    messages,
        "stream":      True,
        "temperature": options.get("temperature", 0.7),
        "max_tokens":  options.get("num_predict", 1024),
    }
    async with httpx.AsyncClient(timeout=None) as c:
        async with c.stream("POST", f"{_base_url()}/v1/chat/completions", json=payload) as r:
            async for line in r.aiter_lines():
                line = line.strip()
                if not line or line == "data: [DONE]" or not line.startswith("data: "):
                    continue
                try:
                    j = json.loads(line[6:])
                except Exception:
                    continue
                delta = j.get("choices", [{}])[0].get("delta", {}).get("content", "")
                if delta:
                    yield (json.dumps({"message": {"content": delta}}, ensure_ascii=False) + "\n").encode()


async def chat_once(model: str, messages: list[dict], options: dict | None = None, timeout: int = 60) -> str:
    """Apel scurt, fara streaming. Pentru interogari generate de model."""
    options = options or {}
    try:
        async with httpx.AsyncClient(timeout=timeout) as c:
            if config.BACKEND == "ollama":
                r = await c.post(f"{_base_url()}/api/chat", json={
                    "model": model, "messages": messages, "stream": False,
                    "options": options,
                })
                return r.json().get("message", {}).get("content", "")
            r = await c.post(f"{_base_url()}/v1/chat/completions", json={
                "model": model, "messages": messages, "stream": False,
                "temperature": options.get("temperature", 0),
                "max_tokens":  options.get("num_predict", 40),
            })
            return r.json().get("choices", [{}])[0].get("message", {}).get("content", "")
    except Exception:
        return ""
