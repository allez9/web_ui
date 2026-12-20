#!/usr/bin/env python3
"""
Descarca o pagina web (sau URL local) si salveaza continutul ca .txt in docs/.
Folosit de rag_add.php.

Utilizare: python3 rag_fetch_url.py <url> <docs_folder>
Raspuns: JSON { ok, file, title } sau { ok:false, error }
"""
import sys
import json
import os
import re
from urllib.request import urlopen, Request
from urllib.parse import urlparse
from html.parser import HTMLParser

url         = sys.argv[1] if len(sys.argv) > 1 else ''
docs_folder = sys.argv[2] if len(sys.argv) > 2 else '/root/Desktop/asistent/docs'

class HTMLTextExtractor(HTMLParser):
    SKIP_TAGS = {'script','style','nav','footer','head','noscript','svg','iframe'}

    def __init__(self):
        super().__init__()
        self.parts  = []
        self._depth = 0   # adancime tag-uri de sarit

    def handle_starttag(self, tag, attrs):
        if tag.lower() in self.SKIP_TAGS:
            self._depth += 1

    def handle_endtag(self, tag):
        if tag.lower() in self.SKIP_TAGS and self._depth > 0:
            self._depth -= 1
        if tag.lower() in {'p','div','h1','h2','h3','h4','li','br','tr','section','article'}:
            self.parts.append('\n')

    def handle_data(self, data):
        if self._depth == 0:
            self.parts.append(data)

    def get_text(self):
        raw = ''.join(self.parts)
        # normalizeaza spatii si linii goale
        lines = [l.strip() for l in raw.splitlines()]
        lines = [l for l in lines if l]
        return '\n'.join(lines)


def safe_filename(url_str: str) -> str:
    parsed = urlparse(url_str)
    name   = (parsed.netloc + parsed.path).strip('/')
    name   = re.sub(r'[^a-zA-Z0-9_-]', '_', name)
    name   = re.sub(r'_+', '_', name).strip('_')
    return (name or 'pagina')[:80]


try:
    if not url:
        raise ValueError("URL gol")

    # Adauga schema daca lipseste (pentru adrese locale: 192.168.x.x etc.)
    if not url.startswith(('http://', 'https://')):
        url = 'http://' + url

    req = Request(url, headers={
        'User-Agent': 'Mozilla/5.0 (compatible; RAG-indexer/1.0)'
    })
    with urlopen(req, timeout=20) as resp:
        content_type = resp.headers.get('Content-Type', 'text/html')
        raw_bytes    = resp.read()

    # Detecteaza encoding
    enc = 'utf-8'
    m = re.search(r'charset=["\']?([\w-]+)', content_type, re.I)
    if m:
        enc = m.group(1)
    raw = raw_bytes.decode(enc, errors='replace')

    if 'html' in content_type.lower():
        # Extrage titlul
        tm = re.search(r'<title[^>]*>([^<]+)</title>', raw, re.I)
        page_title = tm.group(1).strip() if tm else safe_filename(url)
        # Extrage textul
        parser = HTMLTextExtractor()
        parser.feed(raw)
        text = parser.get_text()
    else:
        # Text plain / JSON / alt format
        text       = raw
        page_title = safe_filename(url)

    if not text.strip():
        raise ValueError("Pagina nu contine text util")

    fname = os.path.join(docs_folder, safe_filename(url) + '.txt')
    os.makedirs(docs_folder, exist_ok=True)
    with open(fname, 'w', encoding='utf-8') as f:
        f.write(f"Sursa: {url}\n")
        f.write(f"Titlu: {page_title}\n")
        f.write("-" * 60 + "\n\n")
        f.write(text)

    print(json.dumps({'ok': True, 'file': os.path.basename(fname), 'title': page_title}, ensure_ascii=False))

except Exception as e:
    print(json.dumps({'ok': False, 'error': str(e)}))
