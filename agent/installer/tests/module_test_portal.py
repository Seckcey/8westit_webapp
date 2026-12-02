"""Loopback HTTPS fixture for the installed Windows service. Never issues a device action."""
import http.server
import json
import pathlib
import secrets
import socket
import ssl
import struct
import sys
import threading
import time
import urllib.parse

root, execution, computer_use = map(pathlib.Path, sys.argv[1:4])
pins = {"execution": (execution, sys.argv[4]), "computer_use": (computer_use, sys.argv[5])}
bearer = secrets.token_hex(32)
enrollment = None
lock = threading.Lock()
cut = False


def record(kind, **facts):
    with lock, (root / "evidence" / "events.jsonl").open("a", encoding="utf-8") as log:
        log.write(json.dumps(dict(kind=kind, at=time.time(), phase=phase(), **facts)) + "\n")


def phase():
    return (root / "mode").read_text(encoding="ascii").strip()


class Handler(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def authorized(self):
        return self.headers.get("Authorization") == "Bearer " + bearer

    def do_POST(self):
        global enrollment
        size = int(self.headers.get("Content-Length", 0))
        if not 0 <= size <= 1024 * 1024:
            return self.reply(413, {})
        body = json.loads(self.rfile.read(size) or b"{}")
        path = urllib.parse.urlsplit(self.path).path
        if path == "/fixture/check-evidence":
            # Report a boolean only. Do not let an accidental log entry become an artifact.
            log = root / "agent-log.pending"
            if not log.is_file():
                return self.reply(200, {"clean": False})
            data = log.read_bytes()
            clean = all(value.encode() not in data and value.encode("utf-16-le") not in data
                        for value in (bearer, enrollment) if value)
            return self.reply(200, {"clean": clean})
        if path == "/api/enroll.php":
            enrollment = body.get("enrollment_key")
            return self.reply(200, {"ok": True, "token": bearer, "heartbeat_secs": 60})
        if not self.authorized():
            return self.reply(401, {})
        if path == "/api/heartbeat.php":
            # Record every body and all of its field names. Only the three
            # explicitly safe diagnostic fields may publish their values.
            safe = {key: value if key in ("modules", "capabilities", "agent_version") else "[redacted]"
                    for key, value in body.items()}
            record("heartbeat", modules=body.get("modules", []), capabilities=body.get("capabilities", []),
                   version=body.get("agent_version"), body=safe)
            return self.reply(200, {"ok": True, "pending_jobs": 0})
        if path == "/api/endpoint_terminal.php":
            operation = body.get("operation")
            if operation == "terminal_delivery_capabilities":
                return self.reply(200, {"ok": True, "state": "unsupported"})
            if operation == "terminal_poll":
                record("terminal_poll")
            return self.reply(200, {"ok": True, "state": "idle"})
        return self.reply(200, {"ok": True, "jobs": []})

    def do_GET(self):
        global cut
        uri = urllib.parse.urlsplit(self.path)
        if uri.path != "/api/agent_module.php" or not self.authorized():
            return self.reply(404, {})
        query = urllib.parse.parse_qs(uri.query)
        name = query.get("name", [""])[0]
        if name not in pins or query != {"name": [name], "sha256": [pins[name][1]]}:
            return self.reply(404, {})
        path = pins[name][0]
        size = path.stat().st_size
        header = self.headers.get("Range")
        if header and not (header.startswith("bytes=") and header.endswith("-") and header[6:-1].isascii() and header[6:-1].isdigit()):
            return self.reply(416, {})
        offset = int(header[6:-1]) if header else 0
        if offset >= size:
            return self.reply(416, {})
        mode = phase()
        record("module", name=name, offset=offset)
        with lock:
            interrupt = mode == "fetch" and name == "execution" and not cut
            if interrupt:
                cut = True
        self.send_response(206 if header else 200)
        if header:
            self.send_header("Content-Range", f"bytes {offset}-{size-1}/{size}")
        self.send_header("Content-Type", "application/octet-stream")
        self.send_header("Content-Length", str(size - offset))
        self.end_headers()
        sent = 0
        with path.open("rb") as source:
            source.seek(offset)
            while chunk := source.read(256 * 1024):
                if mode == "tamper" and sent == 0:
                    chunk = bytes([chunk[0] ^ 1]) + chunk[1:]
                self.wfile.write(chunk)
                sent += len(chunk)
                if interrupt and sent >= 8 * 1024 * 1024:
                    self.wfile.flush()
                    time.sleep(0.3)
                    self.connection.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack("HH", 1, 0))
                    self.close_connection = True
                    self.connection.close()
                    return
                if mode == "fetch":
                    time.sleep(0.06)


server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.minimum_version = ssl.TLSVersion.TLSv1_2
context.load_cert_chain(root / "cert.pem", root / "private.pem")
server.socket = context.wrap_socket(server.socket, server_side=True)
(root / "port").write_text(str(server.server_port), encoding="ascii")
server.serve_forever()
