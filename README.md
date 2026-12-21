# Asistent AI — Python

Chat local cu LLM (Ollama / llama.cpp) + cautare web + RAG, pentru Raspberry Pi 5.

Ramura `main` = varianta Python (FastAPI). Varianta veche PHP e pastrata pe ramura `php-v1`.

## Structura

```
app/
  config.py        # cai, porturi, modele
  main.py          # FastAPI, rute
  chat.py          # stream raspuns + trigger [[CAUTA]] + salvare pe server
  chats.py         # persistenta conversatii
  backend_llm.py   # Ollama / llama.cpp
  search.py        # DuckDuckGo via Firefox + Wikidata
  rag.py           # ChromaDB + indexare
  files.py         # manager pentru docs/
  gecko_search/    # (opt) config vechi geckodriver
static/
  index.html       # interfata
systemd/
  asistent.service # serviciu systemd
```

## Cai pe disc

- `/mnt/rec/asistent/docs/` — fisiere RAG (txt, md, pdf)
- `/mnt/rec/asistent/chroma_db/` — baza RAG indexata
- `/mnt/rec/asistent/chats_history_db/` — conversatiile

## Instalare pe Pi

```bash
cd /var/www/html/web-ui
git fetch origin
git checkout main   # dupa ce python e mutat in main

# mediu virtual Python
python3 -m venv .venv
.venv/bin/pip install -r requirements.txt

# foldere
sudo mkdir -p /mnt/rec/asistent/{docs,chroma_db,chats_history_db}

# daca ai date vechi
sudo mv /root/Desktop/asistent/docs/*       /mnt/rec/asistent/docs/       2>/dev/null
sudo mv /root/Desktop/asistent/chroma_db/*  /mnt/rec/asistent/chroma_db/  2>/dev/null
sudo mv /var/www/html/web-ui/db/*.json      /mnt/rec/asistent/chats_history_db/ 2>/dev/null

# serviciu systemd
sudo cp systemd/asistent.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now asistent

# Apache: proxy la portul 8000 (daca ii lasi pe Apache sa serveasca pe 81)
sudo a2enmod proxy proxy_http
echo 'ProxyPass /web-ui/ http://127.0.0.1:8000/' | sudo tee /etc/apache2/conf-available/asistent.conf
echo 'ProxyPassReverse /web-ui/ http://127.0.0.1:8000/' | sudo tee -a /etc/apache2/conf-available/asistent.conf
sudo a2enconf asistent && sudo systemctl reload apache2
```

Sau direct la http://pi:8000 fara Apache.

## Configurare

Prin variabile de mediu (in `asistent.service` sau shell):

- `ASISTENT_BASE` — radacina pentru docs/chroma_db/chats (default `/mnt/rec/asistent`)
- `ASISTENT_BACKEND` — `ollama` (default) sau `llamacpp`
- `OLLAMA_URL` / `LLAMACPP_URL` — adresele backend-urilor
- `EMBED_MODEL` — model embeddings (default `nomic-embed-text`)
- `GECKODRIVER_URL` — default `http://127.0.0.1:4444`
- `PORT` — default 8000
