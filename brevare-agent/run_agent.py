#!/usr/bin/env python3
"""Punto de entrada del agente local de Brevare.

Uso:
    python run_agent.py            # bucle continuo
    python run_agent.py --once     # procesa una tanda y sale
    python run_agent.py --check    # valida conexión MCP y lista herramientas
"""

from __future__ import annotations

import argparse
import logging
import signal
import sys
import time

from brevare_agent.config import Config
from brevare_agent.llm.router import LlmRouter
from brevare_agent.mcp_client import McpClient
from brevare_agent.orchestrator import AgentOrchestrator

logger = logging.getLogger("brevare_agent")


class _Stop:
    stopped = False

    def handler(self, *_args: object) -> None:
        self.stopped = True
        logger.info("Detención solicitada; terminando el trabajo actual…")


def main() -> int:
    parser = argparse.ArgumentParser(description="Agente local de Brevare")
    parser.add_argument("--once", action="store_true", help="Procesa una tanda y termina.")
    parser.add_argument("--check", action="store_true", help="Valida MCP y lista herramientas.")
    args = parser.parse_args()

    config = Config.load()
    logging.basicConfig(
        level=getattr(logging, config.log_level, logging.INFO),
        format="%(asctime)s %(levelname)s %(name)s :: %(message)s",
    )

    try:
        config.validate()
    except ValueError as exc:
        logger.error("Configuración inválida: %s", exc)
        return 2

    mcp = McpClient(config.mcp_url, config.mcp_token)
    orchestrator = AgentOrchestrator(config, mcp, LlmRouter(config))

    try:
        orchestrator.bootstrap()
    except Exception as exc:  # noqa: BLE001
        logger.error("No se pudo inicializar el agente: %s", exc)
        return 3

    if args.check:
        logger.info("Conexión MCP OK en %s", config.mcp_url)
        return 0

    if args.once:
        processed = orchestrator.run_once()
        logger.info("Tanda completada: %d mensaje(s) procesado(s).", processed)
        return 0

    stop = _Stop()
    signal.signal(signal.SIGINT, stop.handler)
    signal.signal(signal.SIGTERM, stop.handler)

    backoff = 5
    logger.info("Agente en marcha (poll=%ss, modelo=%s).", config.poll_seconds, config.llm_primary)

    while not stop.stopped:
        try:
            processed = orchestrator.run_once()
            backoff = 5

            if processed == 0:
                time.sleep(config.poll_seconds)
        except Exception as exc:  # noqa: BLE001
            logger.error("Error en el ciclo del agente: %s. Reintento en %ss.", exc, backoff)
            time.sleep(backoff)
            backoff = min(backoff * 2, 60)

    logger.info("Agente detenido.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
