from __future__ import annotations

import json
import logging
import time
from typing import Any

from brevare_agent.config import Config
from brevare_agent.llm.router import LlmRouter
from brevare_agent.mcp_client import McpClient, McpError, ToolError
from brevare_agent.prompts import render_memory, system_prompt
from brevare_agent.safety import (
    allowed_tools,
    build_openai_tools,
    redact_messages,
    serialize_tool_result,
)
from brevare_agent.vision import VisionService

logger = logging.getLogger(__name__)


class AgentOrchestrator:
    def __init__(self, config: Config, mcp: McpClient, router: LlmRouter) -> None:
        self._config = config
        self._mcp = mcp
        self._router = router
        self._vision = VisionService(config)
        self._mcp_tools: list[dict[str, Any]] = []

    def bootstrap(self) -> None:
        self._mcp.initialize()
        self._mcp_tools = self._mcp.list_tools()
        logger.info("Herramientas MCP disponibles: %d", len(self._mcp_tools))

    def run_once(self) -> int:
        self._mcp.call_tool("wa_heartbeat", {"agent_id": self._config.agent_id})

        pulled = self._mcp.call_tool(
            "wa_pull_messages",
            {"agent_id": self._config.agent_id, "limit": self._config.max_messages},
        )

        items = pulled.get("items") or []
        processed = 0

        for item in items:
            if not isinstance(item, dict) or not item.get("message"):
                continue

            try:
                self.process(item)
                processed += 1
            except Exception as exc:  # noqa: BLE001
                logger.exception("Falló el procesamiento del trabajo %s", item.get("run_id"))
                self._fail_safely(item, exc)

        return processed

    def process(self, item: dict[str, Any]) -> None:
        run_id = int(item["run_id"])
        message = item["message"]
        conversation = item.get("conversation") or {}
        mode = str(conversation.get("mode") or "commercial")
        conversation_id = int(conversation.get("id") or 0)

        if mode == "commercial" and not conversation.get("within_service_window", True):
            self._mcp.call_tool(
                "wa_fail_run",
                {
                    "run_id": run_id,
                    "error": "El cliente está fuera de la ventana de servicio de 24 h.",
                    "retryable": False,
                },
            )
            return

        started = time.monotonic()
        message_id = int(message["id"])
        context: dict[str, Any] = {
            "image_sent": False,
            "ticket_text": "",
            "history": item.get("history") or [],
            "contact_name": (item.get("contact") or {}).get("name") or "",
        }

        prebuilt_text, extra_messages = self._handle_media(item, run_id, conversation_id, mode)

        if not prebuilt_text:
            prebuilt_text = self._prebuilt_payment_text(item, run_id, conversation_id)

        if not prebuilt_text and self._is_price_question(item) and self._recent_product_card_sent(context):
            self._mcp.call_tool("wa_mark_read", {"message_id": message_id})
            self._mcp.call_tool("wa_complete_run", {
                "run_id": run_id,
                "provider": "system",
                "model": "",
                "tokens_in": 0,
                "tokens_out": 0,
                "cost": 0,
                "latency_ms": 0,
            })
            logger.info("Precio ya visible en la tarjeta; se omite respuesta run=%s", run_id)
            return

        if not prebuilt_text:
            prebuilt_text = self._prebuilt_product_info(item, run_id, conversation_id, message_id, context)

        card_only = bool(context.get("card_only"))

        if not prebuilt_text and self._is_motorizado_request(item):
            self._safe_tool(
                "wa_request_handoff",
                {
                    "conversation_id": conversation_id,
                    "reason": "El cliente pidió envío por motorizado; calcular el costo del envío.",
                },
                run_id,
            )
            prebuilt_text = (
                "Para envío por motorizado, te paso con un asesor para que calcule el costo del envío. "
                "En breve te escribe."
            )

        if not prebuilt_text and not card_only and self._config.ignore_personal and self._is_personal(item):
            contact = item.get("contact") or {}
            tracking = self._safe_tool("order_tracking", {"conversation_id": conversation_id}, run_id)
            is_buyer = isinstance(tracking, dict) and bool(tracking.get("found"))
            draft = self._safe_tool("order_draft_get", {"conversation_id": conversation_id}, run_id)
            has_active_draft = isinstance(draft, dict) and bool(draft.get("product_id"))

            body_text = ((item.get("message") or {}).get("body") or "").strip()
            strong_personal = self._strong_personal(body_text)

            if is_buyer or has_active_draft or not strong_personal:
                logger.info(
                    "Mensaje ambiguo o venta activa: se responde. run=%s",
                    run_id,
                )
            else:
                if not contact.get("is_admin"):
                    self._safe_tool(
                        "wa_mark_personal",
                        {"conversation_id": conversation_id, "personal": True},
                        run_id,
                    )

                self._mcp.call_tool("wa_complete_run", {
                    "run_id": run_id,
                    "provider": "system",
                    "model": "",
                    "tokens_in": 0,
                    "tokens_out": 0,
                    "cost": 0,
                    "latency_ms": 0,
                })
                logger.info("Mensaje personal ignorado run=%s", run_id)
                return

        messages = self._build_messages(item, mode)
        messages.extend(extra_messages)

        tools = build_openai_tools(self._mcp_tools, mode)
        allowed = allowed_tools(mode)

        tool_calls_used = 0
        provider = "system" if prebuilt_text else ""
        model = ""
        tokens_in = 0
        tokens_out = 0
        cost = 0.0
        final_text = prebuilt_text

        if not prebuilt_text and not card_only:
            for _ in range(self._config.max_iterations):
                result = self._router.chat(messages, tools, redactor=redact_messages)

                provider = result.provider
                model = result.completion.model
                tokens_in += result.completion.prompt_tokens
                tokens_out += result.completion.completion_tokens
                cost += result.cost

                if not result.completion.tool_calls:
                    final_text = result.completion.content
                    break

                messages.append(
                    {
                        "role": "assistant",
                        "content": result.completion.content or "",
                        "tool_calls": [
                            {
                                "id": tool_call.id,
                                "type": "function",
                                "function": {
                                    "name": tool_call.name,
                                    "arguments": json.dumps(tool_call.arguments, ensure_ascii=False),
                                },
                            }
                            for tool_call in result.completion.tool_calls
                        ],
                    }
                )

                for tool_call in result.completion.tool_calls:
                    if tool_calls_used >= self._config.max_tool_calls:
                        tool_result: Any = {"error": "Se alcanzó el máximo de herramientas por trabajo."}
                    elif tool_call.name not in allowed:
                        tool_result = {"error": f"Herramienta no permitida: {tool_call.name}"}
                    else:
                        tool_result = self._execute_tool(
                            tool_call.name,
                            tool_call.arguments,
                            run_id,
                            conversation_id,
                            message_id,
                            context,
                        )

                    messages.append(
                        {
                            "role": "tool",
                            "tool_call_id": tool_call.id,
                            "content": serialize_tool_result(tool_result),
                        }
                    )
                    tool_calls_used += 1

                if context.get("card_only"):
                    final_text = ""
                    break

                if tool_calls_used >= self._config.max_tool_calls:
                    final_text = result.completion.content
                    break

        card_only = bool(context.get("card_only"))
        final_text = (final_text or "").strip()

        if context["ticket_text"] and context["ticket_text"] not in final_text:
            final_text = (final_text + "\n\n" + context["ticket_text"]).strip()

        if not card_only and not final_text:
            final_text = self._fallback_text(mode)

        latency_ms = int((time.monotonic() - started) * 1000)

        if not card_only:
            self._mcp.call_tool(
                "wa_reply",
                {"message_id": int(message["id"]), "body": final_text, "run_id": run_id},
            )

        self._mcp.call_tool("wa_mark_read", {"message_id": int(message["id"])})

        self._mcp.call_tool(
            "wa_complete_run",
            {
                "run_id": run_id,
                "provider": provider or self._config.llm_primary,
                "model": model or (self._config.ollama_model if provider == "ollama" else self._config.deepseek_model),
                "tokens_in": tokens_in,
                "tokens_out": tokens_out,
                "cost": round(cost, 6),
                "latency_ms": latency_ms,
            },
        )

        logger.info(
            "Atendido run=%s mode=%s provider=%s tools=%d latency=%dms",
            run_id,
            mode,
            provider,
            tool_calls_used,
            latency_ms,
        )

    def _handle_media(
        self,
        item: dict[str, Any],
        run_id: int,
        conversation_id: int,
        mode: str,
    ) -> tuple[str, list[dict[str, Any]]]:
        """Descarga la imagen, la analiza y, si el borrador está listo, crea el pedido."""

        message = item.get("message") or {}
        media = message.get("media") if isinstance(message.get("media"), dict) else {}
        message_type = str(message.get("type") or "")
        media_type = str((media or {}).get("type") or "")

        if message_type not in {"image", "document", "sticker"} and media_type not in {"image", "document", "sticker"}:
            return "", []

        try:
            file = self._mcp.call_tool(
                "wa_download_media",
                {
                    "message_id": int(message["id"]),
                    "include_base64": True,
                    "run_id": run_id,
                },
            )
        except (ToolError, McpError) as exc:
            logger.warning("No se pudo descargar la imagen: %s", exc)

            return "", [{
                "role": "system",
                "content": (
                    "El cliente envió una imagen que no se pudo descargar. "
                    "Si el borrador del pedido está listo, créalo y avisa al administrador para que verifique el pago."
                ),
            }]

        analysis: dict[str, Any]
        image_base64 = str(file.get("base64") or "")

        if image_base64:
            analysis = self._vision.analyze(image_base64, str(file.get("mime") or "image/jpeg"))
        else:
            analysis = {"error": "No se recibió la imagen."}

        capture = {
            "path": file.get("path"),
            "hash": file.get("hash"),
            "mime": file.get("mime") or "image/jpeg",
            "reference": analysis.get("operation_code") if isinstance(analysis, dict) else None,
            "analysis": analysis,
        }

        draft = self._safe_tool("order_draft_get", {"conversation_id": conversation_id}, run_id)
        ready = isinstance(draft, dict) and bool(draft.get("ready"))
        is_payment = isinstance(analysis, dict) and bool(analysis.get("is_payment_capture"))
        unreadable = (
            not isinstance(analysis, dict)
            or bool(analysis.get("error"))
            or bool(analysis.get("disabled"))
        )

        if ready and (is_payment or unreadable):
            result = self._safe_tool(
                "order_create",
                {"conversation_id": conversation_id, "payment_capture": capture},
                run_id,
            )

            if isinstance(result, dict) and result.get("ticket_text"):
                return "¡Listo! Tu pedido quedó registrado.\n\n"+str(result["ticket_text"]), []

            return "", [{
                "role": "system",
                "content": (
                    "Se intentó crear el pedido pero faltan datos. Pide solo lo que falta, sin inventar, "
                    "y no confirmes el pago todavía."
                ),
            }]

        note = json.dumps(analysis, ensure_ascii=False, default=str)

        if is_payment:
            content = (
                "El cliente envió una captura de pago. Análisis de visión: "+note+". "
                "El borrador aún no está listo; pide solo los datos que faltan y no crees el pedido todavía."
            )
        else:
            content = (
                "El cliente envió una imagen que no parece una captura de pago válida. "
                "Pide una captura clara de Yape/Plin y no confirmes el pago. Análisis: "+note
            )

        return "", [{"role": "system", "content": content}]

    def _is_motorizado_request(self, item: dict[str, Any]) -> bool:
        body = ((item.get("message") or {}).get("body") or "").lower()

        if not body:
            return False

        return any(word in body for word in (
            "motorizado", "a domicilio", "a mi casa", "delivery",
            "envío a casa", "envio a casa", "envíen a mi casa", "envien a mi casa",
        ))

    def _greeting(self, context: dict[str, Any]) -> str:
        name = str(context.get("contact_name") or "").strip()
        first = name.split(" ")[0] if name else ""

        if first and len(first) <= 30 and "@" not in first and not first.isdigit():
            return f"Hola {first} 👋\n\n"

        return ""

    def _recent_product_card_sent(self, context: dict[str, Any]) -> bool:
        outbound = [
            entry
            for entry in (context.get("history") or [])
            if isinstance(entry, dict) and entry.get("direction") == "outbound"
        ]

        for entry in outbound[-6:]:
            text = (entry.get("body") or "").lower()

            if "limpiavidrios" in text or "elige tu oferta" in text or "por mayor" in text:
                return True

        return False

    def _is_price_question(self, item: dict[str, Any]) -> bool:
        body = ((item.get("message") or {}).get("body") or "").lower().strip()

        if not body or len(body) > 45:
            return False

        price_words = (
            "precio", "precios", "cuanto cuesta", "cuánto cuesta",
            "cuanto sale", "cuánto sale", "cuanto es", "cuánto es",
            "cuanto esta", "cuánto está", "stock", "disponible", "hay stock",
        )

        if not any(word in body for word in price_words):
            return False

        other_intents = (
            "envio", "envío", "delivery", "agencia", "ciudad", "provincia",
            "domicilio", "motorizado", "pago", "yape", "plin", "pedido",
            "comprar", "reservar",
        )

        return not any(word in body for word in other_intents)

    def _strong_personal(self, body: str) -> bool:
        lower = body.lower()

        personal = (
            "mama", "mamá", "papa", "papá", "hermano", "hermana", "hijo", "hija",
            "tia", "tía", "tio", "tío", "primo", "prima", "abuelo", "abuela",
            "esposo", "esposa", "amor", "mi amor", "te amo", "cariño", "corazón",
            "bebe", "bebé", "mami", "papi", "familia", "amigo", "amiga",
            "cumpleaños", "politica", "política", "religion", "religión",
            "futbol", "fútbol", "quien descubrio", "quién descubrió",
            "descubrio america", "descubrió américa", "chiste", "broma",
            "te extraño",
        )

        return any(keyword in lower for keyword in personal)

    def _is_personal(self, item: dict[str, Any]) -> bool:
        """Detecta mensajes personales/familiares para no responderlos."""

        body = ((item.get("message") or {}).get("body") or "").strip()

        if not body:
            return False

        lower = body.lower()

        if self._strong_personal(body):
            return True

        business = (
            "precio", "producto", "stock", "pedido", "compra", "comprar", "envio", "envío",
            "shalom", "yape", "plin", "pago", "pagar", "ticket", "seguimiento",
            "limpiavidrios", "magnetico", "magnético", "reserva", "unidad", "unidades",
            "promo", "oferta", "catalogo", "catálogo", "cuenta", "cci", "bcp",
            "cuesta", "cuestan", "agencia", "sucursal", "recojo", "recoger",
            "miraflores", "avenida", "terminal", "mall", "jiron", "jirón",
        )

        if any(keyword in lower for keyword in business):
            return False

        location = (
            "lima", "ate", "ate vitarte", "vitarte", "surco", "santiago de surco",
            "miraflores", "san isidro", "jesus maria", "jesús maría", "la victoria",
            "callao", "comas", "villa el salvador", "san juan de lurigancho",
            "chorrillos", "barranco", "magdalena", "pueblo libre", "san miguel",
            "lince", "breña", "rimac", "independencia", "los olivos", "puente piedra",
            "carabayllo", "santa anita", "el agustino", "san luis", "la molina",
            "surquillo", "huaycan", "chaclacayo", "lurin", "lurín", "pachacamac",
            "san borja", "santa clara", "arequipa", "trujillo", "chiclayo", "piura",
            "cusco", "huancayo", "ica", "cajamarca", "puno", "iquitos", "pucallpa",
            "tumbes", "moquegua", "tacna", "ayacucho", "huánuco", "huancavelica",
            "abancay", "chachapoyas", "moyobamba", "puerto maldonado", "cerro de pasco",
        )

        if any(keyword in lower for keyword in location):
            return False

        try:
            result = self._router.chat(
                [
                    {
                        "role": "system",
                        "content": (
                            "Clasifica el mensaje como TIENDA o PERSONAL. Responde solo una palabra. "
                            "TIENDA = consultas sobre productos, precios, stock, pedidos, envíos, pagos, "
                            "compras o seguimiento. PERSONAL = familia, amigos, política, religión, "
                            "chistes, saludos sin intención de compra o temas cotidianos no relacionados con la tienda."
                        ),
                    },
                    {"role": "user", "content": body[:1200]},
                ],
                [],
            )

            return "PERSONAL" in (result.completion.content or "").upper()
        except Exception as exc:  # noqa: BLE001
            logger.warning("No se pudo clasificar el mensaje como personal: %s", exc)

            return False

    def _prebuilt_product_info(
        self,
        item: dict[str, Any],
        run_id: int,
        conversation_id: int,
        message_id: int,
        context: dict[str, Any],
    ) -> str:
        """Si piden información sin nombrar producto, muestra el limpiavidrios con foto y precio."""

        body = ((item.get("message") or {}).get("body") or "").lower()

        if not body:
            return ""

        keywords = (
            "mas informacion", "más información", "mas info", "más info",
            "informacion", "información", "detalles", "me interesa",
            "que es", "qué es", "como funciona", "cómo funciona", "cuentame", "cuéntame",
        )

        if not any(keyword in body for keyword in keywords):
            return ""

        if any(word in body for word in (
            "gracias", "estaré en contacto", "estare en contacto",
            "luego", "después", "despues", "no por ahora",
        )):
            return ""

        if self._recent_product_card_sent(context):
            return ""

        draft = self._safe_tool("order_draft_get", {"conversation_id": conversation_id}, run_id)

        if isinstance(draft, dict) and draft.get("product_id"):
            return ""

        result = self._execute_tool(
            "catalog_search",
            {"query": "limpiavidrios"},
            run_id,
            conversation_id,
            message_id,
            context,
        )

        products = result if isinstance(result, list) else []

        if not products or not isinstance(products[0], dict):
            return ""

        product = products[0]
        name = product.get("name") or "Limpiavidrios Magnético Doble Cara"
        price = product.get("price_range") or (
            f"S/ {product.get('price')}" if product.get("price") is not None else "S/ 23.90"
        )

        if context.get("card_only"):
            return ""

        return (
            self._greeting(context)
            + f"🪟 *{name}*\n\n"
            "Limpia los dos lados del vidrio al mismo tiempo. Sin escalera, sin esfuerzo y sin contratar a nadie.\n\n"
            "Elige tu oferta 👇\n"
            f"• 1 unidad: {price}\n"
            "• 2 unidades: S/ 44\n"
            "• Por mayor: S/ 22.90 c/u (desde 3)\n\n"
            "🚚 Envío por Shalom: se paga al recoger.\n\n"
            "¿Te reservo 1, 2 o al por mayor?"
        )

    def _prebuilt_payment_text(
        self,
        item: dict[str, Any],
        run_id: int,
        conversation_id: int,
    ) -> str:
        """Si el borrador está listo y el cliente pide pagar, envía el pago sin depender del modelo."""

        current = item.get("message") or {}
        body = (current.get("body") or "").lower()

        if not body:
            return ""

        keywords = (
            "pago", "pagar", "yape", "plin", "bcp", "cci", "cuenta",
            "deposito", "depósito", "donde pago", "dónde pago", "como pago", "cómo pago",
        )

        if not any(keyword in body for keyword in keywords):
            return ""

        draft = self._safe_tool("order_draft_get", {"conversation_id": conversation_id}, run_id)

        if not isinstance(draft, dict) or not draft.get("ready"):
            return ""

        payment = self._safe_tool("payment_info", {"conversation_id": conversation_id}, run_id)

        if not isinstance(payment, dict) or not payment.get("message"):
            return ""

        header: list[str] = []

        if draft.get("product_name"):
            header.append(
                f"Pedido: {draft['product_name']} x{draft.get('quantity')} — {draft.get('total_formatted')}"
            )

        agency = draft.get("agency") or {}

        if isinstance(agency, dict) and agency.get("address"):
            header.append(
                f"Agencia Shalom: {agency['address']} ({agency.get('district')}, {agency.get('province')})"
            )

        prefix = "\n".join(header) + "\n\n" if header else ""

        return prefix + str(payment["message"])

    def _safe_tool(self, name: str, arguments: dict[str, Any], run_id: int) -> Any:
        try:
            payload = dict(arguments or {})
            payload["run_id"] = run_id

            return self._mcp.call_tool(name, payload)
        except (ToolError, McpError) as exc:
            return {"error": str(exc), "details": getattr(exc, "details", {})}
        except Exception as exc:  # noqa: BLE001
            return {"error": str(exc)}

    def _execute_tool(
        self,
        name: str,
        arguments: dict[str, Any],
        run_id: int,
        conversation_id: int,
        message_id: int,
        context: dict[str, Any],
    ) -> Any:
        payload = dict(arguments or {})
        payload["run_id"] = run_id

        # El modelo no siempre conoce el conversation_id; lo inyecta el orquestador.
        if name in {"order_draft_get", "order_draft_update", "payment_info", "order_create", "order_change_agency", "order_tracking", "wa_mark_personal", "wa_request_handoff", "wa_send_buttons", "wa_send_agency_list"}:
            payload["conversation_id"] = conversation_id

        if name == "wa_send_image":
            payload["message_id"] = message_id

        try:
            result = self._mcp.call_tool(name, payload)
        except (ToolError, McpError) as exc:
            return {"error": str(exc), "details": getattr(exc, "details", {})}
        except Exception as exc:  # noqa: BLE001
            return {"error": str(exc)}

        if name in {"order_create", "order_change_agency"} and isinstance(result, dict) and result.get("ticket_text"):
            context["ticket_text"] = str(result["ticket_text"])

        if name == "catalog_search":
            self._maybe_send_product_image(result, conversation_id, message_id, run_id, context)

        if name in {"wa_send_buttons", "wa_send_agency_list", "wa_send_image"}:
            if not (isinstance(result, dict) and result.get("error")):
                context["card_only"] = True

        return result

    def _maybe_send_product_image(
        self,
        result: Any,
        conversation_id: int,
        message_id: int,
        run_id: int,
        context: dict[str, Any],
    ) -> None:
        """Envía una tarjeta del producto con botones cuando hay un único resultado."""

        if context.get("image_sent") or self._recent_product_card_sent(context):
            return

        products = result if isinstance(result, list) else []

        if len(products) != 1 or not isinstance(products[0], dict):
            return

        product = products[0]
        image = product.get("image")

        if not image or not product.get("in_stock"):
            return

        name = str(product.get("name") or "Producto")
        price = product.get("price_range") or (
            f"S/ {product.get('price')}" if product.get("price") is not None else "S/ 23.90"
        )
        is_limpia = (
            "limpiavidrios" in (str(product.get("slug") or "")).lower()
            or "limpiavidrios" in name.lower()
            or "magnetic" in name.lower()
        )

        greeting = self._greeting(context)

        if is_limpia:
            body = (
                greeting
                + f"🪟 *{name}*\n\n"
                "Limpia los dos lados del vidrio al mismo tiempo. Sin escalera, sin esfuerzo y sin contratar a nadie.\n\n"
                "Elige tu oferta 👇\n"
                f"• 1 unidad: {price}\n"
                "• 2 unidades: S/ 44\n"
                "• Por mayor: S/ 22.90 c/u (desde 3)\n\n"
                "🚚 Envío por Shalom: se paga al recoger."
            )
            buttons = [
                {"id": "qty:1", "title": "1 unidad"},
                {"id": "qty:2", "title": "2 unidades"},
                {"id": "wholesale", "title": "Por mayor"},
            ]
        else:
            body = (
                greeting
                + f"*{name}*\n\n"
                f"Precio: {price}\n\n"
                "¿Te lo reservo? Elige una opción:"
            )
            buttons = [
                {"id": "qty:1", "title": "1 unidad"},
                {"id": "qty:2", "title": "2 unidades"},
                {"id": "info", "title": "Más info"},
            ]

        video = product.get("video")
        payload = {
            "conversation_id": conversation_id,
            "body": body,
            "buttons": buttons,
            "footer": "Envío Shalom se paga al recoger",
            "run_id": run_id,
        }

        if video:
            payload["video_url"] = video
        else:
            payload["image_url"] = image

        try:
            self._mcp.call_tool("wa_send_buttons", payload)
            context["image_sent"] = True
            context["card_only"] = True
            logger.info("Tarjeta de producto enviada con video/botones: %s", name)
        except (ToolError, McpError) as exc:
            logger.warning("No se pudo enviar la tarjeta del producto: %s", exc)

            if video:
                payload.pop("video_url", None)
                payload["image_url"] = image

                try:
                    self._mcp.call_tool("wa_send_buttons", payload)
                    context["image_sent"] = True
                    context["card_only"] = True
                    logger.info("Tarjeta con imagen enviada (video no disponible): %s", name)

                    return
                except (ToolError, McpError) as image_card_exc:
                    logger.warning("Tampoco se pudo enviar la tarjeta con imagen: %s", image_card_exc)

            try:
                self._mcp.call_tool("wa_send_image", {
                    "message_id": message_id,
                    "image_url": image,
                    "caption": body,
                    "run_id": run_id,
                })
                context["image_sent"] = True
                context["card_only"] = True
            except (ToolError, McpError) as fallback_exc:
                logger.warning("Tampoco se pudo enviar la imagen de respaldo: %s", fallback_exc)

    def _build_messages(self, item: dict[str, Any], mode: str) -> list[dict[str, Any]]:
        contact = item.get("contact") or {}
        conversation = item.get("conversation") or {}
        memory = item.get("memory") or {}
        current = item.get("message") or {}

        system = system_prompt(mode)

        if mode == "admin":
            system += (
                f"\n\nEstás hablando con el administrador principal: "
                f"{contact.get('name') or 'Administrador'} ({contact.get('wa_id')})."
            )
        else:
            system += (
                f"\n\nCliente: {contact.get('name') or 'Cliente'} ({contact.get('wa_id')}). "
                f"Modo: atención comercial."
            )

        memory_text = render_memory(memory)
        if memory_text:
            system += f"\n\n{memory_text}"

        messages: list[dict[str, Any]] = [{"role": "system", "content": system}]

        current_id = current.get("id")

        for entry in item.get("history") or []:
            if not isinstance(entry, dict) or entry.get("id") == current_id:
                continue

            role = "assistant" if entry.get("direction") == "outbound" else "user"
            body = (entry.get("body") or "").strip() or f"[{entry.get('type') or 'mensaje'}]"
            messages.append({"role": role, "content": body})

        current_body = (current.get("body") or "").strip()
        if not current_body:
            media = current.get("media") or {}
            media_type = media.get("type") if isinstance(media, dict) else None
            current_body = f"[El cliente envió un mensaje de tipo {current.get('type') or media_type or 'desconocido'}]"

        messages.append({"role": "user", "content": current_body})

        return messages

    def _fallback_text(self, mode: str) -> str:
        if mode == "admin":
            return "No pude completar la consulta en este momento. Intenta de nuevo en unos segundos."

        return "¡Gracias por escribir a Brevare! En un momento te atendemos."

    def _fail_safely(self, item: dict[str, Any], exc: Exception) -> None:
        run_id = item.get("run_id")
        if not run_id:
            return

        try:
            self._mcp.call_tool(
                "wa_fail_run",
                {
                    "run_id": int(run_id),
                    "error": f"{exc.__class__.__name__}: {str(exc)[:500]}",
                    "retryable": True,
                },
            )
        except Exception:  # noqa: BLE001
            logger.exception("No se pudo marcar como fallido el run %s", run_id)
