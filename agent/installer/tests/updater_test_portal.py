"""Loopback HTTPS portal for the installed updater proof. Records only public test facts."""
import hashlib
import http.server
import json
import math
import os
from pathlib import Path
import secrets
import ssl
import sys
import threading
import time
from urllib.parse import urlsplit

root = Path(sys.argv[1])
token = os.environ.get("MP_UPDATER_FIXTURE_TOKEN") or secrets.token_hex(32)
lock = threading.Lock()
refused_fingerprint = None
assets = json.loads((root / "media.json").read_text(encoding="utf-8-sig"))


def phase():
    return (root / "phase").read_text(encoding="ascii").strip()


def record(stage, kind, **facts):
    with lock, (root / "events.jsonl").open("a", encoding="utf-8") as stream:
        stream.write(json.dumps(dict(phase=stage, kind=kind, at=time.time(), **facts)) + "\n")


def asset_for(stage):
    if stage == "old_update":
        return "baseline"
    if stage in ("interrupt", "upgrade", "legacy"):
        return "good"
    if stage in ("other", "unsigned", "rollback"):
        return stage
    return None


class Portal(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def parse_request(self):
        if not super().parse_request():
            return False
        self.stage = phase()
        if self.stage == "park":
            # Count every request, including unknown paths, methods and rejected heartbeats.
            op = {("POST", "/api/enroll.php"): "enroll", ("POST", "/api/heartbeat.php"): "heartbeat"}.get(
                (self.command, urlsplit(self.path).path), "other")
            record(self.stage, "request", op=op)
        return True

    def reply(self, status, body, **headers):
        data = json.dumps(body, separators=(",", ":")).encode()
        self.send_response(status)
        for name, value in headers.items():
            self.send_header(name, value)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_POST(self):
        global refused_fingerprint
        size = int(self.headers.get("Content-Length", 0))
        if not 0 < size <= 2**20:
            return self.reply(413, {})
        body = json.loads(self.rfile.read(size))
        stage = self.stage
        path = urlsplit(self.path).path
        if path == "/api/enroll.php":
            key_hash = hashlib.sha256(body.get("enrollment_key", "").encode()).digest()
            changed = refused_fingerprint is not None and key_hash != refused_fingerprint
            record(stage, "enroll", aware=body.get("enroll_stop") == 1, changed=changed,
                   uid=body.get("agent_uid"), version=body.get("agent_version"))
            if stage == "park":
                return self.reply(200, {"ok": True, "token": "", "heartbeat_secs": 259200})
            if stage == "stop":
                refused_fingerprint = key_hash
                return self.reply(410, {}, **{"Retry-After": "259200"})
            return self.reply(200, {"ok": True, "token": token, "heartbeat_secs": 30})
        if stage == "park" or self.headers.get("Authorization") != "Bearer " + token:
            return self.reply(401, {})
        if path == "/api/heartbeat.php":
            version = body.get("agent_version")
            record(stage, "heartbeat", version=version)
            result = {"ok": True, "pending_jobs": 0}
            name = asset_for(stage)
            if name and (stage != "old_update" or version == "1.28.0"):
                media = assets[name]
                package = media["package"]
                url = ("https://127.0.0.1:" + str(self.server.server_port) + "/api/agent_update.php?catalog="
                       + package["catalog_sha256"] + "&layout=embedded&variant=lite&module=core")
                offer = dict(target_version=media["target"], sha256=media["sha256"], url=url, variant="lite")
                if stage == "legacy":
                    offer["target_version"] = media["legacy_target"]
                else:
                    offer.update(package=package, authenticode=media["authenticode"])
                result["update"] = offer
            return self.reply(200, result)
        return self.reply(200, {"ok": True, "state": "idle", "jobs": []})

    def do_GET(self):
        stage = self.stage
        if urlsplit(self.path).path != "/api/agent_update.php":
            return self.reply(404, {})
        name = asset_for(stage)
        record(stage, "download", authorized=self.headers.get("Authorization") == "Bearer " + token)
        if self.headers.get("Authorization") != "Bearer " + token or name is None:
            return self.reply(403, {})
        path = root / assets[name]["file"]
        size = path.stat().st_size
        self.send_response(200)
        self.send_header("Content-Length", str(size))
        self.end_headers()
        slow = stage in ("interrupt", "upgrade")
        block = math.ceil(size / 200) if slow else 256 * 1024
        try:
            with path.open("rb") as stream:
                while chunk := stream.read(block):
                    self.wfile.write(chunk)
                    self.wfile.flush()
                    sent = stream.tell()
                    if stage == "interrupt" and sent == len(chunk) and sent < size:
                        record(stage, "partial", bytes=sent, total=size)
                    if slow and sent < size:
                        time.sleep(1)
            record(stage, "download_end")
        except (OSError, ssl.SSLError):
            record(stage, "disconnected")


server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Portal)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(root / "tls.pem", root / "tls-key.pem")
server.socket = context.wrap_socket(server.socket, server_side=True)
(root / "port.tmp").write_text(str(server.server_port), encoding="ascii")
os.replace(root / "port.tmp", root / "port")
server.serve_forever()
