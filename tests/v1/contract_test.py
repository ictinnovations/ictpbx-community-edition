#!/usr/bin/env python3
"""Contract test for the ICTPBX Integration API v1, run against a live server.

  ICTPBX_URL=https://demo.ictpbx.com ICTPBX_ADMIN=admin@ictcore.org ICTPBX_PASS=... \
      python3 tests/v1/contract_test.py [--write]

Read-only by default: authentication, scopes, customer isolation, paging, error shape and
response fields against the published OpenAPI spec. --write also exercises idempotent
payments (adds 0.0001 to one customer's balance), extension create/update (deleted again)
and the webhook lifecycle (a subscription to https://example.com, deleted again).
Every API key it creates is revoked at the end. Exit code 0 = all checks passed.
"""
import json
import os
import ssl
import sys
import time
import urllib.error
import urllib.request
import uuid

BASE = os.environ.get("ICTPBX_URL", "https://demo.ictpbx.com").rstrip("/")
ADMIN = os.environ.get("ICTPBX_ADMIN", "admin@ictcore.org")
PASS = os.environ.get("ICTPBX_PASS", "")
WRITE = "--write" in sys.argv
CTX = ssl._create_unverified_context() if os.environ.get("ICTPBX_INSECURE") else ssl.create_default_context()

passed = failed = 0
cleanup = []


def check(name, ok, detail=""):
    global passed, failed
    if ok:
        passed += 1
    else:
        failed += 1
        print(f"FAIL {name} {detail}")


def call(method, path, body=None, key=None, token=None, headers=None):
    h = {"Content-Type": "application/json"}
    if key:
        h["X-API-Key"] = key
    if token:
        h["Authorization"] = "Bearer " + token
    h.update(headers or {})
    req = urllib.request.Request(BASE + "/api" + path, method=method, headers=h,
                                 data=None if body is None else json.dumps(body).encode())
    try:
        with urllib.request.urlopen(req, context=CTX, timeout=30) as r:
            raw = r.read()
            return r.status, (json.loads(raw) if raw else None), dict(r.headers)
    except urllib.error.HTTPError as e:
        raw = e.read()
        try:
            data = json.loads(raw)
        except ValueError:
            data = raw.decode(errors="replace")
        return e.code, data, dict(e.headers)


def is_v1_error(data, code):
    return (isinstance(data, dict) and isinstance(data.get("error"), dict)
            and data["error"].get("code") == code and data["error"].get("type") and data["error"].get("request_id"))


def fields_ok(spec, schema, obj):
    """Every field returned must be declared in the spec."""
    props = spec["components"]["schemas"][schema]["properties"]
    extra = set(obj) - set(props)
    return not extra, extra


