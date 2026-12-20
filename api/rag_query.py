#!/usr/bin/env python3
"""
Interogheaza ChromaDB si returneaza chunk-uri relevante pentru o intrebare.
Folosit de chat.php pentru integrare RAG in web UI.
"""
import sys
import json
import os

CHROMA_DB   = "/root/Desktop/asistent/chroma_db"
EMBED_MODEL = "nomic-embed-text"
OLLAMA_URL  = "http://localhost:11434"

question = sys.argv[1] if len(sys.argv) > 1 else ''
k        = int(sys.argv[2]) if len(sys.argv) > 2 else 3

if not question:
    print(json.dumps({'chunks': [], 'question': ''}))
    sys.exit(0)

# Verifica daca exista baza de date
if not os.path.isdir(CHROMA_DB):
    print(json.dumps({'chunks': [], 'error': 'ChromaDB nu exista. Ruleaza rag_index.py intai.', 'question': question}))
    sys.exit(0)

try:
    from langchain_ollama import OllamaEmbeddings
    from langchain_chroma import Chroma

    embeddings = OllamaEmbeddings(model=EMBED_MODEL, base_url=OLLAMA_URL)
    db = Chroma(persist_directory=CHROMA_DB, embedding_function=embeddings)

    # Verifica daca exista documente
    count = db._collection.count()
    if count == 0:
        print(json.dumps({'chunks': [], 'question': question, 'total_docs': 0}))
        sys.exit(0)

    docs = db.similarity_search(question, k=k)
    chunks = []
    for d in docs:
        chunks.append({
            'content': d.page_content,
            'source': os.path.basename(d.metadata.get('source', 'necunoscut'))
        })

    print(json.dumps({'chunks': chunks, 'question': question, 'total_docs': count}, ensure_ascii=False))

except Exception as e:
    print(json.dumps({'chunks': [], 'error': str(e), 'question': question}))
