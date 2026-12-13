"""
Совместимость с особенностями Pydantic-схем в maxapi-python (PyMax).
Делает опциональными поля `intent` (кнопки inline-клавиатуры) и `time` (вложения *Attachment),
чтобы старые сообщения ботов и стикеры в чатах аккаунта не ломали валидацию LoginResponse.
"""

import importlib
import pkgutil
from typing import Any, Optional


def _make_field_optional(model_cls: type, field_name: str) -> bool:
    fields = getattr(model_cls, "model_fields", None)
    if not fields or field_name not in fields:
        return False
    field = fields[field_name]
    if field.is_required():
        field.default = None
        field.annotation = Optional[Any]
        return True
    return False


def patch_pymax_validation() -> None:
    try:
        import pymax
        from pydantic import BaseModel
    except ImportError:
        return

    # Подгружаем все подмодули pymax, где могут быть Pydantic-модели
    if hasattr(pymax, "__path__"):
        for _, mod_name, _ in pkgutil.walk_packages(pymax.__path__, prefix="pymax."):
            try:
                importlib.import_module(mod_name)
            except Exception:
                continue

    # Собираем все классы BaseModel из пространства pymax
    models: list[type[BaseModel]] = []
    seen: set[type] = set()

    def collect_subclasses(cls: type) -> None:
        for sub in cls.__subclasses__():
            if sub not in seen:
                seen.add(sub)
                if getattr(sub, "__module__", "").startswith("pymax"):
                    models.append(sub)
                collect_subclasses(sub)

    collect_subclasses(BaseModel)

    patched = False
    for model_cls in models:
        if _make_field_optional(model_cls, "intent"):
            patched = True
        if model_cls.__name__.endswith("Attachment") and _make_field_optional(model_cls, "time"):
            patched = True

    if patched:
        for model_cls in models:
            try:
                model_cls.model_rebuild(force=True)
            except Exception:
                pass
