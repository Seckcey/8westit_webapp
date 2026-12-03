"""HTTPS loopback receiver for the direct MSI product test. Only classified receipts are written."""
import hashlib
import http.client
import http.server
import json
import pathlib
import re
import secrets
import shutil
import ssl
import sys
import threading

root = pathlib.Path(sys.argv[1])
instruction = (root / "instruction").read_text(encoding="ascii")
replacement = (root / "refresh-code").read_text(encoding="ascii")
instruction_fp = hashlib.sha256(b"milepost/enroll-credential/v1\0" + instruction.lower().encode("ascii")).hexdigest()[:32]
fixture_key = (root / "fixture-key").read_bytes().lower()
share = (root / "fixture-share").read_bytes()
stages = {"agent_start", "enroll_exchange", "rustdesk_install", "module_fetch", "complete"}
fields = {"agent_uid", "hostname", "os_name", "os_version", "agent_version", "enroll_stop", "enroll_token"}
issued = {}
events = []
gate = threading.Lock()


def valid_report(stage, body, phase):
    if not isinstance(stage, str) or stage not in stages or body.get("v") != 1:
        return False
    status = body.get("status")
    if type(body.get("exit_code")) is not int:
        return False
    required = {
        "agent_start": {"os_build": 999999}, "complete": {"elapsed_ms": 86400000},
        "enroll_exchange": {"http_status": 599, "duration_ms": 86400000},
        "rustdesk_install": {"duration_ms": 86400000},
        "module_fetch": {"duration_ms": 86400000, "bytes": 2000000000},
    }[stage]
    if any(type(body.get(k)) is not int or not 0 <= body[k] <= maximum for k, maximum in required.items()):
        return False
    if stage == "rustdesk_install":
        return status in {"completed", "failed", "pending"} and "detail" not in body
    if stage == "module_fetch" and (phase == "suffix" or status != "completed"):
        return status in {"pending", "failed"} and body.get("detail") == "blocked"
    return status == "completed" and "detail" not in body and (stage != "enroll_exchange" or body["http_status"] == 200)


def receipt(phase, event, valid, uid="", stage="", status=200, **extra):
    row = dict(phase=phase, event=event, valid=valid, uid=uid, stage=stage, status=status, **extra)
    events.append(row)
    with (root / "events.jsonl").open("a", encoding="ascii") as target:
        target.write(json.dumps(row) + "\n")


def wire_finding(phase, reason, section, number, line):
    for value, label in [(fixture_key, b"<ENROLLKEY>"), (instruction.encode(), b"<ENROLLTOKEN>"),
                         (replacement.encode(), b"<REFRESH>"), (share, b"<SHARE>")]:
        line = re.sub(re.escape(value), label, line, flags=re.I)
    line = re.sub(rb"(?i)(Bearer\s+)\S+", rb"\1<BEARER>", line)
    line = re.sub(rb"[0-9a-fA-F]{64}", b"<64-HEX>", line)
    with gate:
        events.append(dict(phase=phase, event="wire", reason=reason, section=section, line=number,
                           text=line.decode("ascii", errors="backslashreplace")))


def inspect_request(phase, path, section, data):
    """Check the original request before routing or JSON validation, including ignored endpoints."""
    for number, line in enumerate(data.splitlines(), 1):
        if fixture_key in line.lower():
            wire_finding(phase, "fixture enrollment key", section, number, line)
        elif phase == "refresh" and section == "request line" and replacement.encode() in line.lower():
            wire_finding(phase, "offered code in request line", section, number, line)
        elif path == "/api/enroll_exchange.php" and re.search(rb"[0-9a-fA-F]{64}", line):
            # A refresh rotation carries the exact 64-hex bearer we issued. The original
            # enrollment key remains forbidden on every line, including this header.
            bearer = issued.get("refresh", ("", ""))[1]
            if phase == "refresh" and section == "headers" and bearer and line == ("Authorization: Bearer " + bearer).encode():
                continue
            wire_finding(phase, "unexpected 64-hex in exchange", section, number, line)


