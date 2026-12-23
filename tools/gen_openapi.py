#!/usr/bin/env python3
"""Generate doc/openapi-v1.json, the OpenAPI 3 description of the ICTPBX Integration API v1.

Run after changing a v1 endpoint:  python3 tools/gen_openapi.py
The spec is served at GET /api/v1/openapi and drives the portal's Developers page.
"""
import json
import os

def ref(name):
    return {"$ref": f"#/components/schemas/{name}"}

def s(t, desc=None, **kw):
    out = {"type": t, **kw}
    if desc:
        out["description"] = desc
    return out

STR, INT, BOOL = "string", "integer", "boolean"
nstr = lambda d=None, **kw: {**s(STR, d, **kw), "nullable": True}
money = lambda d: s(STR, d, pattern=r"^-?\d+\.\d{4}$", example="12.5000")
when = lambda d: {**s(STR, d, format="date-time"), "nullable": True}

def obj(props, required=None, desc=None):
    o = {"type": "object", "properties": props}
    if required:
        o["required"] = required
    if desc:
        o["description"] = desc
    return o

def data_of(schema):
    return obj({"data": schema}, ["data"])

def page_of(schema):
    return obj({"data": {"type": "array", "items": schema},
                "next_cursor": nstr("Pass as `cursor` to get the next page; null on the last page.")},
               ["data", "next_cursor"])

