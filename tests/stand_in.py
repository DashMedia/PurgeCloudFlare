"""A local stand-in for the CloudFlare API.

The test machine's hosts file points api.cloudflare.com here, so the plugins run unmodified and
nothing can reach CloudFlare. The credentials sent decide the answer. Every request is logged.
Usage: stand_in.py <folder with cert.pem and key.pem>
"""
import json, pathlib, ssl, sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

folder = pathlib.Path(sys.argv[1])
GLOBAL_KEYS = ("0123456789abcdef0123456789abcdef01234", "cfk_test-global-key")


class Api(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *args):
        pass

    def refuse(self, status, code, message, chain=None):
        error = {"code": code, "message": message, **({"error_chain": chain} if chain else {})}
        self.answer(status, {"success": False, "errors": [error], "messages": [], "result": None})

    def answer(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def handle_request(self):
        raw = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        token = (self.headers.get("Authorization") or "").replace("Bearer ", "", 1)
        key, email = self.headers.get("X-Auth-Key"), self.headers.get("X-Auth-Email")
        with (folder / "requests.jsonl").open("a") as log:
            log.write(json.dumps({"method": self.command, "path": self.path, "body": json.loads(raw) if raw else None,
                                  "auth": "token" if token else "key" if key else None}) + "\n")
        if key is not None and (key not in GLOBAL_KEYS or email != "owner@example.test"):
            return self.refuse(400, 6003, "Invalid request headers", [{"code": 6103, "message": "Invalid format for X-Auth-Key header"}])
        if key is None and token not in ("good-token", "no-purge-token", "other-zone-token"):
            return self.refuse(403, 9109, "Invalid access token")
        lookup = self.path.startswith("/client/v4/zones?name=example.test&")
        if not lookup and token == "no-purge-token":
            return self.refuse(403, 10000, "Authentication error")
        found = [] if token == "other-zone-token" else [{"id": "zone1"}]
        self.answer(200, {"success": True, "errors": [], "messages": [], "result": found if lookup else {"id": "zone1"}})

    do_GET = do_POST = do_PATCH = do_DELETE = handle_request


context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(folder / "cert.pem", folder / "key.pem")
api = ThreadingHTTPServer(("127.0.0.1", 443), Api)
api.socket = context.wrap_socket(api.socket, server_side=True)
print("ready", flush=True)
api.serve_forever()
