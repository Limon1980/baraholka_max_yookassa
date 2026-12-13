#!/usr/bin/env python3
"""
Автономный коллектор постов из публичных донорских каналов MAX (PyMax).
Забирает только новые сообщения (новее last_message_id из state.json),
скачивает изображения в media_dir с антибан-паузой и сохраняет JSON-файлы в inbox_dir
для последующей обработки PHP-импортером scripts/import_parsed_ads.php.
"""

import asyncio
import inspect
import json
import logging
import os
import random
import re
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Optional

import aiohttp

BASE_DIR = Path(__file__).resolve().parent
CONFIG_FILE = BASE_DIR / "config.json"

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s [%(levelname)s] %(message)s",
)
logger = logging.getLogger("fetch_channels")


def load_config() -> dict:
    if not CONFIG_FILE.exists():
        logger.error("Файл %s не найден. Скопируйте config.sample.json в config.json.", CONFIG_FILE)
        sys.exit(1)

    with CONFIG_FILE.open("r", encoding="utf-8") as fh:
        return json.load(fh)


def resolve_path(raw_path: str) -> Path:
    path = Path(raw_path)
    return path if path.is_absolute() else (BASE_DIR / path).resolve()


def load_state(state_path: Path) -> dict:
    if not state_path.exists():
        return {"channels": {}}
    try:
        with state_path.open("r", encoding="utf-8") as fh:
            data = json.load(fh)
            if isinstance(data, dict) and isinstance(data.get("channels"), dict):
                return data
    except Exception as exc:
        logger.warning("Не удалось прочитать state.json (%s), создаём новый.", exc)
    return {"channels": {}}


def save_state(state_path: Path, state: dict) -> None:
    state_path.parent.mkdir(parents=True, exist_ok=True)
    tmp_path = state_path.with_suffix(".json.tmp")
    with tmp_path.open("w", encoding="utf-8") as fh:
        json.dump(state, fh, ensure_ascii=False, indent=2)
    os.replace(tmp_path, state_path)


def extract_message_id(msg: Any) -> str:
    for attr in ("id", "message_id", "mid", "cid", "seq", "time"):
        val = getattr(msg, attr, None)
        if val is not None and str(val).strip() != "":
            return str(val).strip()
    if isinstance(msg, dict):
        for key in ("id", "message_id", "mid", "cid", "seq", "time"):
            if msg.get(key) is not None and str(msg.get(key)).strip() != "":
                return str(msg[key]).strip()
    return ""


def _unwrap_forwarded_message(msg: Any) -> Any:
    """Если сообщение пересланное и имеет вложенный link.message — возвращает его при отсутствии своего контента."""
    own_text = getattr(msg, "text", None) or getattr(msg, "caption", None) or ""
    own_att = getattr(msg, "attaches", None) or getattr(msg, "attachments", None) or []
    if (isinstance(own_text, str) and own_text.strip()) or own_att:
        return msg
    link = getattr(msg, "link", None)
    if link is not None:
        inner = getattr(link, "message", None)
        if inner is not None:
            return inner
    if isinstance(msg, dict):
        inner = (msg.get("link") or {}).get("message")
        if inner is not None:
            return inner
    return msg


def extract_message_text(msg: Any) -> str:
    target = _unwrap_forwarded_message(msg)
    for source in (msg, target):
        for attr in ("text", "caption", "body"):
            val = getattr(source, attr, None)
            if isinstance(val, str) and val.strip():
                return val.strip()
        if isinstance(source, dict):
            for key in ("text", "caption", "body"):
                val = source.get(key)
                if isinstance(val, str) and val.strip():
                    return val.strip()
    return ""


def extract_published_at(msg: Any) -> str:
    raw_ts = getattr(msg, "time", None) or getattr(msg, "created_at", None) or getattr(msg, "date", None)
    if isinstance(msg, dict):
        raw_ts = msg.get("time") or msg.get("created_at") or msg.get("date")

    if isinstance(raw_ts, datetime):
        return raw_ts.isoformat()
    if isinstance(raw_ts, (int, float)) and raw_ts > 0:
        # Поддержка миллисекундных timestamp
        ts_sec = raw_ts / 1000.0 if raw_ts > 1e12 else float(raw_ts)
        return datetime.fromtimestamp(ts_sec, tz=timezone.utc).astimezone().isoformat(timespec="seconds")
    if isinstance(raw_ts, str) and raw_ts.strip():
        return raw_ts.strip()
    return datetime.now().isoformat(timespec="seconds")