SCHEMAS = {
    "Error": obj({"error": obj({
        "code": s(INT, "HTTP status"),
        "type": s(STR, "Machine-readable error type", enum=[
            "bad_request", "unauthenticated", "forbidden", "insufficient_scope", "not_found",
            "conflict", "invalid_request", "idempotency_key_reused", "rate_limited", "server_error"]),
        "message": s(STR),
        "request_id": nstr("Same value as the X-Request-Id header"),
    }, ["code", "message"])}, ["error"]),
    "Customer": obj({
        "id": s(STR), "company": nstr(), "first_name": nstr(), "last_name": nstr(),
        "email": nstr(), "phone": nstr(), "address": nstr(), "country_id": nstr(),
        "active": s(BOOL), "balance": money("Prepaid credit"), "currency": s(STR, example="USD"),
        "outbound_caller_id": nstr("Default caller ID: one of the customer's DIDs"),
        "max_concurrent_calls": s(INT, "0 = unlimited"),
    }),
    "CustomerInput": obj({
        "company": s(STR), "email": s(STR, format="email"), "first_name": s(STR), "last_name": s(STR),
        "phone": s(STR), "address": s(STR), "country_id": s(STR), "active": s(BOOL),
        "outbound_caller_id": s(STR, "Must be a DID assigned to the customer (update only)"),
        "max_concurrent_calls": s(INT),
    }),
    "User": obj({
        "id": s(STR), "customer_id": nstr(), "username": s(STR), "email": nstr(),
        "first_name": nstr(), "last_name": nstr(), "phone": nstr(),
        "role": s(STR, enum=["admin", "customer_admin", "user"]), "active": s(BOOL),
    }),
    "UserInput": obj({
        "email": s(STR, format="email"), "password": s(STR, "Must meet the password policy"),
        "username": s(STR, "Defaults to the email"), "first_name": s(STR), "last_name": s(STR),
        "phone": s(STR), "role": s(STR, "customer_admin needs an administrator", enum=["user", "customer_admin"], default="user"),
    }, ["email", "password"]),
    "Balance": obj({"customer_id": s(STR), "balance": money("Prepaid credit"), "currency": s(STR),
                    "low_balance_threshold": money("balance.low fires below this; 0.0000 = off")}),
    "Extension": obj({
        "id": s(STR, "Extension UUID"), "customer_id": nstr(), "extension": s(STR, example="1001"),
        "name": nstr("Caller ID name"), "outbound_caller_id": nstr("A DID of the customer, or null for the default"),
        "call_timeout": s(INT, "Seconds"), "enabled": s(BOOL), "description": nstr(),
        "password": s(STR, "SIP password; returned only when the extension is created"),
    }),
    "ExtensionInput": obj({
        "customer_id": s(STR, "Administrators only; customer admins always create in their own customer"),
        "extension": s(STR, pattern=r"^[0-9]{2,10}$"), "password": s(STR, "At least 8 characters; generated when omitted"),
        "name": s(STR), "outbound_caller_id": s(STR), "call_timeout": s(INT), "enabled": s(BOOL), "description": s(STR),
    }),
    "Did": obj({"id": s(STR), "customer_id": nstr(), "number": s(STR), "label": nstr(), "active": s(BOOL)}),
    "Call": obj({
        "id": s(STR), "customer_id": nstr("Null until the call is rated"),
        "direction": nstr(enum=["inbound", "outbound", "internal"]),
        "from": s(STR), "to": s(STR), "start_time": when("UTC"), "answer_time": when("UTC"), "end_time": when("UTC"),
        "duration": s(INT, "Seconds from start to end"), "billsec": s(INT, "Seconds talked"),
        "hangup_cause": nstr(), "rated_seconds": {**s(INT, "Seconds billed after first interval and increment rounding"), "nullable": True},
        "free_seconds": {**s(INT, "Seconds covered by the package's included domestic minutes"), "nullable": True},
        "destination": {**obj({"prefix": s(STR), "name": nstr()}), "nullable": True},
        "rate_id": nstr(), "cost": {**money("Charge for this call"), "nullable": True}, "currency": s(STR),
        "rate_status": nstr("rated | unrated (no rate matched) | not_billable | unattributed", enum=[
            "rated", "unrated", "not_billable", "unattributed"]),
    }),
    "Usage": obj({
        "customer_id": s(STR), "period": s(STR, example="2026-12"), "currency": s(STR),
        "rating_mode": s(STR, "shadow: costs are calculated but the old flat-rate deduction still charges", enum=["shadow", "live"]),
        "voice": obj({
            "calls": s(INT), "minutes": s("number"), "free_minutes": s("number"),
            "included_minutes": {**s(INT), "nullable": True}, "cost": money("Voice charges"),
            "unrated_calls": s(INT, "Outbound calls no rate matched"),
            "by_destination": {"type": "array", "items": obj({"prefix": s(STR), "name": nstr(), "calls": s(INT),
                                                               "minutes": s("number"), "cost": money("")})},
        }),
        "fax": obj({"pages": s(INT), "included_pages": {**s(INT), "nullable": True}, "cost": money("")}),
        "sms": obj({"messages": s(INT), "included_messages": {**s(INT), "nullable": True}, "cost": money("")}),
    }),
    "Payment": obj({
        "id": s(STR), "customer_id": nstr(), "amount": money("Amount credited"), "currency": s(STR),
        "type": nstr(), "description": nstr(), "paid_date": nstr(), "created": when(""),
        "balance": money("Balance after this payment (create response only)"),
    }),
    "PaymentInput": obj({
        "customer_id": s(STR, "Required for an administrator key not pinned to a customer"),
        "amount": s(STR, "Positive decimal, up to 4 places", example="50.00"),
        "type": s(STR, "Free text, e.g. card, bank, invoice", default="api"), "description": s(STR),
        "paid_date": s(STR, format="date"),
    }, ["amount"]),
    "Package": obj({"id": s(STR), "name": s(STR), "description": nstr(), "plan_id": nstr(),
                    "resources": {"type": "array", "items": obj({"resource_id": s(STR), "name": nstr(), "limit": s(INT)})}}),
    "Webhook": obj({
        "id": s(STR), "customer_id": nstr("Null for an administrator subscription that receives every customer's events"),
        "url": s(STR, format="uri"), "description": nstr(),
        "events": {"type": "array", "items": s(STR)}, "active": s(BOOL),
        "failing_since": when("Set while deliveries keep failing; the subscription is disabled after 3 days"),
        "created": when(""), "secret": s(STR, "Signing secret; returned only when the subscription is created"),
    }),
    "WebhookInput": obj({
        "url": s(STR, "https:// on port 443 or 8443; must resolve to a public address other than this server", format="uri"),
        "events": {"type": "array", "items": s(STR, enum=[
            "*", "call.completed", "payment.received", "balance.low", "customer.created",
            "did.assigned", "fax.received", "sms.received", "invoice.created"])},
        "description": s(STR), "active": s(BOOL),
        "customer_id": s(STR, "Administrators: subscribe to one customer only"),
    }),
    "Delivery": obj({
        "id": s(STR), "event_id": s(STR), "event_type": nstr(),
        "status": s(STR, "cancelled = the subscription was disabled before delivery",
                    enum=["pending", "success", "failed", "cancelled"]), "attempts": s(INT),
        "response_code": {**s(INT), "nullable": True}, "duration_ms": {**s(INT), "nullable": True},
        "error": nstr(), "next_attempt_at": when(""), "last_attempt_at": when(""), "created": when(""),
    }),
    "Me": obj({"user_id": s(STR), "username": s(STR), "role": s(STR, enum=["admin", "customer_admin"]),
               "customer_id": nstr("The customer this caller is confined to; null for an unpinned administrator"),
               "auth": s(STR, enum=["api_key", "session"]), "api_key_id": nstr(),
               "scopes": {"type": "array", "items": s(STR)}, "edition": s(STR, enum=["service_provider", "community"])}),
    "WebhookEvent": obj({
        "id": s(STR, "Unique; deduplicate on it", example="evt_3f9a1c2b4d5e6f708192"),
        "type": s(STR, example="payment.received"), "created": s(STR, format="date-time"),
        "customer_id": nstr(), "data": s("object", "Event-specific body; call.completed carries a Call"),
    }, desc="Body POSTed to your URL. Verify X-ICTPBX-Signature: t=<unix>,v1=<hex HMAC-SHA256 of \"<t>.<raw body>\" with your secret>."),
}

