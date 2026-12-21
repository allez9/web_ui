"""File manager pentru DOCS_DIR: list, upload, rename, delete."""
from __future__ import annotations
import re
from pathlib import Path
import httpx
from bs4 import BeautifulSoup
from urllib.parse import urlparse
from . import config


ALLOWED_EXT = {".txt", ".md", ".pdf"}


async def fetch_url(url: str) -> dict:
    """Descarca o pagina web, extrage textul, o salveaza ca .txt in DOCS_DIR."""
    if not url.startswith(("http://", "https://")):
        url = "http://" + url
    try:
        async with httpx.AsyncClient(timeout=20, follow_redirects=True,
                                     headers={"User-Agent": "Mozilla/5.0 (compatible; Asistent-RAG/1.0)"}) as c:
            r = await c.get(url)
            if r.status_code != 200:
                return {"ok": False, "error": f"HTTP {r.status_code}"}
            html = r.text
    except Exception as e:
        return {"ok": False, "error": f"Nu pot descarca: {e}"}

    try:
        soup = BeautifulSoup(html, "html.parser")
    except Exception as e:
        return {"ok": False, "error": f"HTML invalid: {e}"}

    for t in soup(["script", "style", "nav", "footer", "head", "noscript", "svg", "iframe"]):
        t.decompose()
    title = (soup.title.string.strip() if soup.title and soup.title.string else "") or urlparse(url).netloc
    text = soup.get_text("\n", strip=True)
    if len(text) < 80:
        return {"ok": False, "error": "Pagina nu are text util"}

    # Nume de fisier din host + cale
    parsed = urlparse(url)
    base = (parsed.netloc + parsed.path).strip("/") or "pagina"
    safe = _safe_name(base)[:80] or "pagina"
    if not safe.endswith(".txt"):
        safe += ".txt"

    dest = config.DOCS_DIR / safe
    full = f"# {title}\nSursa: {url}\n\n{text}"
    dest.write_text(full, encoding="utf-8")
    return {"ok": True, "name": safe, "title": title, "size": dest.stat().st_size}


def _safe_name(name: str) -> str:
    """Scoate caractere periculoase si pastreaza doar un nume de fisier."""
    name = Path(name).name  # fara path traversal
    name = re.sub(r"[^\w.\- ]", "_", name)
    name = re.sub(r"_+", "_", name).strip("._ ")
    return name or "fisier"


def list_files() -> list[dict]:
    out = []
    for f in sorted(config.DOCS_DIR.iterdir()):
        if not f.is_file():
            continue
        st = f.stat()
        out.append({
            "name":    f.name,
            "size":    st.st_size,
            "mtime":   int(st.st_mtime * 1000),
            "ext":     f.suffix.lower(),
        })
    return out


def save_text(name: str, content: str, overwrite: bool = True) -> dict:
    safe = _safe_name(name)
    if "." not in safe:
        safe += ".txt"
    if Path(safe).suffix.lower() not in ALLOWED_EXT:
        return {"ok": False, "error": f"Extensie nepermisa. Permise: {', '.join(sorted(ALLOWED_EXT))}"}
    dest = config.DOCS_DIR / safe
    if dest.exists() and not overwrite:
        return {"ok": False, "error": f"{safe} exista deja"}
    dest.write_text(content, encoding="utf-8")
    return {"ok": True, "name": safe, "size": dest.stat().st_size}


def save_upload(name: str, data: bytes) -> dict:
    safe = _safe_name(name)
    if Path(safe).suffix.lower() not in ALLOWED_EXT:
        return {"ok": False, "error": f"Extensie nepermisa. Permise: {', '.join(sorted(ALLOWED_EXT))}"}
    dest = config.DOCS_DIR / safe
    dest.write_bytes(data)
    return {"ok": True, "name": safe, "size": len(data)}


def delete_file(name: str) -> bool:
    safe = _safe_name(name)
    p = config.DOCS_DIR / safe
    if p.exists() and p.is_file():
        p.unlink()
        return True
    return False


def rename_file(old: str, new: str) -> dict:
    o = config.DOCS_DIR / _safe_name(old)
    n = config.DOCS_DIR / _safe_name(new)
    if not o.exists():
        return {"ok": False, "error": "nu exista"}
    if n.exists():
        return {"ok": False, "error": "destinatia exista deja"}
    o.rename(n)
    return {"ok": True, "name": n.name}


def read_text(name: str) -> str | None:
    p = config.DOCS_DIR / _safe_name(name)
    if not p.exists() or p.suffix.lower() not in (".txt", ".md"):
        return None
    try:
        return p.read_text(encoding="utf-8")
    except Exception:
        return None
