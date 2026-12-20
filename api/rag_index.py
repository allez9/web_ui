#!/usr/bin/env python3
"""
Indexare incrementala a documentelor din folderul docs/.
- Fisierele NOI sunt adaugate
- Fisierele MODIFICATE (mtime schimbat) sunt re-indexate (sterge chunk-uri vechi + adauga noi)
- Fisierele STERSE din docs/ pot fi curatate cu --prune

Utilizare:
  python3 rag_index.py              # indexare incrementala
  python3 rag_index.py --status     # afiseaza ce e indexat
  python3 rag_index.py --rebuild    # sterge tot si re-indexeaza
  python3 rag_index.py --prune      # sterge din DB fisierele care nu mai exista pe disc
"""
import os
import sys

DOCS_FOLDER = "/root/Desktop/asistent/docs"
CHROMA_DB   = "/root/Desktop/asistent/chroma_db"
EMBED_MODEL = "nomic-embed-text"
OLLAMA_URL  = "http://localhost:11434"

from langchain_community.document_loaders import PyPDFLoader, TextLoader
from langchain_text_splitters import RecursiveCharacterTextSplitter
from langchain_ollama import OllamaEmbeddings
from langchain_chroma import Chroma


def get_db():
    embeddings = OllamaEmbeddings(model=EMBED_MODEL, base_url=OLLAMA_URL)
    return Chroma(persist_directory=CHROMA_DB, embedding_function=embeddings)


def get_indexed_state(db):
    """Returneaza {source_path: max_mtime_din_chunks}."""
    try:
        data = db.get()
        state = {}
        for meta in (data.get('metadatas') or []):
            if not meta or 'source' not in meta:
                continue
            src = meta['source']
            mt  = float(meta.get('mtime', 0) or 0)
            if src not in state or mt > state[src]:
                state[src] = mt
        return state
    except Exception as e:
        print(f"  ! Eroare la citirea starii existente: {e}")
        return {}


def delete_source(db, fpath):
    """Sterge toate chunk-urile unui fisier din baza."""
    try:
        db.delete(where={"source": fpath})
        return True
    except Exception as e:
        print(f"  ! Nu am putut sterge chunk-urile vechi pentru {os.path.basename(fpath)}: {e}")
        return False


def load_and_chunk(fpath, splitter):
    """Incarca un fisier, atasaza mtime la metadata, returneaza chunks."""
    if fpath.lower().endswith('.pdf'):
        loader = PyPDFLoader(fpath)
    else:
        loader = TextLoader(fpath, encoding='utf-8')

    docs = loader.load()
    mt   = os.path.getmtime(fpath)
    for d in docs:
        d.metadata['source'] = fpath          # forteaza calea absoluta
        d.metadata['mtime']  = mt
    return splitter.split_documents(docs)


def index_files(rebuild=False, prune=False):
    if rebuild:
        import shutil
        if os.path.isdir(CHROMA_DB):
            shutil.rmtree(CHROMA_DB)
            print("  ✓ Baza de date stearsa.")

    db       = get_db()
    existing = {} if rebuild else get_indexed_state(db)

    print(f"  Folder docs:   {DOCS_FOLDER}")
    print(f"  Folder DB:     {CHROMA_DB}")
    print(f"  Deja in baza:  {len(existing)} fisiere")

    splitter = RecursiveCharacterTextSplitter(
        chunk_size=500,
        chunk_overlap=50,
        separators=["\n\n", "\n", ". ", " ", ""]
    )

    if not os.path.isdir(DOCS_FOLDER):
        print(f"  ✗ Folderul {DOCS_FOLDER} nu exista!")
        return

    disk_files = {
        os.path.join(DOCS_FOLDER, f): f
        for f in os.listdir(DOCS_FOLDER)
        if f.lower().endswith(('.txt', '.pdf'))
    }

    if not disk_files and not prune:
        print(f"  Niciun fisier .txt/.pdf in {DOCS_FOLDER}")
        return

    new_docs    = []
    added       = []
    updated     = []
    unchanged   = []
    errors      = []

    for fpath, fname in sorted(disk_files.items(), key=lambda x: x[1]):
        try:
            disk_mt = os.path.getmtime(fpath)

            if fpath in existing:
                # Fisier cunoscut. S-a modificat?
                # Toleranta 1 sec (floating point / FS granularity)
                if disk_mt - existing[fpath] > 1.0:
                    # MODIFICAT → re-index
                    if delete_source(db, fpath):
                        chunks = load_and_chunk(fpath, splitter)
                        if chunks:
                            new_docs.extend(chunks)
                            updated.append(f"{fname} ({len(chunks)} chunks)")
                            print(f"  ↻ {fname} MODIFICAT — re-index {len(chunks)} chunk-uri")
                else:
                    unchanged.append(fname)
                continue

            # Fisier NOU
            chunks = load_and_chunk(fpath, splitter)
            if not chunks:
                print(f"  ⚠ {fname}: fara continut util")
                continue

            new_docs.extend(chunks)
            added.append(f"{fname} ({len(chunks)} chunks)")
            print(f"  + {fname} NOU — {len(chunks)} chunk-uri")

        except Exception as e:
            errors.append(f"{fname}: {e}")
            print(f"  ✗ {fname}: {e}")

    # Prune: sterge din DB fisierele care nu mai exista pe disc
    pruned = []
    if prune:
        for src in existing:
            if src not in disk_files:
                if delete_source(db, src):
                    pruned.append(os.path.basename(src))
                    print(f"  − {os.path.basename(src)} STERS DIN BAZA (nu mai exista pe disc)")

    # Scrie in baza
    if new_docs:
        print(f"\n  → Scriu {len(new_docs)} chunk-uri noi in ChromaDB...")
        db.add_documents(new_docs)

    total = db._collection.count()
    print(f"\n  ✓ Gata! Total in baza: {total} chunk-uri")
    print(f"  Rezumat: {len(added)} fisiere noi, {len(updated)} modificate, {len(unchanged)} neschimbate, {len(pruned)} sterse")

    # IMPORTANT: linia asta e parsata de rag_add.php — nu o schimba
    added_chunks = sum(int(a.split('(')[1].split()[0]) for a in added) + \
                   sum(int(u.split('(')[1].split()[0]) for u in updated)
    print(f"\n  TOTAL: {added_chunks} chunk-uri noi")

    if errors:
        print(f"\n  ! Erori: {'; '.join(errors)}")


def show_status():
    if not os.path.isdir(CHROMA_DB):
        print("  ChromaDB nu exista inca.")
        return
    db      = get_db()
    state   = get_indexed_state(db)
    total   = db._collection.count()
    print(f"  Folder DB:        {CHROMA_DB}")
    print(f"  Chunk-uri totale: {total}")
    print(f"  Fisiere indexate: {len(state)}")
    from datetime import datetime
    for src, mt in sorted(state.items()):
        name     = os.path.basename(src)
        on_disk  = "✓" if os.path.exists(src) else "✗ LIPSA"
        when     = datetime.fromtimestamp(mt).strftime('%Y-%m-%d %H:%M') if mt else '?'
        print(f"    {on_disk}  {name}  [indexat la mtime={when}]")


if __name__ == '__main__':
    args = sys.argv[1:]

    if '--status' in args:
        print("=== Status RAG ===")
        show_status()
    elif '--rebuild' in args:
        print("=== Re-indexare completa ===")
        index_files(rebuild=True)
    elif '--prune' in args:
        print("=== Indexare + prune ===")
        index_files(rebuild=False, prune=True)
    else:
        print("=== Indexare incrementala ===")
        index_files(rebuild=False)
