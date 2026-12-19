#!/usr/bin/env python3
"""Execute a queued job using its authenticated server-side payload."""
import hashlib,hmac,json,os,re,sys,time,traceback,uuid,wave
from datetime import date
from pathlib import Path
from urllib.request import Request,urlopen
from urllib.error import HTTPError,URLError
BASE=os.environ.get("CF_API_BASE_URL","https://factory.ivanfirst.ru").rstrip("/")
SECRET=os.environ.get("CF_WEBHOOK_SECRET","")
def signed_get(path):
    if not SECRET: raise RuntimeError("CF_WEBHOOK_SECRET is not configured")
    ts=str(int(time.time())); sig=hmac.new(SECRET.encode(),f"{ts}\nGET\n{path}\n".encode(),hashlib.sha256).hexdigest()
    req=Request(BASE+path,headers={"Accept":"application/json","X-CF-TIMESTAMP":ts,"X-CF-SIGNATURE":sig})
    try:
        with urlopen(req,timeout=30) as r: return json.loads(r.read())
    except HTTPError as e: raise RuntimeError(f"Worker payload API HTTP {e.code}: {e.read(1000).decode(errors='replace')}") from e
    except URLError as e: raise RuntimeError(f"Worker payload API connection failed: {e}") from e
def upload_video(job_id, video_path):
    """Stream the finished MP4 to private Beget storage using a body-bound HMAC."""
    from urllib.parse import urlsplit
    import http.client
    if not SECRET: raise RuntimeError("CF_WEBHOOK_SECRET is not configured")
    path=f"/api/v1/worker/jobs/{job_id}/asset"
    digest=hashlib.sha256()
    with open(video_path,"rb") as f:
        for chunk in iter(lambda:f.read(1024*1024),b""): digest.update(chunk)
    sha=digest.hexdigest(); ts=str(int(time.time()))
    canonical=f"{ts}\\nPOST\\n{path}\\n{sha}\\n"
    sig=hmac.new(SECRET.encode(),canonical.encode(),hashlib.sha256).hexdigest()
    parsed=urlsplit(BASE)
    conn=(http.client.HTTPSConnection(parsed.hostname,parsed.port or 443,timeout=120)
          if parsed.scheme=="https" else http.client.HTTPConnection(parsed.hostname,parsed.port or 80,timeout=120))
    try:
        conn.putrequest("POST",path)
        conn.putheader("Content-Type","video/mp4")
        conn.putheader("Content-Length",str(Path(video_path).stat().st_size))
        conn.putheader("X-CF-TIMESTAMP",ts); conn.putheader("X-CF-SHA256",sha); conn.putheader("X-CF-SIGNATURE",sig)
        conn.endheaders()
        with open(video_path,"rb") as f:
            for chunk in iter(lambda:f.read(1024*1024),b""): conn.send(chunk)
        response=conn.getresponse(); raw=response.read(4000)
        if not 200<=response.status<300:
            raise RuntimeError(f"Private video upload failed: HTTP {response.status}: {raw.decode(errors='replace')}")
        payload=json.loads(raw)
        if not payload.get("ok") or not isinstance(payload.get("asset"),dict):
            raise RuntimeError("Private video upload returned an invalid response")
        return payload["asset"]
    finally:
        conn.close()

def callback(job_id,status,result=None,error=None):
    event={"event_id":str(uuid.uuid4()),"job_id":job_id,"status":status,"result":result,"error":error,
      "github_run_id":int(os.getenv("GITHUB_RUN_ID","0") or 0),
      "github_run_url":f"{os.getenv('GITHUB_SERVER_URL','https://github.com')}/{os.getenv('GITHUB_REPOSITORY','')}/actions/runs/{os.getenv('GITHUB_RUN_ID','')}"}
    raw=json.dumps(event,ensure_ascii=False,separators=(",",":")).encode()
    sig=hmac.new(SECRET.encode(),raw,hashlib.sha256).hexdigest()
    req=Request(BASE+"/api/v1/webhooks/github",data=raw,method="POST",headers={"Content-Type":"application/json","X-CF-SIGNATURE":sig})
    with urlopen(req,timeout=30) as r:
        if not 200<=r.status<300: raise RuntimeError(f"Callback HTTP {r.status}")
        r.read()
