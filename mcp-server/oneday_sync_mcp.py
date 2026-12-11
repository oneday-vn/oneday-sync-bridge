#!/usr/bin/env python3
"""
OneDay Sync Bridge — Local-to-Live WordPress Sync CLI & Stdio MCP Server.
Zero third-party Python dependencies required.
Reads configuration from ONEDAY_SYNC_CONFIG env var or ./.oneday_sync.json.
"""

import argparse
import base64
import hashlib
import json
import os
import sys
import urllib.error
import urllib.request
from pathlib import Path


def get_config_path() -> Path:
    env_path = os.environ.get("ONEDAY_SYNC_CONFIG")
    if env_path:
        return Path(env_path)
    return Path.cwd() / ".oneday_sync.json"


def load_config() -> dict:
    cfg_path = get_config_path()
    if not cfg_path.exists():
        raise RuntimeError(
            f"Missing config file: {cfg_path}. Copy .oneday_sync.example.json to .oneday_sync.json."
        )
    cfg = json.loads(cfg_path.read_text(encoding="utf-8"))
    if not cfg.get("site_url") or not cfg.get("token"):
        raise RuntimeError("Config must contain 'site_url' and 'token'.")
    return cfg


def api_call(method: str, endpoint: str, payload: dict = None) -> dict:
    cfg = load_config()
    url = cfg["site_url"].rstrip("/") + "/wp-json/oneday-sync/v1" + endpoint
    headers = {
        "X-Oneday-Token": cfg["token"],
        "Accept": "application/json",
    }
    data = None
    if payload is not None:
        headers["Content-Type"] = "application/json"
        data = json.dumps(payload).encode("utf-8")

    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=30) as resp:
            return json.loads(resp.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        body = e.read().decode("utf-8", errors="replace")
        raise RuntimeError(f"HTTP {e.code} on {endpoint}: {body}")


def md5_file(path: Path) -> str:
    h = hashlib.md5()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def collect_local_theme_and_root(cfg: dict) -> dict:
    local_wp_root = Path(cfg.get("local_wp_root", "."))
    theme_slug = cfg.get("theme_slug", "flatsome-child")
    files = {}
    theme_dir = local_wp_root / "wp-content" / "themes" / theme_slug
    if theme_dir.is_dir():
        for p in theme_dir.rglob("*"):
            if p.is_file():
                rel = f"wp-content/themes/{theme_slug}/" + p.relative_to(theme_dir).as_posix()
                files[rel] = p
    for root_name in ("llms.txt", "llms-full.txt", "manifest.json"):
        rp = local_wp_root / root_name
        if rp.is_file():
            files[root_name] = rp
    return files


def cmd_status() -> dict:
    cfg = load_config()
    remote = api_call("GET", "/status")
    remote_files = remote.get("files", {})
    local_files = collect_local_theme_and_root(cfg)
    changed = [rel for rel, lp in sorted(local_files.items()) if remote_files.get(rel) != md5_file(lp)]
    return {
        "remote_wp": remote.get("wp_version"),
        "remote_php": remote.get("php_version"),
        "theme_slug": remote.get("theme_slug"),
        "local_tracked": len(local_files),
        "changed_or_new": changed,
    }


def push_single_file(rel: str, local_path: Path) -> dict:
    raw = local_path.read_bytes()
    return api_call("POST", "/file", {
        "path": rel,
        "content_base64": base64.b64encode(raw).decode("ascii"),
        "sha256": hashlib.sha256(raw).hexdigest(),
    })


def cmd_push_theme_and_llms(force_all: bool = False) -> dict:
    cfg = load_config()
    remote_files = {} if force_all else api_call("GET", "/status").get("files", {})
    local_files = collect_local_theme_and_root(cfg)
    pushed = []
    for rel, lp in sorted(local_files.items()):
        if force_all or remote_files.get(rel) != md5_file(lp):
            res = push_single_file(rel, lp)
            pushed.append({"path": rel, "bytes": res.get("bytes")})
    if pushed:
        api_call("POST", "/flush", {})
    return {"pushed_count": len(pushed), "pushed": pushed}


def cmd_push_uploads(subdir: str = "2026") -> dict:
    cfg = load_config()
    local_wp_root = Path(cfg.get("local_wp_root", "."))
    base = local_wp_root / "wp-content" / "uploads" / subdir
    if not base.exists():
        return {"pushed_count": 0, "note": f"{base} not found"}
    pushed = []
    for p in base.rglob("*"):
        if p.is_file():
            rel = "wp-content/uploads/" + p.relative_to(local_wp_root / "wp-content" / "uploads").as_posix()
            push_single_file(rel, p)
            pushed.append(rel)
    return {"pushed_count": len(pushed), "files": pushed[:50]}


def cmd_sync_content(args_dict: dict) -> dict:
    cfg = load_config()
    if "local_urls" not in args_dict and cfg.get("local_urls"):
        args_dict = dict(args_dict, local_urls=cfg["local_urls"])
    return api_call("POST", "/content", args_dict)


TOOLS = [
    {
        "name": "oneday_sync_status",
        "description": "Check live WordPress connection and list theme/llms files that differ from local.",
        "inputSchema": {"type": "object", "properties": {}},
    },
    {
        "name": "oneday_push_theme_and_llms",
        "description": "Push changed files in the active child theme, llms.txt, llms-full.txt, and manifest.json to live WordPress and flush rewrite rules.",
        "inputSchema": {
            "type": "object",
            "properties": {"force_all": {"type": "boolean", "default": False}},
        },
    },
    {
        "name": "oneday_push_uploads",
        "description": "Push local wp-content/uploads/<subdir> files to live WordPress.",
        "inputSchema": {
            "type": "object",
            "properties": {"subdir": {"type": "string", "default": "2026"}},
        },
    },
    {
        "name": "oneday_sync_page_or_post",
        "description": "Create or update a WordPress page or post with Yoast SEO meta, Polylang language, and featured image.",
        "inputSchema": {
            "type": "object",
            "required": ["post_type", "slug", "title"],
            "properties": {
                "post_type": {"type": "string", "enum": ["post", "page"]},
                "slug": {"type": "string"},
                "title": {"type": "string"},
                "content": {"type": "string", "default": ""},
                "excerpt": {"type": "string", "default": ""},
                "status": {"type": "string", "enum": ["draft", "publish"], "default": "draft"},
                "parent_slug": {"type": "string", "default": ""},
                "page_template": {"type": "string", "default": "default"},
                "categories": {"type": "array", "items": {"type": "string"}},
                "yoast_title": {"type": "string"},
                "yoast_desc": {"type": "string"},
                "featured_path": {"type": "string"},
                "lang": {"type": "string", "default": "vi"},
            },
        },
    },
]


def run_mcp():
    for line in sys.stdin:
        line = line.strip()
        if not line:
            continue
        req = json.loads(line)
        rid = req.get("id")
        method = req.get("method")
        if method == "initialize":
            resp = {
                "jsonrpc": "2.0",
                "id": rid,
                "result": {
                    "protocolVersion": "2024-11-05",
                    "capabilities": {"tools": {}},
                    "serverInfo": {"name": "oneday-sync-bridge", "version": "1.0.0"},
                },
            }
        elif method == "notifications/initialized":
            continue
        elif method == "tools/list":
            resp = {"jsonrpc": "2.0", "id": rid, "result": {"tools": TOOLS}}
        elif method == "tools/call":
            params = req.get("params", {})
            tname = params.get("name")
            targs = params.get("arguments") or {}
            try:
                if tname == "oneday_sync_status":
                    out = cmd_status()
                elif tname == "oneday_push_theme_and_llms":
                    out = cmd_push_theme_and_llms(bool(targs.get("force_all", False)))
                elif tname == "oneday_push_uploads":
                    out = cmd_push_uploads(str(targs.get("subdir", "2026")))
                elif tname == "oneday_sync_page_or_post":
                    out = cmd_sync_content(targs)
                else:
                    raise RuntimeError(f"Unknown tool: {tname}")
                resp = {
                    "jsonrpc": "2.0",
                    "id": rid,
                    "result": {"content": [{"type": "text", "text": json.dumps(out, ensure_ascii=False, indent=2)}]},
                }
            except Exception as ex:
                resp = {
                    "jsonrpc": "2.0",
                    "id": rid,
                    "result": {"isError": True, "content": [{"type": "text", "text": str(ex)}]},
                }
        else:
            resp = {"jsonrpc": "2.0", "id": rid, "error": {"code": -32601, "message": "Method not found"}}
        sys.stdout.write(json.dumps(resp) + "\n")
        sys.stdout.flush()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description="OneDay Sync Bridge CLI & MCP Server")
    parser.add_argument("--mcp", action="store_true", help="Run as stdio MCP server")
    parser.add_argument("action", nargs="?", choices=["status", "push-theme", "push-uploads"])
    parser.add_argument("--force", action="store_true")
    parser.add_argument("--subdir", default="2026")
    args = parser.parse_args()
    if args.mcp:
        run_mcp()
    elif args.action == "status":
        print(json.dumps(cmd_status(), ensure_ascii=False, indent=2))
    elif args.action == "push-theme":
        print(json.dumps(cmd_push_theme_and_llms(args.force), ensure_ascii=False, indent=2))
    elif args.action == "push-uploads":
        print(json.dumps(cmd_push_uploads(args.subdir), ensure_ascii=False, indent=2))
    else:
        parser.print_help()
