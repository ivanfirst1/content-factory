#!/usr/bin/env python3
"""Run one Content Factory video job and report its state to the PHP API."""
import hashlib, hmac, json, os, re, sys, traceback, uuid
from datetime import date
from pathlib import Path
from urllib.request import Request, urlopen

CALLBACK_URL = "https://factory.ivanfirst.ru/api/v1/webhooks/github"
ALLOWED_FORMATS = {"shorts", "long_form", "ad"}

def callback(job_id, status, result=None, error=None):
    secret = os.environ.get("CF_WEBHOOK_SECRET", "")
    if not secret:
        raise RuntimeError("CF_WEBHOOK_SECRET is not configured.")
    event = {
        "event_id": str(uuid.uuid4()), "job_id": job_id, "status": status,
        "result": result, "error": error,
        "github_run_id": int(os.environ.get("GITHUB_RUN_ID", "0") or 0),
        "github_run_url": (
            f"{os.environ.get('GITHUB_SERVER_URL', 'https://github.com')}/"
            f"{os.environ.get('GITHUB_REPOSITORY', '')}/actions/runs/"
            f"{os.environ.get('GITHUB_RUN_ID', '')}"
        ),
    }
    raw = json.dumps(event, ensure_ascii=False, separators=(",", ":")).encode()
    signature = hmac.new(secret.encode(), raw, hashlib.sha256).hexdigest()
    req = Request(CALLBACK_URL, data=raw, method="POST", headers={
        "Content-Type": "application/json", "X-CF-SIGNATURE": signature,
        "User-Agent": "IvanFirst-ContentFactory-GitHubActions"
    })
    with urlopen(req, timeout=30) as response:
        if not 200 <= response.status < 300:
            raise RuntimeError(f"Callback HTTP {response.status}")
        response.read()

def main():
    job_id = os.environ.get("CF_JOB_ID", "").strip().lower()
    project = os.environ.get("CF_PROJECT", "").strip()
    fmt = os.environ.get("CF_FORMAT", "shorts").strip()
    target_date = os.environ.get("CF_DATE", "").strip() or date.today().isoformat()
    if not re.fullmatch(r"[a-f0-9-]{36}", job_id): raise ValueError("CF_JOB_ID must be UUID.")
    if not re.fullmatch(r"[A-Za-z0-9_-]{1,80}", project): raise ValueError("Invalid project slug.")
    if fmt not in ALLOWED_FORMATS: raise ValueError("Unsupported format.")
    date.fromisoformat(target_date)

    try:
        callback(job_id, "running")
        from core.utils.config_loader import ProjectConfig
        from core.generators import script_generator, tts_generator, video_renderer
        config_path = Path("projects") / project / "config.yaml"
        if not config_path.is_file(): raise FileNotFoundError(f"Project config not found: {config_path}")
        config = ProjectConfig.load(str(config_path))
        api_key = os.environ.get("GOOGLE_AI_API_KEY", "")
        if not api_key: raise RuntimeError("GOOGLE_AI_API_KEY is not configured.")
        if fmt == "shorts":
            script = script_generator.generate_short(config=config, target_date=target_date, api_key=api_key)
        elif fmt == "long_form":
            script = script_generator.generate_long_form(config=config, target_date=target_date, api_key=api_key)
        else:
            script = script_generator.generate_ad(config=config, target_date=target_date, api_key=api_key)
        audio_map = tts_generator.synthesize(config=config, script=script, mode=fmt, api_key=api_key)
        video_path = Path(video_renderer.render(config=config, script=script, audio_map=audio_map, mode=fmt))
        if not video_path.is_file() or video_path.stat().st_size == 0:
            raise RuntimeError("Renderer did not produce a non-empty video.")
        relative = video_path.resolve().relative_to(Path.cwd().resolve()).as_posix()
        result = {"project": project, "format": fmt, "date": target_date,
                  "video_path": relative, "video_filename": video_path.name,
                  "video_size_bytes": video_path.stat().st_size}
        Path("job-result.json").write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
        callback(job_id, "succeeded", result=result)
        print(json.dumps(result, ensure_ascii=False))
        return 0
    except Exception as exc:
        traceback.print_exc()
        try: callback(job_id, "failed", error=f"{type(exc).__name__}: {exc}")
        except Exception: traceback.print_exc()
        return 1

if __name__ == "__main__":
    sys.exit(main())