class Portal(http.server.BaseHTTPRequestHandler):
    def parse_request(self):
        if not super().parse_request():
            return False
        self.phase = (root / "phase").read_text(encoding="ascii")
        inspect_request(self.phase, self.path, "request line", self.raw_requestline)
        headers = "".join(f"{name}: {value}\r\n" for name, value in self.headers.raw_items()).encode("latin-1")
        inspect_request(self.phase, self.path, "headers", headers)
        lengths = self.headers.get_all("Content-Length") or ["0"]
        if (self.headers.get("Transfer-Encoding") or len(lengths) != 1 or not re.fullmatch(r"[0-9]{1,10}", lengths[0])
                or int(lengths[0]) > 1024 * 1024):
            wire_finding(self.phase, "unsupported transfer encoding or content length", "request line", 1, self.raw_requestline.rstrip())
            self.close_connection = True
            self.reply(413, {})
            return False
        try:
            self.body = self.rfile.read(int(lengths[0]))
        except OSError:
            self.body = b""
        inspect_request(self.phase, self.path, "body", self.body)
        if len(self.body) != int(lengths[0]):
            wire_finding(self.phase, "incomplete request body", "request line", 1, self.raw_requestline.rstrip())
            self.close_connection = True
            self.reply(400, {})
            return False
        return True

    def setup(self):
        self.request.settimeout(10)
        self.request.do_handshake()
        super().setup()

    def log_message(self, *args):
        pass

    def reply(self, status, body):
        data = json.dumps(body).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        if self.path == "/fixture/status":
            with gate:
                return self.reply(200, {"events": events})
        if not self.path.startswith("/download.php?t="):
            return self.reply(404, {})
        # TLS terminates here. Only the fixed local PHP server can supply the response.
        source = http.client.HTTPConnection("127.0.0.1", int((root / "php-port").read_text()), timeout=60)
        try:
            source.request("GET", self.path)
            with source.getresponse() as response:
                self.send_response(response.status)
                for name, value in response.getheaders():
                    if name.lower() not in {"connection", "date", "server", "transfer-encoding"}:
                        self.send_header(name, value)
                self.end_headers()
                shutil.copyfileobj(response, self.wfile, 65536)
        finally:
            source.close()

    def do_POST(self):
        raw = self.body
        try:
            body = json.loads(raw)
            if not isinstance(body, dict):
                raise ValueError()
        except (UnicodeError, ValueError):
            return self.reply(400, {})
        uid = body.get("agent_uid", "")
        uid = uid.lower() if isinstance(uid, str) and re.fullmatch(r"[0-9a-fA-F-]{36}", uid) else ""
        auth = self.headers.get_all("Authorization") or []
        phase = self.phase
        with gate:
            device, bearer = issued.get(phase, ("", None))
            authenticated = bearer is not None and auth == ["Bearer " + bearer]
            if self.path == "/api/enroll_exchange.php":
                if phase == "refresh" and body.get("enroll_token") == replacement:
                    valid = bool(uid) and uid == device and authenticated and set(body) == fields and body["enroll_stop"] == 1
                    receipt(phase, "refresh_exchange", valid, uid, status=403)
                    return self.reply(403, {"ok": False})
                wire = self.raw_requestline + self.headers.as_bytes() + raw
                valid = bool(uid) and set(body) == fields and not auth and body["enroll_stop"] == 1 \
                    and body["enroll_token"] == instruction and not re.search(rb"[0-9a-fA-F]{64}", wire)
                receipt(phase, "exchange", valid, uid)
                if not valid or phase == "empty":
                    return self.reply(403, {"ok": False})
                bearer = secrets.token_hex(32)
                issued[phase] = (uid, bearer)
                return self.reply(200, {"ok": True, "token": bearer, "heartbeat_secs": 60,
                                       "rustdesk": {"relay_host": "127.0.0.1", "relay_key": "loopback-fixture"}})
            if self.path == "/api/enroll.php":
                receipt(phase, "key_enrollment", False)
                return self.reply(403, {"ok": False})
            if self.path == "/installer_stage.php":
                stage = body.get("stage")
                valid = bool(uid) and auth == ["Milepost-Enroll-Token " + instruction] \
                    and instruction.encode() not in raw and valid_report(stage, body, phase)
                status = 503 if phase == "suffix" else (200 if valid else 401)
                receipt(phase, "stage", valid, uid, stage if isinstance(stage, str) and stage in stages else "", status)
                return self.reply(status, {"ok": status == 200})
            if self.path == "/api/heartbeat.php":
                if phase == "refresh":
                    receipt(phase, "heartbeat", authenticated, device, has_refresh="enroll_refresh" in body)
                    completed = any(row.get("phase") == phase and row.get("stage") == "complete" and row["valid"] for row in events)
                    offered = any(row.get("phase") == phase and row.get("event") == "offer" for row in events)
                    if authenticated and completed and not offered and body.get("enroll_refresh") == instruction_fp:
                        receipt(phase, "offer", True, device)
                        return self.reply(200, {"ok": True, "pending_jobs": 0, "enroll_refresh": {"token": replacement}})
                else:
                    receipt(phase, "heartbeat", authenticated, device)
            if not authenticated:
                return self.reply(401, {"ok": False})
        if self.path == "/api/heartbeat.php":
            return self.reply(200, {"ok": True, "pending_jobs": 0})
        return self.reply(200, {"ok": True, "state": "idle", "jobs": []})


if __name__ == "__main__":
    server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Portal)
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.minimum_version = ssl.TLSVersion.TLSv1_2
    tls.load_cert_chain(root / "tls.pem", root / "tls-key.pem")
    server.socket = tls.wrap_socket(server.socket, server_side=True, do_handshake_on_connect=False)
    (root / "port").write_text(str(server.server_port), encoding="ascii")
    server.serve_forever()
