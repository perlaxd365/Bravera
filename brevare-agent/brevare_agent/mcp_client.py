"""Cliente JSON-RPC para el puente MCP de Brevara (/mcp)."""

from __future__ import annotations

import json
import logging
from typing import Any

import httpx

logger = logging.getLogger(__name__)


class McpError(RuntimeError):
    def __init__(self, message: str, details: dict[str, Any] | None = None) -> None:
        super().__init__(message)
        self.details = details or {}


class ToolError(McpError):
    """La herramienta respondió con isError=true (error esperado de negocio)."""


class McpClient:
    def __init__(self, base_url: str, token: str, timeout: float = 30.0) -> None:
        self._url = base_url.rstrip("/")
        self._token = token
        self._timeout = timeout
        self._id = 0

    def initialize(self) -> dict[str, Any]:
        return self._request(
            "initialize",
            {
                "protocolVersion": "2025-06-18",
                "capabilities": {},
                "clientInfo": {"name": "brevare-laptop-agent", "version": "1.0.0"},
            },
        )

    def list_tools(self) -> list[dict[str, Any]]:
        result = self._request("tools/list", {})
        tools = result.get("tools")
        return tools if isinstance(tools, list) else []

    def call_tool(self, name: str, arguments: dict[str, Any]) -> dict[str, Any]:
        result = self._request("tools/call", {"name": name, "arguments": arguments})

        content = result.get("content") or []
        text = ""
        if isinstance(content, list) and content:
            first = content[0]
            if isinstance(first, dict):
                text = str(first.get("text", ""))

        parsed: dict[str, Any]
        try:
            parsed = json.loads(text) if text else {}
        except json.JSONDecodeError:
            parsed = {"raw": text}

        if result.get("isError"):
            message = parsed.get("error") if isinstance(parsed, dict) else None
            raise ToolError(message or "La herramienta falló.", parsed)

        return parsed if isinstance(parsed, dict) else {"result": parsed}

    def _request(self, method: str, params: dict[str, Any]) -> dict[str, Any]:
        self._id += 1
        payload = {
            "jsonrpc": "2.0",
            "id": self._id,
            "method": method,
            "params": params,
        }

        try:
            response = httpx.post(
                self._url,
                json=payload,
                headers={
                    "Authorization": f"Bearer {self._token}",
                    "Content-Type": "application/json",
                    "Accept": "application/json",
                },
                timeout=self._timeout,
            )
        except httpx.HTTPError as exc:
            raise McpError(f"No se pudo conectar al puente MCP: {exc}") from exc

        if response.status_code == 401:
            raise McpError("Token MCP rechazado por Brevara.")
        if response.status_code >= 400:
            raise McpError(f"El puente MCP respondió HTTP {response.status_code}.")

        data = response.json()
        if isinstance(data, dict) and data.get("error"):
            error = data["error"]
            raise McpError(str(error.get("message", "Error JSON-RPC")), error)

        result = data.get("result") if isinstance(data, dict) else None
        return result if isinstance(result, dict) else {}