def main():
    job_id=os.getenv("CF_JOB_ID","").strip().lower()
    if not re.fullmatch(r"[a-f0-9-]{36}",job_id): raise ValueError("CF_JOB_ID must be UUID")
    try:
        callback(job_id,"running")
        response=signed_get(f"/api/v1/worker/jobs/{job_id}")
        p=response.get("payload") if isinstance(response,dict) and response.get("ok") else None
        if not isinstance(p,dict): raise RuntimeError("Invalid worker payload response")
        job,project=p.get("job") or {},p.get("project") or {}; data=job.get("input") or {}; cfg=project.get("config")
        if str(job.get("id","")).lower()!=job_id: raise RuntimeError("API returned a different job")
        if not isinstance(cfg,dict) or not cfg: raise RuntimeError("Project config_json is empty")
        slug=str(project.get("slug",""))
        if not re.fullmatch(r"[A-Za-z0-9_-]{1,80}",slug): raise RuntimeError("Invalid project slug")
        days=max(1,min(30,int(data.get("days") or 1)))
        if days != 1: raise ValueError("This workflow currently generates one video per job; set days=1")
        content=str(data.get("content_type") or "shorts").lower(); orient=str(job.get("format") or "").upper()
        if content=="ad": fmt="ad"
        elif content in {"short","shorts"} and orient=="VERTICAL": fmt="shorts"
        elif content in {"long_form","longform","video"} and orient=="HORIZONTAL": fmt="long_form"
        else: raise ValueError(f"Incompatible content_type={content} and format={orient}")
        target=str(data.get("target_date") or date.today().isoformat()); date.fromisoformat(target)
        from core.utils.config_loader import ProjectConfig
        from core.generators import script_generator,tts_generator,video_renderer
        project_folder=str((cfg.get("project") or {}).get("folder") or "")
        if not re.fullmatch(r"[A-Za-z0-9_-]{1,80}",project_folder): raise RuntimeError("Project config must specify a valid project.folder matching a repository folder")
        if not (Path("projects")/project_folder).is_dir(): raise RuntimeError(f"Project prompt folder does not exist: projects/{project_folder}")
        config=ProjectConfig.from_dict(cfg)
        config._data.setdefault("generation",{}).setdefault("job_context",{}).update({"topic":str(data.get("topic") or "")[:500],"days":max(1,min(30,int(data.get("days") or 1))),"options":data.get("options") or {}})
        key=os.getenv("GOOGLE_AI_API_KEY","")
        if not key: raise RuntimeError("GOOGLE_AI_API_KEY is not configured")
        if fmt=="shorts": script=script_generator.generate_short(config=config,target_date=target,api_key=key)
        elif fmt=="long_form": script=script_generator.generate_long_form(config=config,target_date=target,api_key=key)
        else: script=script_generator.generate_ad(config=config,target_date=target,api_key=key)
        audio=tts_generator.synthesize(config=config,script=script,mode=fmt,api_key=key); tracks=audio.get("blocks") or {}
        if not tracks: raise RuntimeError("TTS returned no audio tracks")
        for name,path in tracks.items():
            path=Path(path)
            if not path.is_file() or path.stat().st_size<64: raise RuntimeError(f"Audio track {name} is missing")
            with wave.open(str(path),"rb") as w:
                if not any(w.readframes(min(w.getnframes(),w.getframerate()*5))): raise RuntimeError(f"Audio track {name} is silent")
        video=Path(video_renderer.render(config=config,script=script,audio_map=audio,mode=fmt))
        if not video.is_file() or video.stat().st_size==0: raise RuntimeError("Renderer produced no video")
        asset=upload_video(job_id,video)
        result={"project_slug":slug,"content_format":fmt,"orientation":orient,"date":target,"video_path":video.resolve().relative_to(Path.cwd().resolve()).as_posix(),"video_filename":video.name,"video_size_bytes":video.stat().st_size,"asset":asset}
        Path("job-result.json").write_text(json.dumps(result,ensure_ascii=False,indent=2),encoding="utf-8")
        callback(job_id,"succeeded",result=result); print(json.dumps(result,ensure_ascii=False)); return 0
    except Exception as e:
        traceback.print_exc()
        try: callback(job_id,"failed",error=f"{type(e).__name__}: {e}")
        except Exception: traceback.print_exc()
        return 1
if __name__=="__main__": sys.exit(main())
