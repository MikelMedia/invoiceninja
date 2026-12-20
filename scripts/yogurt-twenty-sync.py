#!/usr/bin/env python3
"""Mikel Media — Yogurt -> TwentyCRM (-> Invoice Ninja AI Proposals) Mac Sync.

Reads finished meetings from local Yogurt via its official `yogurt-mcp` binary
and pushes matching meetings to https://invoice.mikel.media/api/v1/mikel/bridges/yogurt.

Matching rules (so personal/old meetings never spam TwentyCRM):
  - Meeting is inside a Yogurt folder matching: TwentyCRM, Clientes, CRM, Propuestas
  - OR title / myNotes contains: #crm, #twenty, #propuesta, #proposal

If the meeting is in a "Propuestas" folder OR contains #propuesta/#proposal,
`trigger_proposal=true` is sent so TwentyCRM's webhook automatically creates
an OmniRoute AI Quote in Invoice Ninja (Pending Approval).
"""

from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

YOGURT_MCP_BIN = "/Applications/Yogurt.app/Contents/Resources/bin/yogurt-mcp"
CONFIG_DIR = Path.home() / ".config" / "mikel-media"
ENV_FILE = CONFIG_DIR / "yogurt-sync.env"
STATE_FILE = CONFIG_DIR / "yogurt-sync-state.json"

SYNC_FOLDER_KEYWORDS = ("twentycrm", "twenty", "clientes", "clients", "crm", "propuestas", "proposals")
PROPOSAL_FOLDER_KEYWORDS = ("propuesta", "proposal", "cotiza")
SYNC_TAG_RE = re.compile(r"(#crm|#twenty|#propuesta|#proposal)\b", re.IGNORECASE)
PROPOSAL_TAG_RE = re.compile(r"(#propuesta|#proposal)\b", re.IGNORECASE)


def load_env() -> dict[str, str]:
    env = dict(os.environ)
    if ENV_FILE.exists():
        for line in ENV_FILE.read_text().splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            env.setdefault(k.strip(), v.strip().strip('"').strip("'"))
    return env


def load_state() -> dict[str, Any]:
    if STATE_FILE.exists():
        try:
            return json.loads(STATE_FILE.read_text())
        except json.JSONDecodeError:
            pass
    return {"synced": {}}


def save_state(state: dict[str, Any]) -> None:
    CONFIG_DIR.mkdir(parents=True, exist_ok=True)
    tmp = STATE_FILE.with_suffix(".tmp")
    tmp.write_text(json.dumps(state, indent=2, ensure_ascii=False))
    tmp.replace(STATE_FILE)


class YogurtMcpClient:
    def __init__(self, binary: str = YOGURT_MCP_BIN):
        self.binary = binary

    def call_batch(self, calls: list[tuple[str, dict[str, Any]]]) -> dict[int, Any]:
        if not Path(self.binary).exists():
            raise FileNotFoundError(f"Yogurt MCP binary not found at {self.binary}")

        proc = subprocess.Popen(
            [self.binary],
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
        )
        assert proc.stdin is not None

        messages: list[dict[str, Any]] = [
            {
                "jsonrpc": "2.0",
                "id": 0,
                "method": "initialize",
                "params": {
                    "protocolVersion": "2024-11-05",
                    "capabilities": {},
                    "clientInfo": {"name": "mikel-yogurt-sync", "version": "1.0.0"},
                },
            },
            {"jsonrpc": "2.0", "method": "notifications/initialized"},
        ]
        for idx, (tool_name, args) in enumerate(calls, start=1):
            messages.append(
                {
                    "jsonrpc": "2.0",
                    "id": idx,
                    "method": "tools/call",
                    "params": {"name": tool_name, "arguments": args},
                }
            )

        for msg in messages:
            proc.stdin.write(json.dumps(msg) + "\n")
        proc.stdin.flush()
        proc.stdin.close()

        stdout, stderr = proc.communicate(timeout=20)
        results: dict[int, Any] = {}
        for line in stdout.splitlines():
            line = line.strip()
            if not line:
                continue
            try:
                data = json.loads(line)
            except json.JSONDecodeError:
                continue
            req_id = data.get("id")
            if isinstance(req_id, int) and req_id >= 1:
                if "error" in data:
                    results[req_id] = {"_error": data["error"]}
                else:
                    content = data.get("result", {}).get("content", [])
                    text = content[0].get("text", "") if content else ""
                    try:
                        results[req_id] = json.loads(text)
                    except json.JSONDecodeError:
                        results[req_id] = text
        return results

    def list_meetings(self, limit: int = 30) -> list[dict[str, Any]]:
        res = self.call_batch([("list_meetings", {"limit": limit})]).get(1)
        return res if isinstance(res, list) else []

    def get_meeting(self, meeting_id: str) -> dict[str, Any] | None:
        res = self.call_batch([("get_meeting", {"id": meeting_id})]).get(1)
        return res if isinstance(res, dict) and "_error" not in res else None


def normalize_folders(raw_folders: Any) -> list[str]:
    names: list[str] = []
    if not isinstance(raw_folders, list):
        return names
    for item in raw_folders:
        if isinstance(item, str):
            names.append(item)
        elif isinstance(item, dict) and item.get("name"):
            names.append(str(item["name"]))
    return names