P = lambda name, where, desc, schema=None, required=False: {
    "name": name, "in": where, "description": desc, "required": required, "schema": schema or s(STR)}
LIMIT = P("limit", "query", "Page size, 1-500 (default 50)", s(INT, minimum=1, maximum=500))
CURSOR = P("cursor", "query", "next_cursor from the previous page")
CUSTOMER_Q = P("customer_id", "query", "Administrators: one customer only")
IDEM = P("Idempotency-Key", "header", "Retrying with the same key within 24 hours returns the first response instead of acting twice; 409 while the first is still running")
pid = lambda n="id", d="Identifier": P(n, "path", d, required=True)

def resp(schema, code="200", desc="OK"):
    return {code: {"description": desc, "content": {"application/json": {"schema": schema}}}}

ERRORS = {c: {"$ref": f"#/components/responses/E{c}"} for c in ("400", "401", "403", "404", "409", "422", "429")}

def op(tag, summary, scope, ok, params=None, body=None, desc=None, ee=False, code="200"):
    o = {"tags": [tag], "summary": summary, "parameters": params or [],
         "responses": {**resp(ok, code, "Created" if code == "201" else "OK"), **ERRORS}}
    notes = [f"Scope: `{scope}`."] if scope else []
    if ee:
        notes.append("Service Provider Edition only.")
    if desc:
        notes.insert(0, desc)
    o["description"] = " ".join(notes)
    if scope:
        o["x-scope"] = scope
    if body:
        o["requestBody"] = {"required": True, "content": {"application/json": {"schema": body}}}
    return o

