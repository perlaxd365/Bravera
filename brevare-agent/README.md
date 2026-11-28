# Brevare AI Manager — Agente local (Fase 4)

Este proceso corre en tu laptop. No recibe webhooks ni abre puertos: hace
polling por HTTPS al puente MCP de Brevara (`https://brevare.com/mcp`), razona
con Qwen (Ollama) o DeepSeek, ejecuta herramientas y responde por WhatsApp.

## Requisitos

- Python 3.11 o superior.
- Ollama instalado y con un modelo Qwen:
  ```powershell
  ollama pull qwen2.5:7b-instruct
  ollama serve
  ```
- Token MCP de producción (`MCP_ACCESS_TOKEN` de Brevara, 32+ caracteres).
- Opcional: `DEEPSEEK_API_KEY` como respaldo/alternativa remota.

## Instalación

```powershell
cd C:\laragon_nuevo\www\Bravera\brevare-agent
python -m venv .venv
.\.venv\Scripts\Activate.ps1
pip install -r requirements.txt
Copy-Item .env.example .env
# editar .env con BREVARE_MCP_TOKEN y demás valores
```

## Uso

```powershell
.\.venv\Scripts\Activate.ps1
python run_agent.py --check   # valida MCP y lista herramientas
python run_agent.py --once    # procesa una tanda y sale
python run_agent.py           # bucle continuo
```

Para que arranque con Windows, crea una tarea programada que ejecute
`.\.venv\Scripts\python.exe run_agent.py` en el directorio del agente.

## Qué hace cada ciclo

1. Envía `wa_heartbeat` (marca presencia; habilita el modo degradado).
2. Reclama hasta `AGENT_MAX_MESSAGES` mensajes con `wa_pull_messages`.
3. Arma el contexto: sistema + memoria + historial + mensaje actual.
4. Llama al modelo; si pide herramientas, las ejecuta por MCP y continúa.
5. Envía la respuesta final con `wa_reply`, marca leído y cierra con
   `wa_complete_run` (modelo, tokens, costo, latencia).
6. Si algo falla, `wa_fail_run` devuelve el trabajo a la cola.

## Seguridad

- El LLM solo puede invocar herramientas de lectura y memoria; las de riesgo
  `sensitive` quedan bloqueadas.
- `wa_reply`, `wa_pull_messages`, `wa_complete_run` y `wa_fail_run` los controla
  el orquestador, no el modelo.
- Los precios, stock y pagos siempre salen de Laravel; el modelo no calcula
  dinero ni confirma pagos por su cuenta.
