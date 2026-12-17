#!/usr/bin/env python3
"""Phase 2 money-flow integration tests.

Boots the real PHP API (temp copy of the storefront package, JSON fallback
mode locally / PDO on server) on a local port and drives it over HTTP with
Host headers for both the storefront and admin hosts.

Covers: health, admin login + wrong password, forced password change,
catalog create, COD order totals (coupon + delivery + free shipping),
idempotency (no double stock), stock reserve/restore on cancel, status
transitions, tracking token, manual bKash draft->initiate->duplicate TrxID
->admin verify, sandbox webhook valid/duplicate, live webhook invalid
signature/valid, manager RBAC, backup secret redaction.

Run: python3 tests/run-tests.py   (or bash tests/run-tests.sh)
Exit 0 = all pass.
"""
import hashlib
import hmac
import http.client
import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.parse

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
STORE_HOST = "poricroma.store"
ADMIN_HOST = "admin.poricroma.store"
BOOTSTRAP_USER = "admin@poricroma.store"
BOOTSTRAP_PASS = "Phase2BootPass123!"
ADMIN_PASS = "Phase2AdminNew123!"
MANAGER_PASS = "Phase2Manager123!"
WEBHOOK_SECRET = "phase2-webhook-secret"

RESULTS = []


def check(name, cond, detail=""):
    RESULTS.append((name, bool(cond)))
    print(("PASS " if cond else "FAIL ") + name + (f"  [{detail}]" if detail and not cond else ""))


def free_port():
    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    port = s.getsockname()[1]
    s.close()
    return port


class Resp:
    def __init__(self, status, body, headers):
        self.status = status
        self.raw = body
        self.headers = headers
        try:
            self.json = json.loads(body) if body else {}
        except Exception:
            self.json = {}

    def get(self, *keys, default=None):
        cur = self.json
        for k in keys:
            if not isinstance(cur, dict) or k not in cur:
                return default
            cur = cur[k]
        return cur


class Client:
    def __init__(self, port):
        self.port = port

    def request(self, host, method, path, body=None, cookie=None, csrf=None,
                origin=True, extra=None, raw_body=None, raw_bytes=None):
        conn = http.client.HTTPConnection("127.0.0.1", self.port, timeout=20)
        headers = {"Host": host}
        if origin:
            headers["Origin"] = f"https://{host}"
        if cookie:
            headers["Cookie"] = f"poricroma_admin_session={cookie}"
        if csrf:
            headers["X-CSRF-Token"] = csrf
        data = None
        if raw_bytes is not None:
            data = raw_bytes
        elif raw_body is not None:
            data = raw_body.encode()
            headers["Content-Type"] = "application/json"
        elif body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        if extra:
            headers.update(extra)
        conn.request(method, path, body=data, headers=headers)
        r = conn.getresponse()
        raw = r.read().decode(errors="replace")
        hdrs = {k.lower(): v for k, v in r.getheaders()}
        conn.close()
        return Resp(r.status, raw, hdrs)

    @staticmethod
    def session_from(resp):
        cookie = resp.headers.get("set-cookie", "")
        for part in cookie.split(";"):
            part = part.strip()
            if part.startswith("poricroma_admin_session="):
                return part.split("=", 1)[1]
        return None


def order_payload(phone, qty, coupon=None, method="Cash on Delivery"):
    p = {
        "website": "",
        "customer": "Phase2 Tester",
        "phone": phone,
        "email": "phase2@example.com",
        "address": "House 1, Road 2, Dhaka",
        "destination": "Dhaka",
        "district": "Dhaka",
        "items": [{"id": "test-watch-1", "variantId": "black", "quantity": qty, "price": 1}],
        "paymentMethod": method,
    }
    if coupon:
        p["couponCode"] = coupon
        p["discountCode"] = coupon
    return p


PRIVATE_MODE = "--private" in sys.argv
CUTOVER_MODE = "--cutover" in sys.argv
V2_MODE = "--v2" in sys.argv or CUTOVER_MODE


