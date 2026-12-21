"""Bot de Telegram care foloseste aceleasi module ca web UI.
- Raspunde doar la TG_ALLOWED_USER (din env).
- Conversatiile se salveaza in CHATS_DIR, deci apar in web UI.
- Fiecare utilizator Telegram are UN chat continuu; /new porneste altul.
- Imagini: suportate daca modelul e multimodal (gemma3 etc.).
"""
from __future__ import annotations
import asyncio
import json
import base64
import logging
import time
from io import BytesIO
from aiogram import Bot, Dispatcher, F, Router
from aiogram.filters import Command
from aiogram.types import Message
from aiogram.client.default import DefaultBotProperties
from aiogram.enums import ParseMode, ChatAction

from . import chat as chat_mod, chats, config, backend_llm

logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
log = logging.getLogger("tg-bot")

router = Router()


def _allowed(user_id: int) -> bool:
    return config.TG_ALLOWED_USER > 0 and user_id == config.TG_ALLOWED_USER


def _chat_id_for(user_id: int) -> str:
    return f"tg_{user_id}"


async def _pick_model() -> str:
    if config.TG_MODEL:
        return config.TG_MODEL
    models = await backend_llm.list_models()
    if not models:
        return ""
    return models[0].get("name", "")


def _ensure_chat(cid: str, user_id: int) -> dict:
    """Ia conversatia curenta sau o creeaza."""
    c = chats.load_chat(cid)
    if not c:
        c = {
            "id":       cid,
            "title":    f"Telegram {user_id}",
            "messages": [],
            "created":  int(time.time() * 1000),
            "updated":  int(time.time() * 1000),
            "source":   "telegram",
        }
    return c


@router.message(Command("start"))
async def h_start(m: Message):
    if not _allowed(m.from_user.id):
        await m.answer(f"Acces refuzat. ID-ul tau Telegram: {m.from_user.id}")
        log.warning(f"Acces refuzat pentru user_id={m.from_user.id}")
        return
    model = await _pick_model()
    await m.answer(
        f"Salut! Sunt asistentul tau local pe Pi.\n"
        f"Model: `{model or 'niciunul'}`\n"
        f"Web: {'ON' if config.TG_USE_SEARCH else 'OFF'} · RAG: {'ON' if config.TG_USE_RAG else 'OFF'}\n\n"
        f"Comenzi:\n/new — porneste o conversatie noua\n/status — info"
    )


@router.message(Command("status"))
async def h_status(m: Message):
    if not _allowed(m.from_user.id):
        return
    cid = _chat_id_for(m.from_user.id)
    c = chats.load_chat(cid)
    n = len(c.get("messages", [])) if c else 0
    model = await _pick_model()
    await m.answer(f"Mesaje in conversatia curenta: {n}\nModel: `{model}`")


@router.message(Command("new"))
async def h_new(m: Message):
    if not _allowed(m.from_user.id):
        return
    cid = _chat_id_for(m.from_user.id)
    # pastram conversatia veche, dar sub alt id (cu timestamp)
    old = chats.load_chat(cid)
    if old and old.get("messages"):
        old["id"] = f"{cid}_{int(time.time())}"
        await chats.save_chat(old)
    chats.delete_chat(cid)
    await m.answer("Conversatie noua. Scrie orice.")


@router.message(F.photo | F.text)
async def h_message(m: Message):
    if not _allowed(m.from_user.id):
        await m.answer(f"Acces refuzat. ID-ul tau: {m.from_user.id}")
        return

    user_text = (m.text or m.caption or "").strip()
    images_b64: list[str] = []

    # Descarca imaginile (daca sunt)
    if m.photo:
        try:
            bot: Bot = m.bot
            # cea mai mare rezolutie
            photo = m.photo[-1]
            file = await bot.get_file(photo.file_id)
            buf = BytesIO()
            await bot.download_file(file.file_path, buf)
            images_b64.append(base64.b64encode(buf.getvalue()).decode("ascii"))
        except Exception as e:
            log.exception("download foto esuat")
            await m.answer(f"Nu am putut descarca imaginea: {e}")
            return

    if not user_text and not images_b64:
        return

    cid = _chat_id_for(m.from_user.id)
    c = _ensure_chat(cid, m.from_user.id)

    # Adauga mesajul user si salveaza inainte sa pornim generarea
    user_msg = {"role": "user", "content": user_text or "(doar imagine)"}
    if images_b64:
        user_msg["images"] = images_b64
    c["messages"].append(user_msg)
    if len(c["messages"]) == 1:
        c["title"] = (user_text or "Imagine")[:42]
    await chats.save_chat(c)

    # Construim lista de mesaje pentru model
    msgs = []
    for mm in c["messages"]:
        out = {"role": "assistant" if mm["role"] == "ai" else mm["role"], "content": mm["content"]}
        if mm.get("images"):
            out["images"] = mm["images"]
        msgs.append(out)

    model = await _pick_model()
    if not model:
        await m.answer("Niciun model disponibil in Ollama.")
        return

    gen_id = f"tg_{int(time.time())}_{m.message_id}"

    await m.bot.send_chat_action(m.chat.id, ChatAction.TYPING)

    # Dreneaza generatorul run_chat ca sa luam textul final
    full_text = []
    typing_task = None
    async def keep_typing():
        try:
            while True:
                await m.bot.send_chat_action(m.chat.id, ChatAction.TYPING)
                await asyncio.sleep(4)
        except asyncio.CancelledError:
            pass

    typing_task = asyncio.create_task(keep_typing())
    try:
        async for chunk in chat_mod.run_chat(
            model=model, messages=msgs, options={},
            use_search=config.TG_USE_SEARCH, use_rag=config.TG_USE_RAG,
            search_n=config.TG_SEARCH_N, chat_id=cid, gen_id=gen_id,
        ):
            try:
                for line in chunk.decode("utf-8", errors="replace").splitlines():
                    if not line.strip():
                        continue
                    try:
                        j = json.loads(line)
                    except Exception:
                        continue
                    content = j.get("message", {}).get("content", "")
                    if content:
                        full_text.append(content)
            except Exception:
                pass
    finally:
        typing_task.cancel()

    reply = "".join(full_text).strip() or "(gol)"

    # Telegram limiteaza la 4096 caractere per mesaj — spargem daca e nevoie
    for i in range(0, len(reply), 4000):
        await m.answer(reply[i:i+4000])


async def main():
    if not config.TG_BOT_TOKEN:
        log.error("TG_BOT_TOKEN lipseste din env. Setati-l si reporniti.")
        return
    if config.TG_ALLOWED_USER == 0:
        log.warning("TG_ALLOWED_USER=0: bot-ul va refuza pe TOATA lumea. "
                    "Scrie /start pe Telegram si pune id-ul afisat in TG_ALLOWED_USER.")

    bot = Bot(token=config.TG_BOT_TOKEN,
              default=DefaultBotProperties(parse_mode=None))
    dp = Dispatcher()
    dp.include_router(router)
    log.info("Bot pornit. User permis: %d", config.TG_ALLOWED_USER)
    try:
        await dp.start_polling(bot)
    finally:
        await bot.session.close()


if __name__ == "__main__":
    asyncio.run(main())
