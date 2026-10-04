"""Synthetic fixed-host TLS ID responder. Never use with real credentials or tenants.

Run only inside an isolated test network. Mount a fixture CA/certificate and a shared
state directory. PHP trusts this CA only in its disposable container; its production
URL, HMAC parser and tenant-scope checks remain unchanged. State is JSON at
/fixture-state/state.json, written atomically by the test, not by an HTTP endpoint.
"""
import hashlib
import hmac
import json
import os
import re
import ssl
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

SECRET = bytes.fromhex("a" * 64)
PATH = "/api/svc/tenant-ai.php"


def signature(direction, stamp, nonce, raw, status=0):
    fields = ["8west-tenant-ai-v1", direction, "POST", PATH, stamp, nonce,
              str(status), hashlib.sha256(raw).hexdigest()]
    return hmac.new(SECRET, "\n".join(fields).encode(), hashlib.sha256).hexdigest()


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass  # No request bodies, headers, subject IDs or keys in test logs.

    def do_POST(self):
        try:
            size = int(self.headers.get("Content-Length", "0"))
            if self.path != PATH or not 0 < size <= 16384:
                raise ValueError()
            raw = self.rfile.read(size)
            stamp = self.headers.get("X-8W-AI-Timestamp", "")
            nonce = self.headers.get("X-8W-AI-Nonce", "")
            if not re.fullmatch(r"[0-9]{10}", stamp) or abs(time.time()-int(stamp)) > 60:
                raise ValueError()
            if not re.fullmatch(r"[0-9a-f]{32}", nonce):
                raise ValueError()
            if not hmac.compare_digest(self.headers.get("X-8W-AI-Signature", ""),
                                       signature("request", stamp, nonce, raw)):
                raise ValueError()
            request = json.loads(raw)
            if request.get("version") != 1 or request.get("app") != "milepost" \
                    or request.get("local_tenant_key") != "1" \
                    or request.get("action") not in ["status", "resolve"]:
                raise ValueError()
            with open(os.environ.get("FIXTURE_STATE", "/fixture-state/state.json")) as source:
                state = json.load(source)
            result = {"version": 1, "app": "milepost", "local_tenant_key": "1",
                      "tenant_id": 17, "tenant_slug": "fresh-msp",
                      "status": state.get("status", "active"), "revision": state.get("revision", 1)}
            if request.get("expected_revision") is not None \
                    and request["expected_revision"] != result["revision"]:
                result["status"] = "revision_changed"
            if result["status"] == "active":
                result.update(provider=state.get("provider", "openai"),
                              model=state.get("model", "gpt-6-luna"), effort=state.get("effort", "low"),
                              credential_version=state.get("credential_version", 1), catalog="2026-10-04.1")
                if request["action"] == "resolve":
                    result["api_key"] = "sk-" + "synthetic-never-send-to-provider" * 2
            body = json.dumps(result, separators=(",", ":")).encode()
            sig = signature("response", stamp, nonce, body, 200)
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(body)))
            self.send_header("X-8W-AI-Signature", "0" * 64 if state.get("bad_signature") else sig)
            self.end_headers()
            self.wfile.write(body)
        except (ValueError, OSError, KeyError):
            self.send_response(400)
            self.end_headers()


if __name__ == "__main__":
    server = ThreadingHTTPServer(("0.0.0.0", 443), Handler)
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain("/fixture-cert/server.crt", "/fixture-cert/server.key")
    server.socket = tls.wrap_socket(server.socket, server_side=True)
    server.serve_forever()
