#!/usr/bin/env python3
"""
Интерактивный CLI-скрипт первичной авторизации пользовательского аккаунта (SIM-карты) в MAX через PyMax.
Сохраняет файл сессии в директорию, указанную в config.json (session_path).
"""

import asyncio
import json
import sys
from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent
CONFIG_FILE = BASE_DIR / "config.json"


def load_config() -> dict:
    if not CONFIG_FILE.exists():
        print(
            f"[ERROR] Файл конфигурации {CONFIG_FILE} не найден.\n"
            f"Скопируйте config.sample.json в config.json и настройте параметры."
        )
        sys.exit(1)

    with CONFIG_FILE.open("r", encoding="utf-8") as fh:
        return json.load(fh)


def resolve_path(raw_path: str) -> Path:
    path = Path(raw_path)
    return path if path.is_absolute() else (BASE_DIR / path).resolve()


async def run_auth() -> None:
    try:
        import pymax
        from pymax_compat import patch_pymax_validation
    except ImportError as exc:
        print(
            f"[ERROR] Не удалось импортировать pymax ({exc}).\n"
            "Установите зависимости в venv: pip install -r scripts/parser/requirements.txt"
        )
        sys.exit(1)

    patch_pymax_validation()

    client_cls = getattr(pymax, "MaxClient", None) or getattr(pymax, "Client", None)
    if client_cls is None:
        print(f"[ERROR] В модуле pymax не найден класс MaxClient или Client. Доступно: {dir(pymax)}")
        sys.exit(1)

    config = load_config()
    session_file = resolve_path(config.get("session_path", "../../cache/pymax_session/userbot.sqlite"))
    work_dir = session_file.parent
    work_dir.mkdir(parents=True, exist_ok=True)

    phone = str(config.get("phone") or "").strip()
    if not phone:
        phone = input("Введите номер телефона SIM-карты (например, +79990000000) или оставьте пустым для QR: ").strip()

    print(f"[INFO] Директория сессии: {work_dir}")
    print("[INFO] Запуск авторизации PyMax (следуйте инструкциям в терминале для SMS-кода или QR-кода)...")

    client_kwargs = {"work_dir": str(work_dir)}
    if phone:
        client_kwargs["phone"] = phone

    client = client_cls(**client_kwargs)

    @client.on_start()
    async def on_start(_client=None) -> None:
        print("[OK] Авторизация в MAX успешно выполнена! Сессия сохранена.")
        # Останавливаем клиент после успешной авторизации
        stop_method = getattr(client, "stop", None) or getattr(client, "close", None)
        if callable(stop_method):
            res = stop_method()
            if asyncio.iscoroutine(res):
                await res

    try:
        await client.start()
    except KeyboardInterrupt:
        print("\n[INFO] Авторизация прервана пользователем.")
    except Exception as exc:
        print(f"[ERROR] Ошибка авторизации PyMax: {exc}")
        sys.exit(1)


if __name__ == "__main__":
    asyncio.run(run_auth())
