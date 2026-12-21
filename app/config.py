"""Configurari centralizate. Modifica aici, nu in cod."""
from pathlib import Path
import os

# ── Cai pe disc ──────────────────────────────────────
BASE_DIR         = Path(os.environ.get("ASISTENT_BASE", "/mnt/rec/asistent"))
DOCS_DIR         = BASE_DIR / "docs"
CHROMA_DIR       = BASE_DIR / "chroma_db"
CHATS_DIR        = BASE_DIR / "chats_history_db"

for d in (DOCS_DIR, CHROMA_DIR, CHATS_DIR):
    d.mkdir(parents=True, exist_ok=True)

# ── Backend LLM ──────────────────────────────────────
# "ollama" sau "llamacpp"
BACKEND          = os.environ.get("ASISTENT_BACKEND", "ollama")
OLLAMA_URL       = os.environ.get("OLLAMA_URL",   "http://127.0.0.1:11434")
LLAMACPP_URL     = os.environ.get("LLAMACPP_URL", "http://127.0.0.1:8081")

# ── Embeddings (prin Ollama) ─────────────────────────
EMBED_MODEL      = os.environ.get("EMBED_MODEL", "nomic-embed-text")

# ── Cautare web prin Firefox + geckodriver ──────────
GECKODRIVER_URL  = os.environ.get("GECKODRIVER_URL", "http://127.0.0.1:4444")

# ── Server ───────────────────────────────────────────
HOST             = os.environ.get("HOST", "0.0.0.0")
PORT             = int(os.environ.get("PORT", "8000"))

# ── Timezone ─────────────────────────────────────────
TIMEZONE         = os.environ.get("TZ", "Europe/Bucharest")

# ── Telegram bot (optional) ─────────────────────────
# Setarile bot-ului vin dintr-un fisier JSON. Daca fisierul nu exista
# sau n-are token, bot-ul nu porneste si web UI merge singur.
TG_CONFIG_FILE   = BASE_DIR / "telegram-bot_data.json"


def load_tg_config() -> dict:
    import json
    if not TG_CONFIG_FILE.exists():
        return {}
    try:
        return json.loads(TG_CONFIG_FILE.read_text(encoding="utf-8"))
    except Exception:
        return {}
