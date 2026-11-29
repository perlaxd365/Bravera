from __future__ import annotations

import json
import re
from typing import Any

# Herramientas que el modelo puede invocar. El resto (wa_reply, wa_pull_messages,
# wa_complete_run, wa_fail_run, wa_mark_read, wa_heartbeat) las maneja el
# orquestador, no el LLM.
ADMIN_TOOLS = {
    "reports_sales",
    "orders_list",
    "orders_get",
    "payments_pending",
    "customers_get",
    "catalog_search",
    "stock_check",
    "shalom_agencies",
    "customer_lookup_dni",
    "order_draft_get",
    "order_draft_update",
    "payment_info",
    "order_create",
    "order_change_agency",
    "order_tracking",
    "wa_request_handoff",
    "wa_send_agency_list",
    "wa_conversations_list",
    "memory_get",
    "memory_put",
}

COMMERCIAL_TOOLS = {
    "catalog_search",
    "stock_check",
    "orders_get",
    "shalom_agencies",
    "customer_lookup_dni",
    "order_draft_get",
    "order_draft_update",
    "payment_info",
    "order_create",
    "order_change_agency",
    "order_tracking",
    "wa_request_handoff",
    "wa_send_agency_list",
    "memory_get",
    "memory_put",
}

# Nunca se exponen al modelo en esta fase.
BLOCKED_RISKS = {"sensitive"}


def allowed_tools(mode: str) -> set[str]:
    return ADMIN_TOOLS if mode == "admin" else COMMERCIAL_TOOLS


def build_openai_tools(mcp_tools: list[dict[str, Any]], mode: str) -> list[dict[str, Any]]:
    allowed = allowed_tools(mode)
    built: list[dict[str, Any]] = []

    for tool in mcp_tools:
        name = str(tool.get("name") or "")
        if name not in allowed:
            continue
        if str(tool.get("risk") or "read") in BLOCKED_RISKS:
            continue

        schema = tool.get("inputSchema") or {"type": "object", "properties": {}}

        built.append(
            {
                "type": "function",
                "function": {
                    "name": name,
                    "description": str(tool.get("description") or tool.get("title") or name),
                    "parameters": schema,
                },
            }
        )

    return built


def serialize_tool_result(result: Any, limit: int = 6000) -> str:
    try:
        text = json.dumps(result, ensure_ascii=False, default=str)
    except (TypeError, ValueError):
        text = str(result)

    if len(text) > limit:
        text = text[:limit] + "… (recortado)"

    return text


_PHONE_RE = re.compile(r"\+?\d[\d\s\-]{7,}\d")
_EMAIL_RE = re.compile(r"[\w.+-]+@[\w-]+\.[\w.-]+")


def redact_messages(messages: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Quita teléfonos y correos antes de enviar a un proveedor remoto."""

    redacted: list[dict[str, Any]] = []

    for message in messages:
        copy = dict(message)
        content = copy.get("content")

        if isinstance(content, str):
            content = _EMAIL_RE.sub("[email]", content)
            content = _PHONE_RE.sub("[telefono]", content)
            copy["content"] = content

        redacted.append(copy)

    return redacted
