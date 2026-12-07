#!/usr/bin/env python3
"""SMSVAR API mock server for SDK tests.

Serves the same JSON shapes as https://smsvar.com/api/ with fixed data, so the SDK
test suites can run without an account, real money or network access.

    python3 mock_server.py [port]        # default port 8787

Keys: TESTKEY (valid), RESTRICTED (HTTP 403), HTMLKEY (HTML page, HTTP 503),
BUSYKEY (JSON "busy" answer, HTTP 503), anything else is treated as an invalid key.
GET /__last returns the last API request (path, query, user agent) and the number
of API requests so far (count); GET /__reset clears the order counters.
"""
import json
import sys
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

LOCK = threading.Lock()
STATE = {"calls": {}, "next_order": 500001, "last": None, "requests": 0}

CATEGORIES = [
    {"id": "3", "name": "Whatsapp", "priority": "18969"},
    {"id": "8", "name": "Telegram", "priority": "2084"},
]
COUNTRIES = {
    "3": [
        {"id": "7001", "name": "Brazil", "price": 12.5, "stock": 0, "priority": "0"},
        {"id": "6175", "name": "Germany", "price": 214.88, "stock": 210, "priority": "0"},
        {"id": "1146", "name": "Indonesia", "price": 27.26, "stock": 1520, "priority": "0", "recommended": 1, "iso2": "ID"},
        {"id": "5000", "name": "Kenya", "price": "20.10", "stock": "40", "priority": 0},
    ],
}
PRICES = {"1146": 27.26, "6175": 214.88, "7001": 12.5, "9000": 300.0}
EXPIRES = 1796413472


def invalid_key(action, order_id):
    if action == "getBalance":
        return {"balance": 0, "total_spent": 0, "success": False, "error": "Invalid API key", "error_code": "invalid_api_key"}
    if action == "getMessage":
        return {"code": None, "id": int(order_id or 0), "status": -1, "error": "Invalid API key", "error_code": "invalid_api_key"}
    if action == "getActivations":
        return {"data": [], "server_time": EXPIRES - 1200, "success": False, "error": "Invalid API key", "error_code": "invalid_api_key"}
    if action in ("getNumber", "cancelNumber"):
        return {"success": False, "title": "Error", "message": "Invalid API key", "error_code": "invalid_api_key"}
    return {"success": False, "error": "Invalid API key", "error_code": "invalid_api_key"}


def fail(code, message, **extra):
    body = {"success": False, "title": "Could not get a number!", "message": message, "error_code": code}
    body.update(extra)
    return body


def count(order_id):
    with LOCK:
        STATE["calls"][order_id] = STATE["calls"].get(order_id, 0) + 1
        return STATE["calls"][order_id]


