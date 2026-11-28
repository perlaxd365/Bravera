"""Lectura de capturas de pago con un modelo de visión local (Qwen-VL)."""

from __future__ import annotations

import json
import logging
import re
from typing import Any

from brevare_agent.config import Config
from brevare_agent.llm.openai_compat import LLMError, OpenAICompatClient

logger = logging.getLogger(__name__)

VISION_PROMPT = """Eres un verificador de capturas de pago peruanas (Yape, Plin, BCP).
Analiza la imagen y devuelve SOLO un JSON válido, sin texto adicional, con estas claves:
{
  "is_payment_capture": true/false,
  "amount": número o null,
  "currency": "PEN" o null,
  "operation_code": texto o null,
  "date": texto o null,
  "recipient": texto o null,
  "sender": texto o null,
  "bank": "Yape" | "Plin" | "BCP" | otro o null,
  "confidence": número entre 0 y 1,
  "notes": texto corto o null
}
No inventes datos: si un campo no se ve, usa null. No inventes montos."""


class VisionService:
    def __init__(self, config: Config) -> None:
        self._config = config
        self._client = OpenAICompatClient(
            name="vision",
            base_url=config.ollama_base_url,
            model=config.vision_model,
            timeout=config.llm_timeout_seconds,
        )

    def analyze(self, image_base64: str, mime: str = "image/jpeg") -> dict[str, Any]:
        if not self._config.vision_enabled:
            return {"disabled": True}

        messages = [
            {"role": "system", "content": VISION_PROMPT},
            {
                "role": "user",
                "content": [
                    {"type": "text", "text": "Analiza esta imagen y devuelve el JSON."},
                    {
                        "type": "image_url",
                        "image_url": {"url": f"data:{mime};base64,{image_base64}"},
                    },
                ],
            },
        ]

        try:
            completion = self._client.chat(messages, tools=None)
        except LLMError as exc:
            logger.warning("Falló la lectura de la captura: %s", exc)
            return {"error": str(exc)}

        return self._parse(completion.content)

    def _parse(self, content: str) -> dict[str, Any]:
        text = content.strip()
        text = re.sub(r"^```(?:json)?", "", text).strip()
        text = re.sub(r"```$", "", text).strip()

        start = text.find("{")
        end = text.rfind("}")

        if start == -1 or end == -1 or end <= start:
            return {"error": "La respuesta del modelo no fue JSON.", "raw": content[:500]}

        try:
            parsed = json.loads(text[start : end + 1])
        except json.JSONDecodeError:
            return {"error": "JSON inválido en la respuesta del modelo.", "raw": content[:500]}

        return parsed if isinstance(parsed, dict) else {"error": "Respuesta no objetiva."}
