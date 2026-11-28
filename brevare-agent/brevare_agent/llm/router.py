from __future__ import annotations

import logging
from dataclasses import dataclass
from typing import Any
from typing import Callable

from brevare_agent.config import Config
from brevare_agent.llm.openai_compat import Completion, LLMError, OpenAICompatClient

logger = logging.getLogger(__name__)

Redactor = Callable[[list[dict[str, Any]]], list[dict[str, Any]]]


@dataclass
class LlmResult:
    completion: Completion
    provider: str
    cost: float


class LlmRouter:
    """Usa el modelo primario y cae al alternativo ante cualquier fallo."""

    def __init__(self, config: Config) -> None:
        self._config = config
        self._clients: dict[str, OpenAICompatClient] = {
            "ollama": OpenAICompatClient(
                name="ollama",
                base_url=config.ollama_base_url,
                model=config.ollama_model,
                timeout=config.llm_timeout_seconds,
            ),
            "deepseek": OpenAICompatClient(
                name="deepseek",
                base_url=config.deepseek_base_url,
                model=config.deepseek_model,
                api_key=config.deepseek_api_key,
                timeout=config.llm_timeout_seconds,
            ),
        }

    def chat(
        self,
        messages: list[dict[str, Any]],
        tools: list[dict[str, Any]],
        redactor: Redactor | None = None,
    ) -> LlmResult:
        order = self._order()

        last_error: Exception | None = None

        for provider in order:
            client = self._clients[provider]

            if provider == "deepseek" and not client._api_key:  # noqa: SLF001
                continue

            payload = messages
            if provider == "deepseek" and self._config.redact_for_remote and redactor is not None:
                payload = redactor(messages)

            try:
                completion = client.chat(payload, tools)
                return LlmResult(
                    completion=completion,
                    provider=provider,
                    cost=self._cost(provider, completion),
                )
            except LLMError as exc:
                last_error = exc
                logger.warning("Modelo %s falló; probando el alternativo: %s", provider, exc)

        raise LLMError(f"Ningún modelo pudo responder. Último error: {last_error}")

    def _order(self) -> list[str]:
        primary = self._config.llm_primary
        return ["deepseek", "ollama"] if primary == "deepseek" else ["ollama", "deepseek"]

    def _cost(self, provider: str, completion: Completion) -> float:
        if provider != "deepseek":
            return 0.0

        input_cost = completion.prompt_tokens / 1_000_000 * self._config.deepseek_cost_input_per_m
        output_cost = completion.completion_tokens / 1_000_000 * self._config.deepseek_cost_output_per_m

        return round(input_cost + output_cost, 6)