def main():
    if not PASS:
        sys.exit("set ICTPBX_PASS")
    st, auth, _ = call("POST", "/authenticate", {"username": ADMIN, "password": PASS})
    if st != 200:
        sys.exit(f"admin login failed: {st} {auth}")
    jwt = auth["token"]

    st, spec, _ = call("GET", "/v1/openapi")
    check("spec served without auth", st == 200 and spec.get("openapi", "").startswith("3."), st)

    st, tenants, _ = call("GET", "/tenants", token=jwt)
    tenants = [t for t in (tenants or []) if str(t.get("tenant_id")) != "1"]
    if len(tenants) < 2:
        sys.exit("need at least two customers besides the admin tenant")
    a, b = str(tenants[0]["tenant_id"]), str(tenants[1]["tenant_id"])
    # ICTPBX_CUSTOMERS=153,154 picks the two test customers explicitly (--write touches the first)
    if os.environ.get("ICTPBX_CUSTOMERS"):
        a, b = [x.strip() for x in os.environ["ICTPBX_CUSTOMERS"].split(",")][:2]

    def mint(name, scopes, pin=None):
        body = {"name": f"contract-test {name}", "scopes": scopes, "rate_limit": 0}
        if pin:
            body["pin_tenant_id"] = pin
        st, d, _ = call("POST", "/api_keys", body, token=jwt)
        assert st == 200 and d.get("api_key"), f"key create failed: {st} {d}"
        cleanup.append(("DELETE", f"/api_keys/{d['api_key_id']}"))
        return d["api_key"], d["api_key_id"]

    all_scopes = ["customers:read", "customers:write", "pbx:read", "pbx:write", "cdr:read",
                  "usage:read", "payments:write", "plans:write", "webhooks:manage"]
    full, full_id = mint("full", all_scopes)
    narrow, _ = mint("narrow", ["customers:read"])
    pinned, _ = mint("pinned", ["customers:read", "pbx:read", "cdr:read", "usage:read"], pin=a)

    st, d, _ = call("POST", "/api_keys", {"name": "bad", "scopes": ["root:all"]}, token=jwt)
    check("unknown scope refused", st == 412, st)

    # authentication and error shape
    st, d, h = call("GET", "/v1/me")
    check("no key -> 401 v1 error", st == 401 and is_v1_error(d, 401), (st, d))
    st, d, h = call("GET", "/v1/me", key="ictp_" + "0" * 48)
    check("bad key -> 401", st == 401 and is_v1_error(d, 401), (st, d))
    st, d, h = call("GET", "/v1/me", key=full)
    check("me", st == 200 and d["data"]["auth"] == "api_key" and d["data"]["customer_id"] is None, d)
    check("X-Request-Id header", any(k.lower() == "x-request-id" for k in h), h)
    st, d, _ = call("GET", "/v1/me", token=jwt)
    check("me via portal session", st == 200 and d["data"]["auth"] == "session", d)

    # scopes
    st, d, _ = call("GET", "/v1/calls", key=narrow)
    check("missing scope -> 403 insufficient_scope",
          st == 403 and is_v1_error(d, 403) and d["error"]["type"] == "insufficient_scope", (st, d))
    st, d, _ = call("GET", "/v1/customers", key=narrow)
    check("granted scope -> 200", st == 200, st)

    # customer isolation for a pinned key
    st, d, _ = call("GET", "/v1/me", key=pinned)
    check("pinned me", st == 200 and d["data"]["customer_id"] == a, d)
    st, d, _ = call("GET", "/v1/customers?limit=500", key=pinned)
    check("pinned list sees only its customer", st == 200 and [c["id"] for c in d["data"]] == [a], d)
    st, d, _ = call("GET", f"/v1/customers/{b}", key=pinned)
    check("pinned other customer -> 404", st == 404 and is_v1_error(d, 404), st)
    st, d, _ = call("GET", f"/v1/customers/{a}", key=pinned)
    check("pinned own customer", st == 200 and d["data"]["id"] == a, st)
    for path in ("/v1/extensions?limit=500", "/v1/dids?limit=500", "/v1/calls?limit=200"):
        st, d, _ = call("GET", path, key=pinned)
        check(f"pinned {path} scoped", st == 200 and all(x.get("customer_id") in (a, None) for x in d["data"])
              and all(x.get("customer_id") == a for x in d["data"] if "calls" in path), (st, path))
    st, d, _ = call("GET", f"/v1/extensions?customer_id={b}", key=pinned)
    check("pinned ignores customer_id filter", st == 200 and all(x["customer_id"] == a for x in d["data"]), st)

    # scoped / pinned keys must not fall back to their owner's full rights on portal endpoints
    for k, label in ((pinned, "pinned"), (full, "scoped")):
        st, d, _ = call("GET", "/tenants", key=k)
        check(f"{label} key refused on portal API", st in (401, 403), st)

    # a body that is not a JSON object
    st, d, _ = call("PATCH", f"/v1/customers/{a}", ["not", "an", "object"], key=full)
    check("non-object body -> 400", st == 400 and is_v1_error(d, 400), (st, d))

    # paging
    st, p1, _ = call("GET", "/v1/customers?limit=1", key=full)
    check("page 1", st == 200 and len(p1["data"]) == 1 and p1["next_cursor"], p1)
    st, p2, _ = call("GET", f"/v1/customers?limit=1&cursor={p1['next_cursor']}", key=full)
    check("page 2 differs", st == 200 and p2["data"] and p2["data"][0]["id"] != p1["data"][0]["id"], p2)
    st, d, _ = call("GET", "/v1/customers?limit=0", key=full)
    check("limit 0 -> 422", st == 422 and is_v1_error(d, 422), st)
    st, d, _ = call("GET", "/v1/customers?cursor=garbage", key=full)
    check("bad cursor -> 422", st == 422, st)

    # response fields match the spec
    for path, schema in (("/v1/customers?limit=20", "Customer"), ("/v1/extensions?limit=20", "Extension"),
                         ("/v1/dids?limit=20", "Did"), ("/v1/calls?limit=20", "Call"),
                         ("/v1/payments?limit=20", "Payment"), ("/v1/packages", "Package"),
                         (f"/v1/customers/{a}/users", "User"), ("/v1/webhooks", "Webhook")):
        st, d, _ = call("GET", path, key=full)
        ok = st == 200 and isinstance(d.get("data"), list) and "next_cursor" in d
        for item in (d.get("data") or [])[:20] if ok else []:
            good, extra = fields_ok(spec, schema, item)
            ok = ok and good
        check(f"{path} shape", ok, (st, str(d)[:200]))
    st, d, _ = call("GET", f"/v1/usage?customer_id={a}", key=full)
    check("usage", st == 200 and d["data"]["customer_id"] == a and "by_destination" in d["data"]["voice"], (st, d))
    st, d, _ = call("GET", "/v1/usage", key=full)
    check("usage needs customer_id for global admin", st == 422, st)
    st, d, _ = call("GET", "/v1/usage?period=2026-13", key=pinned)
    check("usage bad period", st == 422, st)
    st, d, _ = call("GET", f"/v1/customers/{a}/balance", key=pinned)
    check("balance", st == 200 and d["data"]["currency"], st)
    st, d, _ = call("GET", "/v1/calls?direction=sideways", key=full)
    check("bad direction -> 422", st == 422, st)

    # writes refused without the right reach
    st, d, _ = call("POST", "/v1/payments", {"customer_id": a, "amount": "1.00"}, key=pinned)
    check("pinned key cannot pay (scope)", st == 403, st)
    st, d, _ = call("POST", "/v1/webhooks", {"url": "https://127.0.0.1/x", "events": ["ping"]}, key=full)
    check("unknown event / private URL refused", st == 422, (st, d))
    st, d, _ = call("POST", "/v1/webhooks", {"url": "https://169.254.169.254/x", "events": ["balance.low"]}, key=full)
    check("link-local webhook refused", st == 422 and "private" in d["error"]["message"], (st, d))

    if WRITE:
        write_checks(full, a)

    print(f"contract_test: {passed} passed, {failed} failed" + ("" if WRITE else " (read-only; --write for more)"))


