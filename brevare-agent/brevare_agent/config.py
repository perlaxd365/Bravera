from __future__ import annotations

import os
from dataclasses import dataclass
from pathlib import Path

from dotenv import load_dotenv


def _bool(value: str | None, default: bool = False) -> bool:
    if value is None:
        return default
    return value.strip().lower() in {"1", "true", "yes", "si", "sí", "on"}


def _int(value: str | None, default: int) -> int:
    try:
        return int(str(value).strip())
    except (TypeError, ValueError):
        return default


def _float(value: str | None, default: float) -> float:
    try:
        return float(str(value).strip())
    except (TypeError, ValueError):
        return default


@dataclass(frozen=True)
class Config:
    mcp_url: str
    mcp_token: str
    agent_id: str
    poll_seconds: int
    max_messages: int
    max_tool_calls: int
    max_iterations: int
    ignore_personal: bool
    llm_primary: str
    ollama_base_url: str
    ollama_model: str
    vision_enabled: bool
    vision_model: str
    deepseek_base_url: str
    deepseek_api_key: str
    deepseek_model: str
    deepseek_cost_input_per_m: float
    deepseek_cost_output_per_m: float
    llm_timeout_seconds: int
    redact_for_remote: bool
    log_level: str

    @classmethod
    def load(cls, env_file: str | Path | None = None) -> "Config":
        load_dotenv(env_file or Path(__file__).resolve().parent.parent / ".env")

        mcp_url = os.getenv("BREVARE_MCP_URL", "https://brevare.com/mcp").rstrip("/")

        return cls(
            mcp_url=mcp_url,
            mcp_token=os.getenv("BREVARE_MCP_TOKEN", "").strip(),
            agent_id=os.getenv("AGENT_ID", "laptop-brevare").strip() or "laptop-brevare",
            poll_seconds=max(_int(os.getenv("AGENT_POLL_SECONDS"), 5), 1),
            max_messages=min(max(_int(os.getenv("AGENT_MAX_MESSAGES"), 5), 1), 20),
            max_tool_calls=max(_int(os.getenv("AGENT_MAX_TOOL_CALLS"), 12), 1),
            max_iterations=max(_int(os.getenv("AGENT_MAX_ITERATIONS"), 8), 1),
            ignore_personal=_bool(os.getenv("IGNORE_PERSONAL"), True),
            llm_primary=os.getenv("LLM_PRIMARY", "ollama").strip().lower() or "ollama",
            ollama_base_url=os.getenv("OLLAMA_BASE_URL", "http://127.0.0.1:11434/v1").rstrip("/"),
            ollama_model=os.getenv("OLLAMA_MODEL", "qwen2.5:7b-instruct").strip(),
            vision_enabled=_bool(os.getenv("VISION_ENABLED"), True),
            vision_model=os.getenv("OLLAMA_VISION_MODEL", "qwen2.5vl:7b").strip(),
            deepseek_base_url=os.getenv("DEEPSEEK_BASE_URL", "https://api.deepseek.com/v1").rstrip("/"),
            deepseek_api_key=os.getenv("DEEPSEEK_API_KEY", "").strip(),
            deepseek_model=os.getenv("DEEPSEEK_MODEL", "deepseek-chat").strip(),
            deepseek_cost_input_per_m=_float(os.getenv("DEEPSEEK_COST_INPUT_PER_M"), 0.28),
            deepseek_cost_output_per_m=_float(os.getenv("DEEPSEEK_COST_OUTPUT_PER_M"), 0.42),
            llm_timeout_seconds=max(_int(os.getenv("LLM_TIMEOUT_SECONDS"), 120), 10),
            redact_for_remote=_bool(os.getenv("REDACT_FOR_REMOTE"), False),
            log_level=os.getenv("LOG_LEVEL", "INFO").strip().upper() or "INFO",
        )

    def validate(self) -> None:
        if not self.mcp_token:
            raise ValueError("Falta BREVARE_MCP_TOKEN (debe coincidir con MCP_ACCESS_TOKEN).")
        if len(self.mcp_token) < 32:
            raise ValueError("BREVARE_MCP_TOKEN parece inválido: se esperan 32+ caracteres.")
        if self.llm_primary == "deepseek" and not self.deepseek_api_key:
            raise ValueError("LLM_PRIMARY=deepseek requiere DEEPSEEK_API_KEY.")