def extract_photo_urls(msg: Any) -> list[str]:
    urls: list[str] = []
    sources = [msg]
    inner = _unwrap_forwarded_message(msg)
    if inner is not msg:
        sources.append(inner)
    else:
        link = getattr(msg, "link", None)
        link_msg = getattr(link, "message", None) if link is not None else None
        if link_msg is not None:
            sources.append(link_msg)

    attaches: list[Any] = []
    for src in sources:
        src_att = getattr(src, "attaches", None) or getattr(src, "attachments", None) or []
        if isinstance(src, dict):
            src_att = src.get("attaches") or src.get("attachments") or []
        if src_att:
            attaches.extend(src_att)

    for att in attaches:
        raw_type = getattr(att, "type", None) if not isinstance(att, dict) else att.get("type")
        att_type = getattr(raw_type, "value", raw_type)
        type_str = str(att_type).lower() if att_type is not None else ""
        if type_str and "photo" not in type_str and "image" not in type_str:
            continue
        url = None
        if isinstance(att, dict):
            url = att.get("base_url") or att.get("url") or att.get("photo_url") or (att.get("payload") or {}).get("url")
        else:
            url = getattr(att, "base_url", None) or getattr(att, "url", None) or getattr(att, "photo_url", None)
            if not url:
                payload = getattr(att, "payload", None)
                if isinstance(payload, dict):
                    url = payload.get("url")
                elif payload is not None:
                    url = getattr(payload, "url", None)
        if isinstance(url, str) and url.startswith(("http://", "https://")):
            urls.append(url)
    return urls


def _strip_patterns_preview(text: str, strip_patterns: list[str]) -> str:
    cleaned = text
    for pattern in strip_patterns:
        pat = str(pattern or "").strip()
        if pat:
            cleaned = re.sub(re.escape(pat), "", cleaned, flags=re.IGNORECASE)
    return cleaned.strip()


def has_external_links(text: str) -> bool:
    return bool(re.search(r"(https?://|www\.|(?:t\.me|max\.ru|vk\.com|wa\.me|ok\.ru|clck\.ru)/)", text, flags=re.IGNORECASE))


def has_phone_number(text: str) -> bool:
    # Ищем российский номер телефона (10-11 цифр с допустимыми разделителями)
    return bool(re.search(r"(?:\+?7|8)[\s\-()]*\d{3}[\s\-()]*\d{3}[\s\-()]*\d{2}[\s\-()]*\d{2}|\b9\d{9}\b", text))


async def download_media_file(
    session: aiohttp.ClientSession,
    url: str,
    target_path: Path,
) -> Optional[Path]:
    try:
        async with session.get(url, timeout=aiohttp.ClientTimeout(total=30)) as resp:
            if resp.status != 200:
                logger.warning("Ошибка скачивания %s: HTTP %s", url, resp.status)
                return None
            content = await resp.read()
            if not content:
                return None
            target_path.parent.mkdir(parents=True, exist_ok=True)
            target_path.write_bytes(content)
            return target_path
    except Exception as exc:
        logger.warning("Исключение при скачивании медиа %s: %s", url, exc)
        return None


async def fetch_channel_history(client: Any, channel_id: str, limit: int) -> list[Any]:
    """
    Универсальная обёртка получения истории канала из PyMax.
    """
    target_chat_id: Any = channel_id
    if channel_id.lstrip("-").isdigit():
        target_chat_id = int(channel_id)

    for method_name in ("fetch_history", "get_history", "get_messages", "get_chat_history"):
        method = getattr(client, method_name, None)
        if not callable(method):
            continue

        params = inspect.signature(method).parameters
        kwargs: dict[str, Any] = {}
        if "backward" in params:
            kwargs["backward"] = limit
        elif "limit" in params:
            kwargs["limit"] = limit
        elif "count" in params:
            kwargs["count"] = limit

        res = method(target_chat_id, **kwargs)
        if asyncio.iscoroutine(res):
            res = await res
        messages = list(res or [])
        logger.info("Канал %s (%s): получено %d сообщений.", channel_id, method_name, len(messages))
        # Сортируем от старых к новым по времени публикации, если оно доступно
        messages.sort(key=lambda m: getattr(m, "time", None) or getattr(m, "created_at", None) or 0)
        return messages

    raise RuntimeError("В клиенте PyMax не найден метод получения истории канала (fetch_history/get_history).")