def keyed(action, args, query):
    if action == "getBalance":
        return {"balance": "250.00", "total_spent": "1240.50"}
    if action == "getServiceOffers":
        sid = args[0] if args else ""
        if sid not in PRICES:
            return {"success": False, "auto_price": None, "tiers": [], "error_code": "service_not_found",
                    "error": "The selected service was not found. Please choose another service."}
        return {"success": True, "auto_price": PRICES[sid],
                "tiers": [{"tier_key": 0.1, "price": PRICES[sid], "stock": 100}, {"tier_key": 0.25, "price": 43.62, "stock": 20}]}
    if action == "getNumber":
        sid = args[0] if args else ""
        if sid not in PRICES:
            return fail("service_not_found", "The selected service was not found. Please choose another service.")
        if sid == "7001":
            return fail("no_numbers", "The service you requested is out of stock.")
        price = PRICES[sid]
        if "tier" in query:
            if query["tier"] not in ("0.1", "0.25"):
                return fail("tier_unavailable", "The selected price is no longer valid or is out of stock.")
            price = PRICES[sid] if query["tier"] == "0.1" else 43.62
        limit = query.get("max_price") or query.get("fiyat")
        if limit is not None and float(limit) > 0 and price > float(limit) + 0.009:
            return fail("price_changed", "The price has been updated: the new price is %.2f ₺. Please try again." % price,
                        yeni_fiyat=price, new_price=price)
        if price > 250:
            return fail("insufficient_balance", "Your balance is not enough.", price=price, balance=250.0)
        with LOCK:
            order_id = STATE["next_order"]
            STATE["next_order"] += 1
        return {"success": True, "title": "Number Received!", "message": "Number purchased successfully.",
                "number_id": order_id, "number": "6281234567890", "price": price, "expires_at": EXPIRES}
    if action == "getMessage":
        oid = args[0] if args else "0"
        if oid == "404":
            return {"code": None, "id": 404, "status": -1, "error": "Activation not found", "error_code": "order_not_found"}
        if oid == "777":
            return {"code": None, "id": 777, "status": -1, "can_repeat": 0, "messages": [], "expires_at": EXPIRES}
        if oid == "555":
            return {"code": "1234", "id": 555, "status": 1}
        if oid == "888":
            return {"code": None, "id": 888, "status": 0, "can_repeat": 0, "messages": [], "expires_at": EXPIRES}
        if count(oid) >= 3:
            return {"code": "482913", "id": int(oid), "status": 1, "can_repeat": 1,
                    "messages": [{"code": "482913", "text": "Your WhatsApp code: 482-913", "date": "2026-12-05 21:31:05"}],
                    "expires_at": EXPIRES}
        return {"code": None, "id": int(oid), "status": 0, "can_repeat": 0, "messages": [], "expires_at": EXPIRES}
    if action == "cancelNumber":
        oid = args[0] if args else "0"
        if oid == "404":
            return {"success": False, "title": "Error", "message": "Activation not found", "error_code": "order_not_found"}
        if oid == "601":
            return {"success": False, "title": "Cannot Be Cancelled",
                    "message": "You can cancel the number 2 minutes after purchase. Time left: 0:42",
                    "error_code": "cancel_too_early", "retry_after": 42}
        if oid == "603":
            return {"success": False, "title": "Cannot be cancelled",
                    "message": "The SMS code has already been received and the order is complete. It cannot be cancelled or refunded.",
                    "error_code": "already_completed"}
        return {"success": True, "title": "Canceled!", "message": "The number has been canceled and your balance has been refunded."}
    if action == "finishActivation":
        oid = args[0] if args else "0"
        if oid == "605":
            return {"success": False, "error": "Only activations that have received an SMS can be completed", "error_code": "finish_not_allowed"}
        return {"success": True}
    if action == "requestAnotherSms":
        oid = args[0] if args else "0"
        if oid == "606":
            return {"success": False, "error": "A new SMS cannot be requested for this number", "error_code": "repeat_not_available"}
        return {"success": True}
    if action == "getActivations":
        rows = [
            {"id": "123458", "number": "6281234567892", "service_id": "1146", "message": "", "status": "0", "time": "1796412500",
             "is_repeat": "0", "original_activation_id": None, "expires_at": "1796413700", "messages_json": None, "operator": "any",
             "can_repeat": "0", "buy_price": "27.26", "service_name": "Indonesia", "category_name": "Whatsapp", "category_icon": None},
            {"id": "123457", "number": "6281234567891", "service_id": "1146", "message": "482913", "status": "1", "time": "1796412272",
             "is_repeat": "0", "original_activation_id": None, "expires_at": "1796413472", "messages_json": None, "operator": "any",
             "can_repeat": "1", "buy_price": "27.26", "service_name": "Indonesia", "category_name": "Whatsapp", "category_icon": None},
            {"id": "123456", "number": "4915112345678", "service_id": "6175", "message": "", "status": "-1", "time": "1796400000",
             "is_repeat": "0", "original_activation_id": None, "expires_at": None, "messages_json": None, "operator": None,
             "can_repeat": "0", "buy_price": None, "service_name": "Germany", "category_name": "Telegram", "category_icon": None},
        ]
        offset = int(query.get("offset", "0") or 0)
        if query.get("limit", "").isdigit() and int(query["limit"]) > 0:
            rows = rows[offset:offset + min(500, int(query["limit"]))]
        return {"data": rows, "server_time": 1796412600}
    return {"success": False, "error": "Unknown method", "error_code": "not_found"}


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *args):
        pass

    def send(self, body, status=200, content_type="application/json; charset=utf-8", headers=None):
        data = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.send_response(status)
        for name, value in (headers or {}).items():
            self.send_header(name, value)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        url = urlparse(self.path)
        query = {k: v[0] for k, v in parse_qs(url.query, keep_blank_values=True).items()}
        if url.path == "/__last":
            with LOCK:
                return self.send(dict(STATE["last"] or {}, count=STATE["requests"]))
        if url.path == "/__reset":
            with LOCK:
                STATE["calls"].clear()
            return self.send({"ok": True})
        parts = [p for p in url.path.split("/") if p]
        if not parts or parts[0] != "api":
            return self.send({"error": "not found"}, 404)
        parts = parts[1:]
        with LOCK:
            STATE["requests"] += 1
            STATE["last"] = {"path": "/".join(parts), "query": query, "user_agent": self.headers.get("User-Agent", "")}
        if parts == ["getCategories"]:
            return self.send(CATEGORIES)
        if len(parts) == 2 and parts[0] == "getServicesLive":
            return self.send(COUNTRIES.get(parts[1], []))
        if len(parts) == 2 and parts[0] == "getServiceDetails":
            sid = parts[1]
            if sid not in PRICES:
                return self.send({"id": None, "price": 0, "stock": 0, "error_code": "service_not_found"})
            return self.send({"id": sid, "price": PRICES[sid], "stock": 1520 if sid == "1146" else 10})
        if len(parts) < 2:
            return self.send({"error": "not found"}, 404)
        key, action, args = parts[0], parts[1], parts[2:]
        if key == "RESTRICTED":
            return self.send({"success": False, "status": "error", "error": "account_restricted", "error_code": "account_restricted",
                              "message": "Your account has been restricted, please contact our support team."}, 403)
        if key == "BUSYKEY":
            return self.send({"success": False, "error": "busy", "error_code": "temporarily_unavailable", "title": "Busy",
                              "message": "The service is busy right now. Please try again in a few seconds."}, 503,
                             headers={"Retry-After": "6"})
        if key == "HTMLKEY":
            return self.send(b"<!DOCTYPE html><html><head><title>One moment, please...</title></head><body></body></html>",
                             503, "text/html; charset=utf-8")
        if key != "TESTKEY":
            return self.send(invalid_key(action, args[0] if args else None))
        return self.send(keyed(action, args, query))


if __name__ == "__main__":
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 8787
    server = ThreadingHTTPServer(("127.0.0.1", port), Handler)
    print("SMSVAR mock API on http://127.0.0.1:%d/api/" % port, flush=True)
    server.serve_forever()