PATHS = {
    "/me": {"get": op("Account", "Who am I", None, data_of(ref("Me")),
                      desc="Shows the caller's role, customer reach and scopes. Needs no scope.")},
    "/customers": {
        "get": op("Customers", "List customers", "customers:read", page_of(ref("Customer")),
                  [LIMIT, CURSOR, P("updated_since", "query", "ISO 8601; customers created or changed since")]),
        "post": op("Customers", "Create a customer", "customers:write", data_of(ref("Customer")), [IDEM],
                   ref("CustomerInput"), "Creates the customer and its PBX domain. Administrator keys not pinned to a customer only.",
                   ee=True, code="201")},
    "/customers/{id}": {
        "get": op("Customers", "Get a customer", "customers:read", data_of(ref("Customer")), [pid()]),
        "patch": op("Customers", "Update a customer", "customers:write", data_of(ref("Customer")), [pid()],
                    ref("CustomerInput"), "Administrators only.")},
    "/customers/{id}/users": {
        "get": op("Customers", "List a customer's users", "customers:read", page_of(ref("User")), [pid(), LIMIT, CURSOR]),
        "post": op("Customers", "Create a user", "customers:write", data_of(ref("User")), [pid(), IDEM],
                   ref("UserInput"), code="201")},
    "/customers/{id}/balance": {
        "get": op("Billing", "Get a customer's balance", "usage:read", data_of(ref("Balance")), [pid()])},
    "/customers/{id}/subscription": {
        "put": op("Billing", "Put a customer on a package", "plans:write",
                  data_of(obj({"customer_id": s(STR), "package_id": s(STR), "active": s(BOOL)})), [pid()],
                  obj({"package_id": s(STR)}, ["package_id"]), "Administrators only.", ee=True)},
    "/extensions": {
        "get": op("PBX", "List extensions", "pbx:read", page_of(ref("Extension")), [LIMIT, CURSOR, CUSTOMER_Q]),
        "post": op("PBX", "Create an extension", "pbx:write", data_of(ref("Extension")), [IDEM],
                   ref("ExtensionInput"), "Quota limits, number conflicts (409) and caller ID ownership apply as in the portal.",
                   code="201")},
    "/extensions/{id}": {
        "get": op("PBX", "Get an extension", "pbx:read", data_of(ref("Extension")), [pid(d="Extension UUID")]),
        "patch": op("PBX", "Update an extension", "pbx:write", data_of(ref("Extension")), [pid(d="Extension UUID")],
                    ref("ExtensionInput"))},
    "/dids": {"get": op("PBX", "List DIDs", "pbx:read", page_of(ref("Did")), [LIMIT, CURSOR, CUSTOMER_Q])},
    "/dids/{id}": {
        "patch": op("PBX", "Assign, label or (de)activate a DID", "pbx:write", data_of(ref("Did")), [pid()],
                    obj({"customer_id": s(STR), "label": s(STR), "active": s(BOOL)}),
                    "Administrators only. Assigning a DID sends did.assigned.")},
    "/calls": {"get": op("Calls", "List call records", "cdr:read", page_of(ref("Call")), [
        LIMIT, CURSOR, CUSTOMER_Q,
        P("start_from", "query", "ISO 8601, inclusive"), P("start_to", "query", "ISO 8601, exclusive"),
        P("direction", "query", "inbound | outbound | internal"),
        P("rate_status", "query", "rated | unrated | not_billable | unattributed")],
        desc="Ordered by id, oldest first: page through with the cursor to sync new calls.")},
    "/calls/{id}": {"get": op("Calls", "Get a call record", "cdr:read", data_of(ref("Call")), [pid()])},
    "/usage": {"get": op("Billing", "Monthly usage and charges", "usage:read", data_of(ref("Usage")), [
        CUSTOMER_Q, P("period", "query", "YYYY-MM, default the current month")],
        desc="Administrators not pinned to a customer must pass customer_id.", ee=True)},
    "/payments": {
        "get": op("Billing", "List payments", "usage:read", page_of(ref("Payment")), [LIMIT, CURSOR, CUSTOMER_Q], ee=True),
        "post": op("Billing", "Record a payment or top-up", "payments:write", data_of(ref("Payment")),
                   [{**IDEM, "required": True}], ref("PaymentInput"),
                   "Adds the amount to the customer's balance and sends payment.received. Administrators only; Idempotency-Key required.",
                   ee=True, code="201")},
    "/packages": {"get": op("Billing", "List packages", "customers:read", page_of(ref("Package")), ee=True)},
    "/webhooks": {
        "get": op("Webhooks", "List subscriptions", "webhooks:manage", page_of(ref("Webhook")), [LIMIT, CURSOR]),
        "post": op("Webhooks", "Create a subscription", "webhooks:manage", data_of(ref("Webhook")), [],
                   ref("WebhookInput"), "The signing secret is returned only in this response.", code="201")},
    "/webhooks/{id}": {
        "get": op("Webhooks", "Get a subscription", "webhooks:manage", data_of(ref("Webhook")), [pid()]),
        "patch": op("Webhooks", "Update a subscription", "webhooks:manage", data_of(ref("Webhook")), [pid()],
                    ref("WebhookInput"), "Setting active to true also clears failing_since."),
        "delete": op("Webhooks", "Delete a subscription", "webhooks:manage",
                     data_of(obj({"id": s(STR), "deleted": s(BOOL)})), [pid()])},
    "/webhooks/{id}/test": {
        "post": op("Webhooks", "Send a test event", "webhooks:manage", data_of(ref("Delivery")), [pid()],
                   desc="Sends a ping event now and returns the delivery result.")},
    "/webhooks/{id}/deliveries": {
        "get": op("Webhooks", "Delivery log", "webhooks:manage", page_of(ref("Delivery")), [pid(), LIMIT, CURSOR],
                  desc="Newest first; kept 30 days.")},
    "/webhooks/{id}/deliveries/{delivery_id}/resend": {
        "post": op("Webhooks", "Resend a delivery", "webhooks:manage", data_of(ref("Delivery")),
                   [pid(), pid("delivery_id", "Delivery id")])},
}

