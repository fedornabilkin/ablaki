"""Exercise the API's actual HTTP parser, error handler, headers and response writer on loopback."""
from http_fixture import request, server


with server() as (port, _):
    config = request(port, "GET", "/auth/telegram/config", 200)
    if config != {"telegram": {"enabled": False}}:
        raise RuntimeError("Unexpected public provider configuration")
    request(port, "GET", "/v1/craft", 401)
    request(port, "HEAD", "/v1/craft", 401)
    for path in ("/v1/craft", "/v1/craft/1,2", "/v1/craft/command", "/v1/craft/history"):
        request(port, "OPTIONS", path, 204)
    request(port, "GET", "/v1/craft/history", 401)
    request(port, "POST", "/v1/craft/command", 401)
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
print("20 loopback API HTTP cases passed.")
