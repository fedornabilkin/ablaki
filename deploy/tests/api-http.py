"""Exercise the API's actual HTTP parser, error handler, headers and response writer on loopback."""
import http.client
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
import tempfile
import time

root = Path(__file__).resolve().parents[2]
router = root / "yii2/tests/release/fixtures/http-entry.php"
php = shutil.which(os.environ.get("PHP_BINARY", "php"))
if not php:
    raise SystemExit("Install PHP CLI or set PHP_BINARY to its executable.")


def request(port, method, path, status, *, body=None, token=None):
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    headers = {"Accept": "application/json", "Content-Type": "application/json"}
    if token:
        headers["Authorization"] = "Bearer " + token
    try:
        connection.request(method, path, body=body, headers=headers)
        response = connection.getresponse()
        data = response.read()
        if response.status != status:
            raise RuntimeError(f"{method} {path}: expected {status}, got {response.status}: {data[:140]!r}")
        if method == "HEAD" or status == 204:
            if data:
                raise RuntimeError(f"{method} {path} returned an unexpected body")
            return
        if response.getheader("Content-Type", "").split(";")[0] != "application/json":
            raise RuntimeError(f"{method} {path}: response was not JSON")
        result = json.loads(data)
        if status >= 400 and not (result.get("status") == status and isinstance(result.get("message"), str)):
            raise RuntimeError(f"{method} {path}: invalid error document")
        return result
    finally:
        connection.close()


with tempfile.TemporaryDirectory(prefix="ablakin-http-") as directory:
    fixture = Path(directory)
    with sqlite3.connect(fixture / "fixture.sqlite") as db:
        db.execute("CREATE TABLE user (id INTEGER PRIMARY KEY, auth_key TEXT, confirmed_at INTEGER, "
                   "blocked_at INTEGER, latest_activity DATETIME, last_login_at INTEGER)")
        db.execute("INSERT INTO user (id, auth_key, confirmed_at) VALUES (1, 'http-fixture-member', 1)")
    db.close()
    with (fixture / "server.log").open("wb") as log:
        process = subprocess.Popen([php, "-S", "127.0.0.1:0", "-t", directory, str(router)],
                                   env={**os.environ, "ABLAKIN_HTTP_FIXTURE": directory},
                                   stdout=log, stderr=subprocess.STDOUT)
        try:
            deadline = time.monotonic() + 8
            while time.monotonic() < deadline:
                output = (fixture / "server.log").read_bytes()
                ready = re.search(rb"127\.0\.0\.1:(\d+)\) started", output)
                if ready or process.poll() is not None:
                    break
                time.sleep(0.05)
            if not ready:
                raise RuntimeError("PHP HTTP fixture did not start: " + output.decode(errors="replace")[-200:])
            port = int(ready.group(1))
            config = request(port, "GET", "/auth/telegram/config", 200)
            if config != {"telegram": {"enabled": False}}:
                raise RuntimeError("Unexpected public provider configuration")
            request(port, "GET", "/v1/craft", 401)
            request(port, "HEAD", "/v1/craft", 401)
            request(port, "OPTIONS", "/v1/craft", 204)
            request(port, "POST", "/v1/craft", 405)
            request(port, "PUT", "/auth/telegram/config", 405)
            request(port, "PATCH", "/missing", 404)
            request(port, "DELETE", "/missing", 404)
            request(port, "POST", "/login", 400, body=b"{")
            request(port, "GET", "/referral/dashboard", 401)
            request(port, "POST", "/referral/claim", 401)
            request(port, "GET", "/referral/claim", 405)
            request(port, "POST", "/logout", 401, token="invalid-fixture")
            if request(port, "POST", "/logout", 200, token="http-fixture-member") is not True:
                raise RuntimeError("Valid member logout did not return true")
            request(port, "POST", "/logout", 401, token="http-fixture-member")
        finally:
            process.terminate()
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait()
print("15 loopback API HTTP cases passed.")