SPEC = {
    "openapi": "3.0.3",
    "info": {
        "title": "ICTPBX Integration API",
        "version": "1.0.0",
        "description": (
            "Versioned REST API for billing, CRM and provisioning systems.\n\n"
            "**Authentication:** send an API key in `X-API-Key`. Create keys under Administration > API Keys and "
            "give each key only the scopes it needs. Administrators and customer admins only.\n\n"
            "**Conventions:** JSON; ids are strings; times are ISO 8601 UTC; money is a 4-decimal string with a "
            "`currency`. Lists return `{data, next_cursor}`; pass `next_cursor` as `cursor` for the next page.\n\n"
            "**Errors:** `{error: {code, type, message, request_id}}`. Every response has `X-Request-Id`; API key "
            "responses also carry `X-RateLimit-Limit` / `X-RateLimit-Remaining`, and `Retry-After` on 429.\n\n"
            "**Webhooks:** subscribe to events under /webhooks; each delivery is a signed POST (see WebhookEvent).\n\n"
            "**Stability:** fields are never removed or renamed within v1; breaking changes go to /api/v2."),
    },
    "servers": [{"url": "/api/v1", "description": "This ICTPBX server"}],
    "security": [{"ApiKey": []}],
    "tags": [{"name": t} for t in ("Account", "Customers", "PBX", "Calls", "Billing", "Webhooks")],
    "paths": PATHS,
    "components": {
        "securitySchemes": {"ApiKey": {"type": "apiKey", "in": "header", "name": "X-API-Key"}},
        "schemas": SCHEMAS,
        "responses": {
            f"E{c}": {"description": d, "content": {"application/json": {"schema": ref("Error")}}}
            for c, d in (("400", "The body is not a JSON object"), ("409", "Conflict, or the Idempotency-Key is still in use"),
                         ("401", "Missing or invalid API key"), ("403", "Not allowed, or the key lacks the scope"),
                         ("404", "Not found or outside your reach"), ("422", "Invalid request"),
                         ("429", "Rate limit exceeded"))
        },
    },
}

if __name__ == "__main__":
    here = os.path.dirname(os.path.abspath(__file__))
    out = os.path.join(os.path.dirname(here), "doc", "openapi-v1.json")
    os.makedirs(os.path.dirname(out), exist_ok=True)
    with open(out, "w", encoding="utf-8", newline="\n") as f:
        json.dump(SPEC, f, indent=2)
        f.write("\n")
    print(f"wrote {out}: {len(PATHS)} paths, {sum(len(v) for v in PATHS.values())} operations")