def should_sync_meeting(meeting: dict[str, Any], force: bool = False) -> tuple[bool, bool]:
    """Returns (should_sync, trigger_proposal)."""
    folders = normalize_folders(meeting.get("folders"))
    folders_lower = [f.lower() for f in folders]
    title = str(meeting.get("title") or "")
    my_notes = str(meeting.get("myNotes") or "")
    summary = str(meeting.get("summary") or "")
    combined = f"{title}\n{my_notes}"

    in_proposal_folder = any(any(k in fl for k in PROPOSAL_FOLDER_KEYWORDS) for fl in folders_lower)
    in_sync_folder = any(any(k in fl for k in SYNC_FOLDER_KEYWORDS) for fl in folders_lower)
    has_proposal_tag = bool(PROPOSAL_TAG_RE.search(combined))
    has_sync_tag = bool(SYNC_TAG_RE.search(combined))

    trigger_proposal = in_proposal_folder or has_proposal_tag
    if force:
        return True, trigger_proposal

    # Never sync unfinished/empty recordings
    if meeting.get("recording") is True:
        return False, False
    if not summary.strip() and not my_notes.strip():
        return False, False

    return (in_sync_folder or has_sync_tag), trigger_proposal


def push_to_bridge(bridge_url: str, secret: str, meeting: dict[str, Any], trigger_proposal: bool) -> dict[str, Any]:
    payload = {
        "meeting_id": str(meeting.get("id") or ""),
        "title": str(meeting.get("title") or "Reunión Yogurt"),
        "yogurt_link": str(meeting.get("link") or ""),
        "started_at": str(meeting.get("start") or ""),
        "attendees": meeting.get("attendees") or [],
        "folders": normalize_folders(meeting.get("folders")),
        "summary": str(meeting.get("summary") or ""),
        "my_notes": str(meeting.get("myNotes") or ""),
        "trigger_proposal": trigger_proposal,
    }

    req = urllib.request.Request(
        bridge_url,
        data=json.dumps(payload, ensure_ascii=False).encode("utf-8"),
        headers={
            "Content-Type": "application/json",
            "Accept": "application/json",
            "User-Agent": "MikelMedia-YogurtSync/1.0",
            "X-MIKEL-WEBHOOK-SECRET": secret,
        },
        method="POST",
    )
    with urllib.request.urlopen(req, timeout=30) as resp:
        return json.loads(resp.read().decode("utf-8"))


def main() -> int:
    parser = argparse.ArgumentParser(description="Sync Yogurt meetings to TwentyCRM / Invoice Ninja")
    parser.add_argument("--dry-run", action="store_true", help="Inspect matching meetings without sending")
    parser.add_argument("--limit", type=int, default=25, help="Max recent meetings to scan")
    parser.add_argument("--meeting-id", type=str, default="", help="Sync one specific Yogurt meeting ID")
    parser.add_argument("--propuesta", action="store_true", help="Force #propuesta trigger when using --meeting-id")
    args = parser.parse_args()

    env = load_env()
    bridge_url = env.get("MIKEL_YOGURT_BRIDGE_URL", "https://invoice.mikel.media/api/v1/mikel/bridges/yogurt").strip()
    secret = env.get("MIKEL_WEBHOOK_SECRET", "").strip()
    if not secret and not args.dry_run:
        print("[yogurt-sync] Missing MIKEL_WEBHOOK_SECRET in ~/.config/mikel-media/yogurt-sync.env", file=sys.stderr)
        return 1

    client = YogurtMcpClient()
    state = load_state()
    synced = state.setdefault("synced", {})

    candidate_ids: list[str] = []
    if args.meeting_id:
        candidate_ids = [args.meeting_id]
    else:
        try:
            meetings = client.list_meetings(limit=args.limit)
        except Exception as exc:
            # Yogurt app might be closed — exit quietly for LaunchAgent
            print(f"[yogurt-sync] Yogurt not reachable ({exc}); skipping run.")
            return 0
        for m in meetings:
            mid = str(m.get("id") or "")
            if not mid or mid in synced:
                continue
            if m.get("recording") is True:
                continue
            candidate_ids.append(mid)

    synced_count = 0
    for mid in candidate_ids:
        detail = client.get_meeting(mid)
        if not detail:
            continue

        ok, trigger_proposal = should_sync_meeting(detail, force=bool(args.meeting_id))
        if args.propuesta:
            trigger_proposal = True

        if not ok:
            continue

        title = detail.get("title", "Untitled")
        if args.dry_run:
            print(f"[dry-run] WOULD SYNC: {mid} | {title} | trigger_proposal={trigger_proposal}")
            continue

        try:
            resp = push_to_bridge(bridge_url, secret, detail, trigger_proposal)
            synced[mid] = {
                "title": title,
                "synced_at": datetime.now(timezone.utc).isoformat(),
                "note_id": resp.get("note_id"),
                "proposal_tagged": resp.get("proposal_tagged"),
            }
            save_state(state)
            synced_count += 1
            print(f"[yogurt-sync] Synced {mid} ({title}) -> Twenty note={resp.get('note_id')} proposal={resp.get('proposal_tagged')}")
        except urllib.error.HTTPError as exc:
            body = exc.read().decode("utf-8", "replace")[:300]
            print(f"[yogurt-sync] HTTP {exc.code} syncing {mid}: {body}", file=sys.stderr)
        except Exception as exc:
            print(f"[yogurt-sync] Error syncing {mid}: {exc}", file=sys.stderr)

    if synced_count == 0 and not args.dry_run:
        print("[yogurt-sync] Checked Yogurt — no new matching meetings.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
