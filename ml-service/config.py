"""Konfiguracja mikroserwisu ML (czyta zmienne z głównego pliku .env repozytorium)."""

from __future__ import annotations

import os
from dataclasses import dataclass
from pathlib import Path

from dotenv import load_dotenv

SERVICE_DIR = Path(__file__).resolve().parent
REPO_ROOT = SERVICE_DIR.parent
ENV_FILE = Path(os.getenv("ENV_FILE", str(REPO_ROOT / ".env")))

load_dotenv(ENV_FILE)


@dataclass(frozen=True)
class Settings:
    db_host: str = os.getenv("DB_HOST", "127.0.0.1")
    db_port: int = int((os.getenv("DB_PORT") or "").strip() or "3306")
    db_name: str = os.getenv("DB_NAME", "moviematch")
    db_user: str = os.getenv("DB_USER", "moviematch_user")
    db_password: str = os.getenv("DB_PASSWORD", "")
    embeddings_path: Path = Path(
        os.getenv("ML_EMBEDDINGS_PATH", str(SERVICE_DIR / "data" / "embeddings.npz"))
    )
    ml_host: str = os.getenv("ML_HOST", "127.0.0.1")
    ml_port: int = int((os.getenv("ML_PORT") or "").strip() or "8001")
    model_name: str = os.getenv("ML_MODEL_NAME", "all-MiniLM-L6-v2")


settings = Settings()