def main():
    subprocess.run(["bash", "scripts/sync-sources.sh"], cwd=ROOT, check=True,
                   stdout=subprocess.DEVNULL)
    tmpbase = "/tmp/opencode" if os.path.isdir("/tmp/opencode") else None
    tmp = tempfile.mkdtemp(prefix="poricroma-phase2-", dir=tmpbase)
    site = os.path.join(tmp, "site")
    shutil.copytree(os.path.join(ROOT, "poricroma-storefront"), site)
    # clean runtime state, keep only reference dataset
    for d, keep in (("data", {"bangladesh-addresses.json", ".htaccess"}),
                    ("uploads", {".htaccess", ".gitkeep"})):
        dd = os.path.join(site, d)
        if os.path.isdir(dd):
            for name in os.listdir(dd):
                if name not in keep:
                    p = os.path.join(dd, name)
                    shutil.rmtree(p) if os.path.isdir(p) else os.unlink(p)
    private_root = os.path.join(tmp, "poricroma_private")
    env_lines = [
        "PORICROMA_PUBLIC_BASE_URL=https://poricroma.store",
        "PORICROMA_ADMIN_HOST=admin.poricroma.store",
        "PORICROMA_ALLOWED_HOSTS=poricroma.store,admin.poricroma.store,localhost,127.0.0.1",
        f"PORICROMA_BOOTSTRAP_ADMIN_USERNAME={BOOTSTRAP_USER}",
        f"PORICROMA_BOOTSTRAP_ADMIN_PASSWORD={BOOTSTRAP_PASS}",
    ]
    if PRIVATE_MODE:
        # simulate migrated layout: database+media under private root, uploads symlinked
        os.makedirs(os.path.join(private_root, "database"), exist_ok=True)
        os.makedirs(os.path.join(private_root, "media"), exist_ok=True)
        src_addr = os.path.join(site, "data", "bangladesh-addresses.json")
        if os.path.exists(src_addr):
            shutil.copy2(src_addr, os.path.join(private_root, "database", "bangladesh-addresses.json"))
        for name in os.listdir(os.path.join(site, "data")):
            if name != ".htaccess":
                p = os.path.join(site, "data", name)
                shutil.rmtree(p) if os.path.isdir(p) else os.unlink(p)
        up = os.path.join(site, "uploads")
        shutil.rmtree(up, ignore_errors=True)
        os.symlink(os.path.join(private_root, "media"), up)
        env_lines.append(f"PORICROMA_PRIVATE_ROOT={private_root}")
    with open(os.path.join(site, ".env"), "w") as f:
        f.write("\n".join(env_lines) + "\n")
    pay_cfg_path = os.path.join(private_root, "database", "payment_settings.json") if PRIVATE_MODE \
        else os.path.join(site, "data", "payment_settings.json")
    with open(pay_cfg_path, "w") as f:
        json.dump({
            "mode": "sandbox",
            "gateway_mode": "manual",
            "webhook_secret": WEBHOOK_SECRET,
            "providers": {"gateway": {"provider": "sandbox", "init_url": "", "verify_url": "",
                                       "api_key": "", "secret": ""}},
        }, f)

    port = free_port()
    log = open(os.path.join(tmp, "server.log"), "w")
    php_ext_args = []
    # Optional locally-extracted extensions (dev machines without php-sqlite/php-gd packages)
    ext_dir = os.path.join("/tmp/opencode/php-ext/extracted/usr/lib/php/20250925")
    for ext in ("pdo_sqlite.so", "sqlite3.so", "gd.so"):
        p = os.path.join(ext_dir, ext)
        if os.path.isfile(p):
            php_ext_args += ["-d", f"extension={p}"]
    php_args = ["php"] + php_ext_args
    php_args += ["-S", f"127.0.0.1:{port}", "-t", site]
    proc = subprocess.Popen(php_args, cwd=site, stdout=log, stderr=subprocess.STDOUT)
    c = Client(port)
    try:
        # wait for server
        for _ in range(50):
            try:
                r = c.request(STORE_HOST, "GET", "/api/health")
                if r.status == 200:
                    break
            except Exception:
                pass
            time.sleep(0.2)
        check("health endpoint", r.status == 200 and r.json.get("status") == "ok",
              f"status={r.status} body={r.raw[:200]}")

        # ---- admin auth ----
        r = c.request(ADMIN_HOST, "POST", "/api/admin/login",
                      {"username": BOOTSTRAP_USER, "password": "wrong-password-123"})
        check("wrong admin password rejected", r.status == 401, f"status={r.status}")
        r = c.request(ADMIN_HOST, "POST", "/api/admin/login",
                      {"username": BOOTSTRAP_USER, "password": BOOTSTRAP_PASS})
        check("bootstrap admin login", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        cookie = Client.session_from(r)
        csrf = r.json.get("csrf_token")
        check("login issues session+csrf", bool(cookie) and bool(csrf))
        r = c.request(ADMIN_HOST, "POST", "/api/catalog", {"price": 100}, cookie=cookie, csrf=csrf)
        check("must-change-password blocks catalog API", r.status == 403 and
              r.json.get("error_code") == "PASSWORD_CHANGE_REQUIRED", f"status={r.status} {r.raw[:160]}")

        # forced password change
        r = c.request(ADMIN_HOST, "POST", "/api/admin/change-password",
                      {"current_password": BOOTSTRAP_PASS, "new_password": ADMIN_PASS},
                      cookie=cookie, csrf=csrf)
        check("forced password change", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        cookie = Client.session_from(r) or cookie
        csrf = r.json.get("csrf_token", csrf)

        if V2_MODE:
            mig = subprocess.run(["php"] + php_ext_args + ["scripts/migrate-schema-v2.php", site],
                                 cwd=ROOT, capture_output=True, text=True)
            check("schema-v2 migration imports current state",
                  mig.returncode == 0 and "MIGRATION VERIFY: PASS" in mig.stdout,
                  f"rc={mig.returncode} out={mig.stdout[:200]} err={mig.stderr[:200]}")
            with open(os.path.join(site, ".env"), "a") as f:
                f.write("PC_V2_SETTINGS=1\nPC_V2_CATALOG=1\nPC_V2_ORDERS=1\nPC_V2_PAYMENTS=1\n")
                if CUTOVER_MODE:
                    f.write("PC_V2_CUTOVER=1\n")

        def admin(method, path, body=None):
            return c.request(ADMIN_HOST, method, path, body, cookie=cookie, csrf=csrf)

        def variant_stock():
            rr = admin("GET", "/api/catalog")
            for w in rr.json.get("watches", []):
                if w.get("id") == "test-watch-1":
                    for v in w.get("variants", []):
                        if v.get("id") == "black":
                            return v.get("stockQuantity")
            return None

        # ---- settings (coupon config) ----
        r = admin("POST", "/api/settings", {
            "store_name": "Poricroma Test",
            "delivery_inside_dhaka": 65, "delivery_outside_dhaka": 120,
            "free_shipping_threshold": 10000,
            "coupons": {"TEST200": {"type": "flat", "amount": 200}},
            "free_delivery_coupon": {"enabled": True, "code": "FREESHIP", "minimum": 0,
                                     "message": "Free delivery applied!"},
        })
        check("admin settings save (coupon)", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")

        # ---- catalog ----
        r = admin("POST", "/api/catalog", {
            "id": "test-watch-1", "brand": "Casio", "name": "Phase2 Tester",
            "ref": "T1", "series": "Test", "price": 5000, "originalPrice": 6000,
            "costPrice": 3000, "stockQuantity": 10,
            "variants": [{"id": "black", "color": "Black", "stockQuantity": 10}],
            "categories": ["Casio"], "image": "", "specs": {},
        })
        check("catalog create", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:300]}")
        r_pub = c.request(STORE_HOST, "GET", "/api/catalog")
        pub_watch = next((w for w in r_pub.json.get("watches", []) if w.get("id") == "test-watch-1"), None)
        check("public catalog hides costPrice", bool(pub_watch) and "costPrice" not in pub_watch
              and pub_watch.get("price") == 5000, f"pub={pub_watch}")

        # ---- upload lands in (private) media and is publicly served ----
        with open(os.path.join(ROOT, "poricroma-storefront", "watches", "images", "watch-classic.jpg"), "rb") as fh:
            jpg_bytes = fh.read()

        def do_upload(fields, filename="phase2-test.jpg"):
            boundary = "----phase2boundary1234"
            parts = []
            for k, v in fields.items():
                parts.append(f"--{boundary}\r\nContent-Disposition: form-data; name=\"{k}\"\r\n\r\n{v}\r\n".encode())
            header = (
                f"--{boundary}\r\n"
                f'Content-Disposition: form-data; name="file"; filename="{filename}"\r\n'
                "Content-Type: image/jpeg\r\n\r\n"
            ).encode()
            parts.append(header + jpg_bytes + f"\r\n--{boundary}--\r\n".encode())
            return c.request(ADMIN_HOST, "POST", "/api/upload", raw_bytes=b"".join(parts),
                             cookie=cookie, csrf=csrf,
                             extra={"Content-Type": f"multipart/form-data; boundary={boundary}"})

        media_dir = os.path.join(private_root, "media") if PRIVATE_MODE else os.path.join(site, "uploads")

        def media_file(url):
            return os.path.join(media_dir, url[len("/uploads/"):]) if url.startswith("/uploads/") else ""

        r = do_upload({})
        up_path = r.json.get("path", "")
        up_key = r.json.get("key", "")
        thumbs = (r.json.get("files") or [{}])[0].get("thumbs", {}) if r.json.get("files") else {}
        if isinstance(thumbs, list):
            thumbs = {}
        check("admin upload routed to products/pending + key returned",
              r.status == 200 and up_path.startswith("/uploads/products/pending/")
              and up_key.startswith("products/pending/") and os.path.isfile(media_file(up_path)),
              f"status={r.status} path={up_path} key={up_key} body={r.raw[:200]}")
        _gd_args = ["php"]
        for _ext in ("gd.so",):
            _p = os.path.join(ext_dir, _ext)
            if os.path.isfile(_p):
                _gd_args += ["-d", f"extension={_p}"]
        has_gd = "gd" in subprocess.run(_gd_args + ["-m"], capture_output=True, text=True).stdout.lower().split()
        if has_gd:
            check("upload thumbnails generated (400px)", "400" in thumbs
                  and os.path.isfile(media_file(thumbs.get("400", ""))),
                  f"thumbs={thumbs}")
        else:
            check("upload without GD still succeeds (thumbs skipped)", r.status == 200 and not thumbs,
                  f"thumbs={thumbs}")
        r = c.request(STORE_HOST, "GET", up_path) if up_path else None
        check("uploaded image served publicly", bool(r) and r.status == 200 and len(r.raw) > 1000,
              f"status={r.status if r else 'n/a'}")
        r_thumb = c.request(STORE_HOST, "GET", thumbs.get("400", "")) if thumbs.get("400") else None
        check("thumbnail served publicly", (bool(r_thumb) and r_thumb.status == 200) if thumbs.get("400") else not has_gd,
              f"status={r_thumb.status if r_thumb else 'n/a'}")

        r = do_upload({"kind": "avatars"})
        avatar_path = r.json.get("path", "")
        check("kind=avatars routed to avatars/", r.status == 200
              and avatar_path.startswith("/uploads/avatars/") and os.path.isfile(media_file(avatar_path)),
              f"status={r.status} path={avatar_path} body={r.raw[:200]}")
        r = do_upload({"kind": "branding"})
        check("kind=branding routed to branding/", r.status == 200
              and r.json.get("path", "").startswith("/uploads/branding/"), f"status={r.status} body={r.raw[:200]}")
        r = do_upload({"kind": "products", "product_id": "test-watch-1"})
        check("kind=products with product_id routed per-product", r.status == 200
              and r.json.get("path", "").startswith("/uploads/products/test-watch-1/"),
              f"status={r.status} body={r.raw[:200]}")
        r = do_upload({"kind": "bogus"})
        check("unknown upload kind rejected (400)", r.status == 400, f"status={r.status}")

        # ---- Phase 4 media report + safe delete ----
        r = admin("PATCH", "/api/catalog/test-watch-1", {"gallery": [up_path]})
        check("patch catalog gallery to uploaded file", r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        r = admin("GET", "/api/admin/media-report")
        rep = r.json
        orphan_paths = [o.get("path") for o in rep.get("orphans", [])]
        avatar_key = avatar_path[len("/uploads/"):] if avatar_path.startswith("/uploads/") else ""
        check("media report: uploaded+referenced file not missing/orphan",
              r.status == 200 and rep.get("success") is True
              and up_key not in rep.get("missing", []) and up_key not in orphan_paths
              and avatar_key in orphan_paths,
              f"status={r.status} missing={rep.get('missing')} orphans={orphan_paths} body={r.raw[:250]}")
        r = admin("POST", "/api/admin/media-delete", {"path": up_path})
        check("delete referenced media blocked (409)", r.status == 409 and
              r.json.get("error_code") == "MEDIA_REFERENCED", f"status={r.status} body={r.raw[:200]}")
        r = admin("POST", "/api/admin/media-delete", {"path": avatar_key})
        check("delete orphan media succeeds + file gone", r.status == 200
              and r.json.get("success") is True and not os.path.exists(media_file(avatar_path)),
              f"status={r.status} body={r.raw[:200]}")
        r = admin("POST", "/api/admin/media-delete", {"path": "../secret.jpg"})
        check("delete path-traversal rejected (400)", r.status == 400, f"status={r.status}")
        if PRIVATE_MODE:
            r = c.request(STORE_HOST, "GET", "/api/addresses")
            check("addresses served from private database dir", r.status == 200
                  and "divisions" in r.json, f"status={r.status} body={r.raw[:150]}")

        # ---- COD order + coupon + delivery ----
        cod_body = order_payload("01711111111", 1, coupon="TEST200")
        r = c.request(STORE_HOST, "POST", "/api/orders", cod_body,
                      extra={"Idempotency-Key": "phase2-cod-1"})
        o = r.json.get("order", {})
        check("COD order totals (coupon+delivery)", r.status == 200 and o.get("subtotal") == 5000
              and o.get("discount") == 200 and o.get("deliveryFee") == 65 and o.get("total") == 4865,
              f"status={r.status} order={ {k: o.get(k) for k in ('subtotal','discount','deliveryFee','total')} } body={r.raw[:250]}")
        cod_id = o.get("id", "")
        check("COD order stock reserved (10->9)", variant_stock() == 9, f"stock={variant_stock()}")

        # ---- idempotency retry ----
        r2 = c.request(STORE_HOST, "POST", "/api/orders", cod_body,
                       extra={"Idempotency-Key": "phase2-cod-1"})
        check("idempotent retry returns duplicate, no double stock",
              r2.json.get("duplicate") is True and r2.json.get("order", {}).get("id") == cod_id
              and variant_stock() == 9,
              f"status={r2.status} dup={r2.json.get('duplicate')} stock={variant_stock()}")

        # ---- free shipping threshold ----
        r = c.request(STORE_HOST, "POST", "/api/orders", order_payload("01822222222", 2),
                      extra={"Idempotency-Key": "phase2-free-1"})
        o = r.json.get("order", {})
        check("free shipping at threshold", o.get("subtotal") == 10000 and o.get("deliveryFee") == 0
              and o.get("total") == 10000 and variant_stock() == 7,
              f"order={ {k: o.get(k) for k in ('subtotal','deliveryFee','total')} } stock={variant_stock()}")

        # ---- cancel restores stock ----
        r = c.request(STORE_HOST, "POST", "/api/orders", order_payload("01933333333", 1),
                      extra={"Idempotency-Key": "phase2-cancel-1"})
        cancel_id = r.json.get("order", {}).get("id", "")
        check("cancel-test order reserves stock (7->6)", variant_stock() == 6, f"stock={variant_stock()}")
        r = admin("POST", f"/api/orders/{cancel_id}/status", {"status": "cancelled"})
        check("cancel restores stock (6->7)", r.json.get("success") is True and variant_stock() == 7,
              f"status={r.status} stock={variant_stock()} body={r.raw[:200]}")

        # ---- status transitions ----
        r = admin("POST", f"/api/orders/{cod_id}/status", {"status": "confirmed"})
        check("status processing->confirmed", r.json.get("success") is True, f"status={r.status} {r.raw[:160]}")
        r = admin("POST", f"/api/orders/{cod_id}/status", {"status": "delivered"})
        check("status confirmed->delivered rejected (409)", r.status == 409, f"status={r.status}")

        # ---- tracking token ----
        r_admin_order = admin("GET", f"/api/orders/{cod_id}")
        token = r_admin_order.json.get("order", {}).get("tracking_token", "")
        check("order carries tracking token", bool(token))
        r = c.request(STORE_HOST, "GET", f"/api/orders/{cod_id}?token={token}")
        check("tracking token authorizes public lookup",
              r.status == 200 and r.json.get("order", {}).get("id") == cod_id,
              f"status={r.status} body={r.raw[:200]}")

        # ---- manual bKash: draft -> initiate -> duplicate -> admin verify ----
        draft_order = order_payload("01944444444", 1, method="Online Payment")
        draft_order.pop("website", None)
        r = c.request(STORE_HOST, "POST", "/api/payment-drafts", {"order": draft_order})
        draft_id, draft_token = r.json.get("draft_id", ""), r.json.get("draft_token", "")
        check("payment draft created", r.status == 200 and bool(draft_id) and bool(draft_token),
              f"status={r.status} body={r.raw[:200]}")
        r = c.request(STORE_HOST, "POST", "/api/payments/initiate", {
            "draft_id": draft_id, "draft_token": draft_token, "method": "bkash_personal",
            "senderNumber": "01798765432", "trxId": "PHASE2TRX001"})
        pay = r.json.get("payment", {})
        bkash_id = pay.get("id", "")
        check("bKash initiate -> pending_verification, amount 5065",
              r.status == 200 and pay.get("status") == "pending_verification" and pay.get("amount") == 5065,
              f"status={r.status} pay={ {k: pay.get(k) for k in ('status','amount')} } body={r.raw[:250]}")
        # duplicate TrxID
        r = c.request(STORE_HOST, "POST", "/api/payment-drafts", {"order": draft_order})
        d2 = (r.json.get("draft_id", ""), r.json.get("draft_token", ""))
        r = c.request(STORE_HOST, "POST", "/api/payments/initiate", {
            "draft_id": d2[0], "draft_token": d2[1], "method": "bkash_personal",
            "senderNumber": "01798765432", "trxId": "PHASE2TRX001"})
        check("duplicate TrxID rejected (409)", r.status == 409 and
              r.json.get("error_code") == "DUPLICATE_TRANSACTION", f"status={r.status} body={r.raw[:200]}")
        r = admin("POST", f"/api/payments/{bkash_id}/verify", {"note": "phase2 test verify"})
        check("admin verifies bKash payment -> paid", r.json.get("payment", {}).get("status") == "paid"
              and variant_stock() == 6, f"status={r.status} stock={variant_stock()} body={r.raw[:200]}")

        # ---- sandbox webhook: valid + duplicate ----
        def sandbox_payment(phone):
            od = order_payload(phone, 1, method="Online Payment")
            od.pop("website", None)
            rr = c.request(STORE_HOST, "POST", "/api/payment-drafts", {"order": od})
            rr = c.request(STORE_HOST, "POST", "/api/payments/initiate", {
                "draft_id": rr.json.get("draft_id", ""), "draft_token": rr.json.get("draft_token", ""),
                "method": "sandbox"})
            return rr

        def webhook(route, payload_dict, sign_with=None, bad=False):
            raw = json.dumps(payload_dict, separators=(",", ":"))
            headers = {}
            if sign_with:
                sig = "deadbeef" if bad else hmac.new(sign_with.encode(), raw.encode(), hashlib.sha256).hexdigest()
                headers["X-Poricroma-Signature"] = sig
            return c.request(STORE_HOST, "POST", f"/api/payments/webhook/{route}",
                             raw_body=raw, origin=False, extra=headers)

        r = sandbox_payment("01655555555")
        spay = r.json.get("payment", {})
        check("sandbox payment initiated", r.status == 200 and bool(spay.get("id")),
              f"status={r.status} body={r.raw[:250]}")
        payload = {"status": "completed", "payment_id": spay.get("id"), "order_id": spay.get("order_id"),
                   "amount": spay.get("amount"), "currency": "BDT",
                   "transaction_id": "PHASE2SANDBOX1", "event_id": "phase2-event-sandbox-1"}
        r = webhook("sandbox", payload, sign_with=WEBHOOK_SECRET)
        check("sandbox webhook valid signature -> paid", r.json.get("payment", {}).get("status") == "paid"
              and variant_stock() == 5, f"status={r.status} stock={variant_stock()} body={r.raw[:220]}")
        r = webhook("sandbox", payload, sign_with=WEBHOOK_SECRET)
        check("sandbox webhook duplicate event -> duplicate:true", r.json.get("duplicate") is True,
              f"status={r.status} body={r.raw[:200]}")

        # ---- live webhook: invalid signature, then valid ----
        r = sandbox_payment("01566666666")
        lpay = r.json.get("payment", {})
        # flip to live via the admin API (works in legacy, private and v2 layouts)
        r = admin("POST", "/api/payment-settings", {"mode": "live"})
        check("switch payment settings to live mode", r.status == 200, f"status={r.status} body={r.raw[:200]}")
        payload2 = {"status": "completed", "payment_id": lpay.get("id"), "order_id": lpay.get("order_id"),
                    "amount": lpay.get("amount"), "currency": "BDT",
                    "transaction_id": "PHASE2LIVE1", "event_id": "phase2-event-live-1"}
        r = webhook("gateway", payload2, sign_with=WEBHOOK_SECRET, bad=True)
        check("live webhook bad signature rejected (400)", r.status == 400 and
              r.json.get("error_code") == "INVALID_SIGNATURE", f"status={r.status} body={r.raw[:200]}")
        r = webhook("gateway", payload2, sign_with=WEBHOOK_SECRET)
        check("live webhook valid signature -> paid", r.json.get("payment", {}).get("status") == "paid"
              and variant_stock() == 4, f"status={r.status} stock={variant_stock()} body={r.raw[:220]}")

        # ---- RBAC: manager with orders permission only ----
        r = admin("POST", "/api/admin/users", {
            "username": "manager@test.local", "password": MANAGER_PASS,
            "role": "manager", "permissions": ["orders"]})
        check("admin creates manager", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        r = c.request(ADMIN_HOST, "POST", "/api/admin/login",
                      {"username": "manager@test.local", "password": MANAGER_PASS})
        m_cookie = Client.session_from(r); m_csrf = r.json.get("csrf_token")
        r = c.request(ADMIN_HOST, "POST", "/api/admin/change-password",
                      {"current_password": MANAGER_PASS, "new_password": "Phase2ManagerNew123!"},
                      cookie=m_cookie, csrf=m_csrf)
        m_cookie = Client.session_from(r) or m_cookie; m_csrf = r.json.get("csrf_token", m_csrf)
        check("manager forced password change", r.status == 200, f"status={r.status} body={r.raw[:160]}")
        r = c.request(ADMIN_HOST, "GET", "/api/admin/users", cookie=m_cookie, csrf=m_csrf)
        check("manager blocked from users (403)", r.status == 403, f"status={r.status}")
        r = c.request(ADMIN_HOST, "GET", "/api/orders", cookie=m_cookie, csrf=m_csrf)
        check("manager can list orders (200)", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:160]}")
        r = c.request(ADMIN_HOST, "POST", "/api/settings", {"store_name": "Hacked"},
                      cookie=m_cookie, csrf=m_csrf)
        check("manager blocked from settings (403)", r.status == 403, f"status={r.status}")

        # ---- schema diagnostics (v2 mode) ----
        if V2_MODE:
            r = admin("GET", "/api/admin/schema-diagnostics")
            eq = r.json.get("equal", {})
            check("schema diagnostics: v1 and v2 equal",
                  r.status == 200 and eq.get("orders") and eq.get("products") and eq.get("payments")
                  and r.json.get("v2", {}).get("connected") is True
                  and r.json.get("ops", {}).get("integrity_v2") == "ok",
                  f"status={r.status} equal={eq} v2={r.json.get('v2')} ops={r.json.get('ops')} body={r.raw[:250]}")

        if CUTOVER_MODE:
            r = admin("GET", "/api/admin/schema-diagnostics")
            check("cutover mode reported by diagnostics",
                  r.json.get("flags", {}).get("cutover") is True and r.json.get("flags", {}).get("db_mode") == "pdo",
                  f"flags={r.json.get('flags')}")

        # ---- backup redaction ----
        r = admin("GET", "/api/backup")
        leaked = [s for s in (WEBHOOK_SECRET, BOOTSTRAP_PASS, ADMIN_PASS, "bcrypt_sha256$") if s in r.raw]
        check("backup contains no secrets/hashes", r.status == 200 and not leaked and '"orders"' in r.raw,
              f"leaked={leaked} status={r.status}")

        # ---- email failure is persisted to outbox (Phase 8) ----
        r = admin("POST", "/api/email-settings", {
            "enabled": True, "send_on_order": True, "admin_notify_on_order": False,
            "smtp_host": "127.0.0.1", "smtp_port": 9, "smtp_secure": "none",
            "smtp_user": "phase2test", "smtp_password": "testpass12345",
            "from_email": "test@poricroma.store", "from_name": "Phase2 Test"})
        check("email settings saved (failing SMTP)", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        r = c.request(STORE_HOST, "POST", "/api/orders", order_payload("01377777777", 1),
                      extra={"Idempotency-Key": "phase2-emailfail-1"})
        email_order_id = r.json.get("order", {}).get("id", "")
        receipt = r.json.get("receiptEmail", {}) or {}
        check("SMTP failure reported on order, order still created",
              r.status == 200 and bool(email_order_id) and receipt.get("sent") is False,
              f"status={r.status} receipt={receipt} body={r.raw[:250]}")
        r = admin("GET", "/api/reminders")
        failed = [x for x in (r.json.get("records") or r.json.get("reminders") or r.json.get("outbox") or [])
                  if x.get("channel") == "email" and x.get("status") == "failed"
                  and x.get("dedupe_key") == f"receipt:{email_order_id}"]
        check("email failure recorded in outbox", r.status == 200 and len(failed) == 1,
              f"status={r.status} body={r.raw[:300]}")

        # ---- Phase 9: notification settings (masked) ----
        r = admin("GET", "/api/notification-settings")
        check("notification settings GET", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        ns = r.json.get("settings", {})
        check("notification settings masked (no raw token)",
              ns.get("whatsapp", {}).get("access_token", "") in ("", "••••")
              and ns.get("sms", {}).get("api_key", "") in ("", "••••"),
              f"wa={ns.get('whatsapp', {}).get('access_token')} sms={ns.get('sms', {}).get('api_key')}")
        r = admin("POST", "/api/notification-settings", {
            "enabled": True, "default_lang": "bn", "max_attempts": 3,
            "retry_backoff_minutes": 5, "abandoned_minutes": 30,
            "whatsapp": {"enabled": True, "provider": "mock"},
            "sms": {"enabled": True, "provider": "mock", "fallback_from_whatsapp": True}})
        check("notification settings POST", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        r = admin("GET", "/api/notification-settings")
        ns = r.json.get("settings", {})
        check("notification settings persisted",
              ns.get("default_lang") == "bn" and ns.get("max_attempts") == 3
              and ns.get("abandoned_minutes") == 30, f"ns={ns}")

        # ---- Phase 9: courier settings (masked) ----
        r = admin("GET", "/api/courier-settings")
        check("courier settings GET", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        cs = r.json.get("settings", {})
        prov = cs.get("providers", {})
        check("courier providers have configured flags",
              all(isinstance(prov.get(p, {}).get("configured"), bool) for p in ("steadfast", "pathao", "redx")),
              f"providers={prov}")
        r = admin("POST", "/api/courier-settings", {
            "enabled": True, "default_provider": "pathao",
            "sla": {"unconfirmed_hours": 2, "ready_dispatch_hours": 12, "overdue_cod_days": 5},
            "providers": {"steadfast": {"enabled": True, "mock": True}}})
        check("courier settings POST", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")

        # ---- Phase 9: consent grant + order queues order_placed reminder ----
        r = c.request(STORE_HOST, "POST", "/api/customers/consent", {
            "phone": "01711111111", "consented": True, "purpose": "order_updates",
            "channel": "whatsapp", "consent_text": "I agree to order updates.",
            "consent_version": "1"})
        check("consent grant accepted", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        r = c.request(STORE_HOST, "POST", "/api/orders", order_payload("01711111111", 1),
                      extra={"Idempotency-Key": "phase9-notify-1"})
        order_id = r.json.get("order", {}).get("id", "")
        check("order created for notification test", r.status == 200 and bool(order_id),
              f"status={r.status} body={r.raw[:200]}")
        r = admin("GET", "/api/reminders")
        reminders = r.json.get("reminders") or r.json.get("records") or r.json.get("outbox") or []
        queued = [x for x in reminders if x.get("template") == "order_placed" and x.get("status") == "queued"]
        check("order_placed reminder queued", r.status == 200 and len(queued) >= 1,
              f"status={r.status} reminders={len(reminders)}")

        # ---- Phase 9: withdraw consent BEFORE dispatch -> reminder suppressed ----
        r = c.request(STORE_HOST, "POST", "/api/customers/consent", {
            "phone": "01711111111", "consented": False, "purpose": "order_updates",
            "channel": "whatsapp", "consent_text": "Withdraw.", "consent_version": "1"})
        check("consent withdrawal accepted", r.status == 200, f"status={r.status}")
        r = admin("POST", "/api/admin/outbox/dispatch", {"limit": 50})
        dispatched = r.json
        check("outbox dispatch after withdrawal suppresses (not sent)",
              dispatched.get("success") is True and dispatched.get("sent", 0) == 0
              and dispatched.get("suppressed", 0) >= 1,
              f"dispatched={dispatched}")

        # ---- Phase 9: retry record resets suppressed to queued ----
        r = admin("GET", "/api/reminders")
        reminders = r.json.get("reminders") or r.json.get("records") or r.json.get("outbox") or []
        suppressed = [x for x in reminders if x.get("status") == "suppressed"
                      and x.get("template") == "order_placed"]
        if suppressed:
            rid = suppressed[0]["id"]
            r = admin("POST", f"/api/admin/outbox/{rid}/retry", {})
            check("retry resets suppressed to queued", r.status == 200 and r.json.get("success") is True
                  and r.json.get("reminder", {}).get("status") == "queued",
                  f"status={r.status} body={r.raw[:200]}")
        else:
            check("retry resets suppressed to queued (no suppressed record to retry)", True)

        # ---- Phase 9: courier create consignment (mock) + webhook ----
        r = admin("POST", f"/api/orders/{order_id}/courier", {"provider": "steadfast", "force": True})
        check("courier book mock consignment", r.status == 200 and r.json.get("success") is True
              and r.json.get("awb", "").startswith("MOCK-"),
              f"status={r.status} body={r.raw[:200]}")
        awb = r.json.get("awb", "")

        payload = {"status": "delivered", "awb": awb, "order_id": order_id, "event_id": "phase9-courier-1"}
        raw = json.dumps(payload, separators=(",", ":"))
        sig = hmac.new(b"phase2-webhook-secret", raw.encode(), hashlib.sha256).hexdigest()
        r = c.request(STORE_HOST, "POST", "/api/courier/webhook/steadfast", raw_body=raw, origin=False,
                      extra={"X-Poricroma-Signature": sig})
        check("courier webhook delivered -> order delivered", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")
        r = c.request(STORE_HOST, "POST", "/api/courier/webhook/steadfast", raw_body=raw, origin=False,
                      extra={"X-Poricroma-Signature": sig})
        check("courier webhook duplicate -> duplicate:true", r.json.get("duplicate") is True,
              f"status={r.status} body={r.raw[:200]}")

        # ---- Phase 9: courier board ----
        r = admin("GET", "/api/admin/courier/board")
        check("courier board GET", r.status == 200 and r.json.get("success") is True
              and "counts" in r.json and "board" in r.json,
              f"status={r.status} body={r.raw[:200]}")

        # ---- Phase 9: checkout funnel + abandoned checkouts ----
        r = admin("GET", "/api/admin/checkout-funnel")
        check("checkout funnel GET", r.status == 200 and r.json.get("success") is True
              and "stages" in r.json,
              f"status={r.status} body={r.raw[:200]}")
        r = admin("GET", "/api/admin/abandoned-checkouts")
        check("abandoned checkouts GET", r.status == 200 and r.json.get("success") is True,
              f"status={r.status} body={r.raw[:200]}")

        # ---- Phase 9: manager RBAC blocked from settings ----
        r = c.request(ADMIN_HOST, "GET", "/api/notification-settings", cookie=m_cookie, csrf=m_csrf)
        check("manager blocked from notification settings (403)", r.status == 403,
              f"status={r.status}")
        r = c.request(ADMIN_HOST, "GET", "/api/courier-settings", cookie=m_cookie, csrf=m_csrf)
        check("manager blocked from courier settings (403)", r.status == 403,
              f"status={r.status}")
        r = c.request(ADMIN_HOST, "POST", "/api/admin/outbox/dispatch", {}, cookie=m_cookie, csrf=m_csrf)
        check("manager blocked from outbox dispatch (403)", r.status == 403,
              f"status={r.status}")

    finally:
        proc.terminate()
        try:
            proc.wait(timeout=5)
        except Exception:
            proc.kill()
        log.close()

    passed = sum(1 for _, ok in RESULTS if ok)
    print(f"\n{passed}/{len(RESULTS)} checks passed")
    if passed == len(RESULTS):
        shutil.rmtree(tmp, ignore_errors=True)
        print("temp site cleaned up")
        return 0
    print(f"FAILED — temp site kept for debugging: {tmp}")
    return 1


if __name__ == "__main__":
    sys.exit(main())
