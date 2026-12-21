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
TG_BOT_TOKEN     = os.environ.get("TG_BOT_TOKEN", "")
TG_ALLOWED_USER  = int(os.environ.get("TG_ALLOWED_USER", "0"))  # id numeric Telegram
TG_MODEL         = os.environ.get("TG_MODEL", "")  # gol => primul model disponibil
TG_USE_SEARCH    = os.environ.get("TG_USE_SEARCH", "1") == "1"
TG_USE_RAG       = os.environ.get("TG_USE_RAG", "0") == "1"
TG_SEARCH_N      = int(os.environ.get("TG_SEARCH_N", "4"))
