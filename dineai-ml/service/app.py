"""
DineAI AI inference service (FastAPI).

    cd dineai-ml
    venv\\Scripts\\python -m uvicorn service.app:app --host 127.0.0.1 --port 8010

Endpoints
    GET  /health    model status (200 when the model is loaded, 503 otherwise)
    POST /predict   intent only
    POST /analyze   intent + entities + language + follow-up signals

Only Laravel calls this service. It listens on 127.0.0.1, and when DINEAI_AI_TOKEN is
set every POST must send the same value in the X-DineAI-Token header.
"""

from __future__ import annotations

import hmac
import logging
import os
import time
from contextlib import asynccontextmanager

from fastapi import FastAPI, Request
from fastapi.exceptions import RequestValidationError
from fastapi.responses import JSONResponse
from pydantic import BaseModel, Field

try:  # pydantic 2
    from pydantic import field_validator as _validator

    def message_validator(fn):
        return _validator("message")(classmethod(fn))
except ImportError:  # pydantic 1 (what pip resolved for this venv)
    from pydantic import validator as _validator

    def message_validator(fn):
        return _validator("message", allow_reuse=True)(fn)

from service.analyzer import IntentAnalyzer, ModelUnavailable

log = logging.getLogger("dineai.ai")
state: dict = {"analyzer": None, "error": None}


@asynccontextmanager
async def lifespan(_: FastAPI):
    state.update(analyzer=None, error=None)  # never keep a model from an earlier start
    try:
        state["analyzer"] = IntentAnalyzer()
        log.info("DineAI model loaded: %s", state["analyzer"].info()["model_file"])
    except ModelUnavailable as error:
        # Keep serving so /health can report the problem instead of the process dying.
        state["error"] = str(error)
        log.error("DineAI model unavailable: %s", error)
    yield


app = FastAPI(title="DineAI AI service", version="2.0", lifespan=lifespan, docs_url=None, redoc_url=None)


class MessageIn(BaseModel):
    message: str = Field(min_length=1, max_length=500)
    conversation_id: str | None = Field(default=None, max_length=64)

    @message_validator
    def not_blank(cls, value: str) -> str:
        if not value.strip():
            raise ValueError("message must not be blank")
        return value


def fail(status: int, code: str, detail: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"success": False, "error": code, "detail": detail})


@app.exception_handler(RequestValidationError)
async def validation_error(_: Request, exc: RequestValidationError):
    return fail(422, "invalid_request", "; ".join(str(e.get("msg")) for e in exc.errors()))


@app.exception_handler(Exception)
async def unexpected_error(_: Request, exc: Exception):
    log.exception("Unhandled error")
    return fail(500, "internal_error", "The AI service could not process the message.")


@app.middleware("http")
async def require_token(request: Request, call_next):
    token = os.environ.get("DINEAI_AI_TOKEN", "")
    if request.method == "POST" and token:
        sent = request.headers.get("x-dineai-token", "")
        if not hmac.compare_digest(sent, token):
            return fail(401, "unauthorized", "Missing or invalid X-DineAI-Token.")
    return await call_next(request)


def analyzer() -> IntentAnalyzer | JSONResponse:
    if state["analyzer"] is None:
        return fail(503, "model_unavailable", state["error"] or "The model is not loaded.")
    return state["analyzer"]


@app.get("/health")
def health():
    current = state["analyzer"]
    if current is None:
        return JSONResponse(status_code=503, content={"success": False, "status": "unavailable", "error": state["error"]})
    return {"success": True, "status": "ok", "uptime_s": round(time.time() - current.loaded_at, 1), **current.info()}


@app.post("/predict")
def predict(body: MessageIn):
    current = analyzer()
    if isinstance(current, JSONResponse):
        return current
    return {"success": True, **current.predict(body.message)}


@app.post("/analyze")
def analyze(body: MessageIn):
    current = analyzer()
    if isinstance(current, JSONResponse):
        return current
    return {"success": True, "conversation_id": body.conversation_id, **current.analyze(body.message)}