def write_checks(full, a):
    # idempotent payments
    st, d, _ = call("POST", "/v1/payments", {"customer_id": a, "amount": "0.0001"}, key=full)
    check("payment without Idempotency-Key -> 422", st == 422, st)
    idem = {"Idempotency-Key": "contract-" + uuid.uuid4().hex}
    st1, d1, _ = call("POST", "/v1/payments", {"customer_id": a, "amount": "0.0001", "type": "test"}, key=full, headers=idem)
    st2, d2, h2 = call("POST", "/v1/payments", {"customer_id": a, "amount": "0.0001", "type": "test"}, key=full, headers=idem)
    check("payment created", st1 == 201 and d1["data"]["amount"] == "0.0001", (st1, d1))
    check("payment replayed, not repeated", st2 == 201 and d2 == d1
          and any(k.lower() == "idempotent-replayed" for k in h2), (st2, d2))
    st3, d3, _ = call("POST", "/v1/payments", {"customer_id": a, "amount": "0.0002"}, key=full, headers=idem)
    check("same key, different body -> 422", st3 == 422 and d3["error"]["type"] == "idempotency_key_reused", (st3, d3))

    # extensions
    num = str(7000 + int(time.time()) % 900)
    st, d, _ = call("POST", "/v1/extensions", {"customer_id": a, "extension": num, "name": "Contract test"}, key=full)
    check("extension created with generated password", st == 201 and d["data"]["extension"] == num
          and len(d["data"].get("password", "")) >= 8, (st, d))
    if st == 201:
        uuid_ = d["data"]["id"]
        cleanup.append(("DELETE_EXT", uuid_))
        st, d, _ = call("PATCH", f"/v1/extensions/{uuid_}", {"name": "Contract test 2", "call_timeout": 25}, key=full)
        check("extension updated", st == 200 and d["data"]["name"] == "Contract test 2" and d["data"]["call_timeout"] == 25, d)
        st, d, _ = call("PATCH", f"/v1/extensions/{uuid_}", {"outbound_caller_id": "19998887777"}, key=full)
        check("unowned caller ID refused", st == 422, st)
        st, d, _ = call("POST", "/v1/extensions", {"customer_id": a, "extension": num}, key=full)
        check("duplicate extension -> 409", st == 409, st)

    # webhooks
    st, d, _ = call("POST", "/v1/webhooks", {"url": "https://example.com/ictpbx-contract-test",
                                             "events": ["payment.received"], "customer_id": a}, key=full)
    check("webhook created with secret", st == 201 and d["data"]["secret"].startswith("whsec_"), (st, d))
    if st == 201:
        wid = d["data"]["id"]
        cleanup.append(("DELETE", f"/v1/webhooks/{wid}"))
        st, d, _ = call("GET", f"/v1/webhooks/{wid}", key=full)
        check("secret not returned again", st == 200 and "secret" not in d["data"], d)
        st, d, _ = call("POST", f"/v1/webhooks/{wid}/test", {}, key=full)
        check("test event attempted", st == 200 and d["data"]["event_type"] == "ping" and d["data"]["attempts"] == 1, d)
        st, d, _ = call("GET", f"/v1/webhooks/{wid}/deliveries", key=full)
        check("delivery logged", st == 200 and len(d["data"]) >= 1, d)
        st, d, _ = call("PATCH", f"/v1/webhooks/{wid}", {"active": False}, key=full)
        check("webhook disabled", st == 200 and d["data"]["active"] is False, d)


def do_cleanup():
    st, auth, _ = call("POST", "/authenticate", {"username": ADMIN, "password": PASS})
    jwt = auth.get("token") if isinstance(auth, dict) else None
    for kind, target in reversed(cleanup):
        if kind == "DELETE_EXT":
            call("DELETE", f"/fpbx_extensions/{target}", token=jwt)
        else:
            call("DELETE", target, token=jwt)


if __name__ == "__main__":
    try:
        main()
    finally:
        do_cleanup()
    sys.exit(1 if failed else 0)
