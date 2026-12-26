"""RAG cu ChromaDB + embeddings prin Ollama. Pastreaza compatibilitatea cu
baza existenta indexata cu nomic-embed-text.
"""
from __future__ import annotations
import asyncio
from pathlib import Path
from . import config

_DB   = None
_LOCK = asyncio.Lock()


def _get_db(force_fresh: bool = False):
    """Returneaza singleton ChromaDB. Daca force_fresh=True sau folderul a fost
    sters sub noi, reinitializeaza conexiunea."""
    global _DB
    chroma_file = config.CHROMA_DIR / "chroma.sqlite3"

    # Detectam situatia "cineva a sters chroma_db": singleton exista dar nu mai
    # are fisier SQLite pe disk. Fortam reinitializare.
    if _DB is not None and not chroma_file.exists():
        _reset_db()

    if force_fresh:
        _reset_db()

    if _DB is None:
        config.CHROMA_DIR.mkdir(parents=True, exist_ok=True)
        from langchain_chroma import Chroma
        from langchain_ollama import OllamaEmbeddings
        emb = OllamaEmbeddings(model=config.EMBED_MODEL, base_url=config.OLLAMA_URL)
        _DB = Chroma(persist_directory=str(config.CHROMA_DIR), embedding_function=emb)
    return _DB


def _reset_db() -> None:
    """Inchide si uita singleton-ul, ca sa fie recreat de la zero."""
    global _DB
    if _DB is not None:
        try:
            # Chroma 0.5+ are reset/persist; ignoram daca nu exista
            if hasattr(_DB, "_client") and hasattr(_DB._client, "reset"):
                try: _DB._client.reset()
                except Exception: pass
        except Exception:
            pass
    _DB = None


async def query(question: str, k: int = 3) -> list[dict]:
    """Returneaza chunk-uri relevante. [] daca baza e goala sau Ollama nu raspunde."""
    async with _LOCK:
        try:
            db = _get_db()
            if db._collection.count() == 0:
                return []
            docs = await asyncio.to_thread(db.similarity_search, question, k)
            return [
                {"content": d.page_content, "source": d.metadata.get("source", "")}
                for d in docs
            ]
        except Exception as e:
            return []


# ── Indexare incrementala a folderului docs/ ────────
async def reindex() -> dict:
    """Re-indexeaza doar fisierele noi/modificate. Returneaza {log, chunks}."""
    async with _LOCK:
        return await asyncio.to_thread(_reindex_sync)


def _reindex_sync() -> dict:
    from langchain_community.document_loaders import TextLoader, PyPDFLoader
    from langchain_text_splitters import RecursiveCharacterTextSplitter
    import hashlib, os, json

    log_lines = []
    def log(s): log_lines.append(s)

    log(f"Folder docs: {config.DOCS_DIR}")
    log(f"Folder DB:   {config.CHROMA_DIR}")

    db = _get_db()
    meta_file = config.CHROMA_DIR / ".index_meta.json"
    try:
        known = json.loads(meta_file.read_text(encoding="utf-8")) if meta_file.exists() else {}
    except Exception:
        known = {}

    # Inconsistenta: meta zice ca am indexat dar baza e goala
    # (ex. dupa `rm -rf chroma_db`). Ignoram meta si reindexam tot.
    try:
        if known and db._collection.count() == 0:
            log("  (meta zice ca sunt fisiere indexate, dar baza e goala — reindex total)")
            known = {}
    except Exception:
        known = {}

    splitter = RecursiveCharacterTextSplitter(chunk_size=800, chunk_overlap=120)
    total_new = 0
    now_known = {}

    for f in sorted(config.DOCS_DIR.iterdir()):
        if not f.is_file():
            continue
        if f.suffix.lower() not in (".txt", ".md", ".pdf"):
            continue
        mtime = f.stat().st_mtime
        key = str(f)
        now_known[key] = mtime
        if known.get(key) == mtime:
            log(f"  = {f.name} (neschimbat)")
            continue
        try:
            if f.suffix.lower() == ".pdf":
                loader = PyPDFLoader(str(f))
            else:
                loader = TextLoader(str(f), encoding="utf-8")
            docs = loader.load()
            for d in docs:
                d.metadata["source"] = f.name
            chunks = splitter.split_documents(docs)
            # sterge chunk-urile vechi pentru acest fisier
            try:
                db._collection.delete(where={"source": f.name})
            except Exception:
                pass
            db.add_documents(chunks)
            total_new += len(chunks)
            log(f"  + {f.name}: {len(chunks)} chunk-uri")
        except Exception as e:
            log(f"  ! {f.name}: {e}")

    # fisiere sterse din docs/: le scot si din baza
    for key in list(known):
        if key not in now_known:
            name = Path(key).name
            try:
                db._collection.delete(where={"source": name})
                log(f"  - {name} (sters)")
            except Exception:
                pass

    meta_file.write_text(json.dumps(now_known, indent=2), encoding="utf-8")
    log(f"TOTAL: {total_new} chunk-uri noi")
    return {"log": "\n".join(log_lines), "chunks": total_new}
