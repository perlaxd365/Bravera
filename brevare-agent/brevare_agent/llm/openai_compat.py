from __future__ import annotations

from dataclasses import dataclass, field
from typing import Any

import httpx


class LLMError(RuntimeError):
    pass


@dataclass
class ToolCall:
    id: str
    name: str
    arguments: dict[str, Any] = field(default_factory=dict)


@dataclass
class Completion:
    content: str
    tool_calls: list[ToolCall]
    usage: dict[str, int]
    model: str

    @property
    def prompt_tokens(self) -> int:
        return int(self.usage.get("prompt_tokens", 0) or 0)

    @property
    def completion_tokens(self) -> int:
        return int(self.usage.get("completion_tokens", 0) or 0)


class OpenAICompatClient:
    """Cliente para cualquier endpoint compatible con Chat Completions.

    Sirve tanto para Ollama (`/v1/chat/completions`) como para DeepSeek.
    """

    def __init__(
        self,
        name: str,
        base_url: str,
        model: str,
        api_key: str = "",
        timeout: float = 120.0,
    ) -> None:
        self.name = name
        self._base_url = base_url.rstrip("/")
        self.model = model
        self._api_key = api_key
        self._timeout = timeout

    def chat(self, messages: list[dict[str, Any]], tools: list[dict[str, Any]] | None = None) -> Completion:
        payload: dict[str, Any] = {
            "model": self.model,
            "messages": messages,
            "temperature": 0.3,
            "stream": False,
        }

        if tools:
            payload["tools"] = tools
            payload["tool_choice"] = "auto"

        headers = {"Content-Type": "application/json", "Accept": "application/json"}

        if self._api_key:
            headers["Authorization"] = f"Bearer {self._api_key}"

        try:
            response = httpx.post(
                f"{self._base_url}/chat/completions",
                json=payload,
                headers=headers,
                timeout=self._timeout,
            )
        except httpx.HTTPError as exc:
            raise LLMError(f"[{self.name}] No se pudo conectar con el modelo: {exc}") from exc

        if response.status_code >= 400:
            raise LLMError(f"[{self.name}] HTTP {response.status_code}: {response.text[:300]}")

        data = response.json()
        choices = data.get("choices") or []

        if not choices:
            raise LLMError(f"[{self.name}] Respuesta sin choices.")

        message = choices[0].get("message") or {}
        content = str(message.get("content") or "").strip()
        tool_calls = self._parse_tool_calls(message.get("tool_calls") or [])
        usage = data.get("usage") or {}

        return Completion(
            content=content,
            tool_calls=tool_calls,
            usage={
                "prompt_tokens": int(usage.get("prompt_tokens", 0) or 0),
                "completion_tokens": int(usage.get("completion_tokens", 0) or 0),
            },
            model=str(data.get("model") or self.model),
        )

    def _parse_tool_calls(self, raw_calls: list[Any]) -> list[ToolCall]:
        import json

        calls: list[ToolCall] = []

        for index, raw in enumerate(raw_calls):
            if not isinstance(raw, dict):
                continue

            function = raw.get("function") or {}
            name = str(function.get("name") or "").strip()

            if not name:
                continue

            raw_arguments = function.get("arguments")
            arguments: dict[str, Any] = {}

            if isinstance(raw_arguments, dict):
                arguments = raw_arguments
            elif isinstance(raw_arguments, str) and raw_arguments.strip():
                try:
                    parsed = json.loads(raw_arguments)
                    if isinstance(parsed, dict):
                        arguments = parsed
                except json.JSONDecodeError:
                    arguments = {}

            calls.append(
                ToolCall(
                    id=str(raw.get("id") or f"call_{index}"),
                    name=name,
                    arguments=arguments,
                )
            )

        return calls