def sanitize_filename_part(value: str) -> str:
    return "".join(ch if ch.isalnum() or ch in ("-", "_") else "_" for ch in value).strip("_") or "item"


async def process_channels(config: dict) -> None:
    try:
        import pymax
        from pymax_compat import patch_pymax_validation
    except ImportError as exc:
        logger.error("Не удалось импортировать pymax: %s", exc)
        sys.exit(1)

    patch_pymax_validation()

    client_cls = getattr(pymax, "MaxClient", None) or getattr(pymax, "Client", None)
    if client_cls is None:
        logger.error("В модуле pymax не найден класс MaxClient или Client. Доступно: %s", dir(pymax))
        sys.exit(1)

    session_file = resolve_path(config.get("session_path", "../../cache/pymax_session/userbot.sqlite"))
    state_path = resolve_path(config.get("state_path", "../../cache/pymax_session/state.json"))
    inbox_dir = resolve_path(config.get("inbox_dir", "../../cache/parser_inbox"))
    media_dir = resolve_path(config.get("media_dir", "../../cache/parser_media"))

    inbox_dir.mkdir(parents=True, exist_ok=True)
    media_dir.mkdir(parents=True, exist_ok=True)

    max_posts = max(1, int(config.get("max_posts_per_run", 10)))
    delay_min = float(config.get("delay_min_sec", 2))
    delay_max = max(delay_min, float(config.get("delay_max_sec", 5)))

    channels = [ch for ch in config.get("channels", []) if ch.get("enabled", True)]
    if not channels:
        logger.info("Нет активных каналов в config.json.")
        return

    state = load_state(state_path)
    work_dir = session_file.parent

    client_kwargs: dict[str, Any] = {"work_dir": str(work_dir)}
    phone = str(config.get("phone") or "").strip()
    if phone:
        client_kwargs["phone"] = phone

    client = client_cls(**client_kwargs)
    done_event = asyncio.Event()

    @client.on_start()
    async def on_start(_client=None) -> None:
        logger.info("Подключение к MAX установлено. Начинаем опрос %d каналов.", len(channels))
        try:
            async with aiohttp.ClientSession() as http_session:
                for ch in channels:
                    channel_id = str(ch.get("id") or "").strip()
                    if not channel_id:
                        continue

                    strip_patterns = list(ch.get("strip_patterns") or [])
                    ch_state = state["channels"].get(channel_id, {})
                    last_msg_id = str(ch_state.get("last_message_id") or "").strip()

                    try:
                        messages = await fetch_channel_history(client, channel_id, limit=max_posts)
                    except Exception as exc:
                        logger.exception("Ошибка получения истории канала %s: %s", channel_id, exc)
                        continue

                    # messages уже отсортированы от старых к новым
                    ordered_msgs = list(messages)
                    new_messages: list[Any] = []
                    found_cursor = not bool(last_msg_id)

                    for msg in ordered_msgs:
                        mid = extract_message_id(msg)
                        if not mid:
                            continue
                        if not found_cursor:
                            if mid == last_msg_id:
                                found_cursor = True
                            continue
                        new_messages.append(msg)

                    if not found_cursor and last_msg_id:
                        # Если старый курсор выпал из окна limit, берём текущую выборку, чтобы не застрять
                        new_messages = ordered_msgs

                    if not new_messages:
                        logger.info(
                            "Канал %s: новых сообщений нет (всего в выборке: %d, last_msg_id=%r).",
                            channel_id,
                            len(ordered_msgs),
                            last_msg_id,
                        )
                        if ordered_msgs and not last_msg_id:
                            sample = ordered_msgs[0]
                            logger.info("Пример структуры сообщения: type=%s, repr=%s", type(sample).__name__, repr(sample)[:300])
                        continue

                    safe_channel = sanitize_filename_part(channel_id)
                    processed_count = 0

                    for msg in new_messages[:max_posts]:
                        mid = extract_message_id(msg)
                        text = extract_message_text(msg)
                        photo_urls = extract_photo_urls(msg)
                        cleaned_preview = _strip_patterns_preview(text, strip_patterns)

                        # Берём только посты с фото, телефоном и без ссылок
                        skip_reason = None
                        if not photo_urls:
                            skip_reason = "нет фото"
                        elif not cleaned_preview:
                            skip_reason = "нет текста"
                        elif has_external_links(cleaned_preview):
                            skip_reason = "содержит ссылку"
                        elif not has_phone_number(cleaned_preview):
                            skip_reason = "нет номера телефона"

                        if skip_reason is not None:
                            logger.info("Канал %s: пропуск поста %s (%s).", channel_id, mid, skip_reason)
                            if skip_reason == "нет фото" and processed_count == 0:
                                raw_att = getattr(msg, "attaches", None)
                                raw_link = getattr(msg, "link", None)
                                logger.debug("DEBUG msg %s: attaches=%r, link=%r", mid, raw_att, raw_link)
                            state["channels"][channel_id] = {
                                "last_message_id": mid,
                                "updated_at": datetime.now().isoformat(timespec="seconds"),
                            }
                            save_state(state_path, state)
                            continue

                        downloaded_media: list[str] = []
                        for idx, url in enumerate(photo_urls, start=1):
                            if idx > 1 or processed_count > 0:
                                await asyncio.sleep(random.uniform(delay_min, delay_max))
                            ext = ".jpg"
                            lower_url = url.lower().split("?")[0]
                            for candidate in (".png", ".webp", ".jpeg", ".jpg"):
                                if lower_url.endswith(candidate):
                                    ext = candidate
                                    break
                            media_filename = f"{safe_channel}_{sanitize_filename_part(mid)}_{idx}{ext}"
                            saved_path = await download_media_file(http_session, url, media_dir / media_filename)
                            if saved_path is not None:
                                downloaded_media.append(str(saved_path))

                        payload = {
                            "source_channel": channel_id,
                            "source_message_id": mid,
                            "published_at": extract_published_at(msg),
                            "text": text,
                            "strip_patterns": strip_patterns,
                            "media_files": downloaded_media,
                        }

                        inbox_file = inbox_dir / f"{safe_channel}_{sanitize_filename_part(mid)}.json"
                        tmp_inbox = inbox_file.with_suffix(".json.tmp")
                        with tmp_inbox.open("w", encoding="utf-8") as fh:
                            json.dump(payload, fh, ensure_ascii=False, indent=2)
                        os.replace(tmp_inbox, inbox_file)

                        # Обновляем state.json только после успешной записи JSON
                        state["channels"][channel_id] = {
                            "last_message_id": mid,
                            "updated_at": datetime.now().isoformat(timespec="seconds"),
                        }
                        save_state(state_path, state)
                        processed_count += 1
                        logger.info("Канал %s: сохранён пост %s (%d фото).", channel_id, mid, len(downloaded_media))
        except Exception as exc:
            logger.exception("Неожиданная ошибка при опросе каналов: %s", exc)
        finally:
            stop_method = getattr(client, "stop", None) or getattr(client, "close", None)
            if callable(stop_method):
                try:
                    res = stop_method()
                    if asyncio.iscoroutine(res):
                        await res
                except Exception:
                    pass
            done_event.set()

    client_task = asyncio.create_task(client.start())
    done_task = asyncio.create_task(done_event.wait())
    try:
        done, _ = await asyncio.wait(
            {client_task, done_task},
            timeout=120,
            return_when=asyncio.FIRST_COMPLETED,
        )
        if not done:
            logger.error("Таймаут ожидания завершения опроса каналов (120 сек).")
        elif client_task in done and not client_task.cancelled():
            exc = client_task.exception()
            if exc is not None:
                logger.error("Ошибка клиента PyMax при запуске/работе: %s", exc, exc_info=exc)
                raise exc
    finally:
        if not done_task.done():
            done_task.cancel()
            try:
                await done_task
            except asyncio.CancelledError:
                pass
        if not client_task.done():
            client_task.cancel()
            try:
                await client_task
            except asyncio.CancelledError:
                pass


if __name__ == "__main__":
    cfg = load_config()
    asyncio.run(process_channels(cfg))
