#!/usr/bin/env python3
"""Run an installed SDK under a reusable two-worker web pool with loopback-only peers."""

import argparse
from concurrent.futures import ThreadPoolExecutor
import grp
import hashlib
import http.client
import http.server
import json
import os
from pathlib import Path
import pwd
import shutil
import socket
import ssl
import struct
import subprocess
import tempfile
import threading
import time


SDK = Path(__file__).resolve().parents[3]
COMPOSER = (shutil.which("php85") or "php", "/usr/local/share/composer.phar")
HOST = "core.sdk-probe.invalid"
ALIAS = "alias.sdk-probe.invalid"
HOST6 = "v6.sdk-probe.invalid"
CONTEXT = "ctx_" + "a" * 64


def install(root, supplied_archive):
    env = dict(os.environ, COMPOSER_ALLOW_SUPERUSER="1", COMPOSER_DISABLE_NETWORK="1",
               COMPOSER_ROOT_VERSION="dev-qualification",
               COMPOSER_HOME=str(root / "composer-home"))
    manifest = json.loads((SDK / "composer.json").read_text())
    archive = root / "direct.zip"
    if supplied_archive is None:
        subprocess.run([*COMPOSER, "archive", "--format=zip", f"--dir={root}", "--file=direct",
                        "--no-plugins", "--no-scripts"], cwd=SDK, env=env, check=True)
    else:
        shutil.copyfile(supplied_archive, archive)
    package = {name: manifest[name] for name in ("name", "type", "require", "autoload")}
    package.update(version="dev-qualification", dist={"type": "zip", "url": archive.as_uri()})
    consumer = root / "consumer"
    consumer.mkdir()
    (consumer / "composer.json").write_text(json.dumps({
        "repositories": [{"type": "package", "package": package}, {"packagist.org": False}],
        "require": {"vat-engine/sdk": "dev-qualification"},
        "config": {"allow-plugins": False},
    }))
    subprocess.run([*COMPOSER, "update", "--prefer-dist", "--no-dev", "--no-audit", "--no-progress",
                    "--no-interaction", "--no-plugins", "--no-scripts"], cwd=consumer, env=env, check=True)
    lock = json.loads((consumer / "composer.lock").read_text())
    assert [item["name"] for item in lock["packages"]] == ["vat-engine/sdk"] and not lock["packages-dev"]
    shutil.copyfile(Path(__file__).with_name("request.php"), consumer / "request.php")
    cases = json.loads((SDK / "contract/fixtures/cases.json").read_text())["cases"]
    fixture = next(case for case in cases if case["id"] == "supply-replay")["exchanges"]
    supply = json.loads(fixture[0]["request"]["body"])
    # Complete the explicit historical facts required for replay without changing the shared fixture.
    supply["event"].update(supplier_establishment_country="DE", dispatch_country="DE")
    body = json.dumps(supply, separators=(",", ":"), ensure_ascii=False).encode()
    (consumer / "supply.json").write_bytes(body)
    print(json.dumps({"composerArchiveSha256": hashlib.sha256(archive.read_bytes()).hexdigest(),
                      "requestSha256": hashlib.sha256(body).hexdigest()}), flush=True)
    return consumer, body, fixture


def dns_name(host):
    return b"".join(bytes([len(part)]) + part.encode() for part in host.split(".")) + b"\0"


def dns_record(name, kind, value):
    return name + struct.pack("!HHIH", kind, 1, 0, len(value)) + value


class Peers:
    def __init__(self, root, consumer, fixture):
        self.mode = "health"
        self.ipv4 = "127.0.0.1"
        self.dns_seen = []
        self.http_seen = []
        self.phase_start = 0
        self.fixture = fixture
        self.lock = threading.Lock()
        self.dns = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.dns.bind(("127.0.0.1", 53))
        # This file belongs to the disposable, network-none test container.
        Path("/etc/resolv.conf").write_text("nameserver 127.0.0.1\noptions ndots:1 timeout:1 attempts:2\n")
        self.start(self.resolve)
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=synthetic SDK peer", "-addext",
                        f"subjectAltName=DNS:{HOST},DNS:{HOST6},IP:127.0.0.1",
                        "-keyout", str(root / "peer.key"), "-out", str(consumer / "peer.pem")],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        self.tls.load_cert_chain(consumer / "peer.pem", root / "peer.key")
        primary = self.listen("127.0.0.1", 0)
        self.listen("127.0.0.2", primary.server_port)
        self.listen("::1", primary.server_port)
        self.port = primary.server_port
        (consumer / "port").write_text(str(self.port))

    @staticmethod
    def start(function):
        threading.Thread(target=function, daemon=True).start()

    def resolve(self):
        while True:
            packet, peer = self.dns.recvfrom(1024)
            end = 12
            labels = []
            while packet[end]:
                size = packet[end]
                labels.append(packet[end + 1:end + 1 + size].decode())
                end += size + 1
            end += 1
            host = ".".join(labels)
            kind, _ = struct.unpack_from("!HH", packet, end)
            if host.endswith(".sdk-probe.invalid"):
                self.dns_seen.append((host, kind))
            if self.mode in ("connect", "logical", "cancel", "dns-retry", "strict-dns"):
                continue
            records = []
            owner = b"\xc0\x0c"
            if host == HOST and self.mode == "cname":
                owner = dns_name(ALIAS)
                records.append(dns_record(b"\xc0\x0c", 5, owner))
            if kind == 1 and host != HOST6:
                records.append(dns_record(owner, 1, socket.inet_pton(socket.AF_INET, self.ipv4)))
            if kind == 28 and host == HOST6:
                records.append(dns_record(owner, 28, socket.inet_pton(socket.AF_INET6, "::1")))
            envelope = struct.pack("!HHHHH", 0x8180, 1, len(records), 0, 0)
            self.dns.sendto(packet[:2] + envelope + packet[12:end + 4] + b"".join(records), peer)

    def listen(self, address, port):
        peer = self

        class Server(http.server.ThreadingHTTPServer):
            address_family = socket.AF_INET6 if ":" in address else socket.AF_INET

            def server_bind(self):
                if self.address_family == socket.AF_INET6:
                    self.socket.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 1)
                super().server_bind()

        class Handler(http.server.BaseHTTPRequestHandler):
            def log_message(self, *_):
                pass

            def handle_one_request(self):
                try:
                    super().handle_one_request()
                except (BrokenPipeError, ConnectionResetError, ssl.SSLError):
                    if peer.mode not in ("untrusted", "hostname"):
                        raise
                    self.close_connection = True

            def do_GET(self):
                self.handle_request(b"")

            def do_POST(self):
                self.handle_request(self.rfile.read(int(self.headers["Content-Length"])))

            def handle_request(self, body):
                headers = {key.lower(): value for key, value in self.headers.items()}
                entry = (self.command, self.path, address, headers, body)
                with peer.lock:
                    peer.http_seen.append(entry)
                    ordinal = peer.http_seen[peer.phase_start:].count(entry)
                status = 200
                response = b'{"status":"okay"}'
                self.close_connection = True
                if peer.mode == "warm":
                    time.sleep(0.10)
                if self.path == "/v1/auth/context":
                    if peer.mode == "late":
                        time.sleep(30.05)
                    context = "ctx_" + "b" * 64 if peer.mode == "mismatch" else CONTEXT
                    response = json.dumps({"context_id": context, "environment": "production",
                                           "scopes": ["full"]}).encode()
                elif self.path == "/v1/supplies":
                    if peer.mode == "lost-single" or (peer.mode == "retry" and ordinal == 1):
                        return  # Complete request recorded, with no response bytes or HTTP redirect.
                    if peer.mode == "late":
                        status, response = 503, b'{"error":"unavailable","detail":"synthetic-echoed-detail"}'
                    elif peer.mode == "assertion":
                        status, response = 403, b'{"error":"auth_context_mismatch","detail":"synthetic-echoed-detail"}'
                    elif peer.mode == "redirect":
                        status = 307
                    else:
                        step = 1 if peer.mode == "retry" else 0
                        recorded = peer.fixture[step]["response"]
                        status, response = recorded["status"], recorded["body"].encode()
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                self.send_header("Cache-Control", "private, no-store")
                self.send_header("X-VAT-Environment", "production")
                if status == 307:
                    self.send_header("Location", f"https://127.0.0.1:{peer.port}/forbidden")
                self.send_header("Content-Length", str(len(response)))
                self.end_headers()
                self.wfile.write(response)

        server = Server((address, port), Handler)
        server.socket = self.tls.wrap_socket(server.socket, server_side=True)
        self.start(server.serve_forever)
        return server


def start_pool(root, consumer, apache, missing_curl=False):
    with socket.socket() as reservation:
        reservation.bind(("127.0.0.1", 0))
        port = reservation.getsockname()[1]
    conf = root / "pool.conf"
    if apache:
        conf.write_text(f"""ServerRoot /var/www
ServerName localhost
PidFile {root}/apache.pid
Listen 127.0.0.1:{port}
ErrorLog /dev/stderr
LoadModule mpm_prefork_module /usr/lib/apache2/mod_mpm_prefork.so
LoadModule unixd_module /usr/lib/apache2/mod_unixd.so
LoadModule authz_core_module /usr/lib/apache2/mod_authz_core.so
LoadModule php_module /usr/lib/apache2/mod_php85.so
User apache
Group apache
StartServers 2
MinSpareServers 1
MaxSpareServers 2
ServerLimit 2
MaxRequestWorkers 2
MaxConnectionsPerChild 0
KeepAlive Off
DocumentRoot "{consumer}"
<Directory "{consumer}">
    Require all granted
    <Files "request.php">
        SetHandler application/x-httpd-php
    </Files>
</Directory>
php_admin_flag zend.exception_ignore_args Off
""")
        command = ["httpd", "-DFOREGROUND", "-f", str(conf)]
    else:
        group = grp.getgrgid(pwd.getpwnam("nobody").pw_gid).gr_name
        conf.write_text(f"""[global]
error_log = /dev/stderr
[qualification]
user = nobody
group = {group}
listen = 127.0.0.1:{port}
pm = static
pm.max_children = 2
pm.max_requests = 0
request_terminate_timeout = 45s
php_admin_flag[zend.exception_ignore_args] = off
""")
        command = [shutil.which("php-fpm85") or "php-fpm"]
        if missing_curl:
            command.append("-n")
        command.extend(["-F", "-y", str(conf)])
    return subprocess.Popen(command), port


def wait_pool(master, port):
    for _ in range(60):
        assert master.poll() is None, "web pool exited during startup"
        try:
            with socket.create_connection(("127.0.0.1", port), timeout=0.1):
                return
        except ConnectionRefusedError:
            time.sleep(0.1)
    raise RuntimeError("web pool unavailable")


def web_request(consumer, port, apache, mode):
    if apache:
        connection = http.client.HTTPConnection("127.0.0.1", port, timeout=46)
        try:
            connection.request("GET", "/request.php?mode=" + mode)
            response = connection.getresponse()
            content = response.read()
            assert response.status == 200, (response.status, content)
        finally:
            connection.close()
    else:
        env = dict(os.environ, SCRIPT_FILENAME=str(consumer / "request.php"), REQUEST_METHOD="GET",
                   QUERY_STRING="mode=" + mode, GATEWAY_INTERFACE="CGI/1.1")
        raw = subprocess.check_output(["cgi-fcgi", "-bind", "-connect", f"127.0.0.1:{port}"], env=env, timeout=46)
        content = raw.split(b"\r\n\r\n", 1)[1]
    return json.loads(content)


def qualify(consumer, port, profile, peer, body):
    apache = profile == "apache"
    if profile in ("mismatched", "threaded", "missing-curl"):
        row = web_request(consumer, port, apache, "health")
        missing = profile == "missing-curl"
        expected = "curl_unavailable" if missing else "unsupported_web_profile"
        assert row["result"] == expected and row["installed"] and row["asyncDns"] != missing, row
        assert row["sapi"] == "fpm-fcgi" and row["redacted"] and not row["events"], row
        if profile == "mismatched":
            assert row["libcurl"] == "8.23.0" and row["ares"] == "1.34.9", row
        else:
            assert not row["ares"], row
            if missing:
                assert row["libcurl"] is None, row
        assert not peer.dns_seen and not peer.http_seen
        print(json.dumps({profile: row, "dnsQueries": len(peer.dns_seen),
                          "httpRequests": len(peer.http_seen)}), flush=True)
        return
    rows = []

    def exercise(mode, expected, size=1, http_count=0, dns=True, bounds=None):
        peer.mode = mode
        old_dns, old_http = len(peer.dns_seen), len(peer.http_seen)
        peer.phase_start = old_http
        with ThreadPoolExecutor(max_workers=size) as clients:
            group = list(clients.map(lambda _: web_request(consumer, port, apache, mode), range(size)))
        requests = peer.http_seen[old_http:]
        for row in group:
            print(json.dumps(row), flush=True)
        assert len(requests) == http_count, (mode, [(r[0], r[1], r[2]) for r in requests])
        assert (len(peer.dns_seen) > old_dns) == dns, (mode, peer.dns_seen[old_dns:])
        for row in group:
            assert row["result"] == expected and row["installed"] and row["redacted"], row
            assert row["sapi"] == ("apache2handler" if apache else "fpm-fcgi"), row
            assert row["apachePrefork"] == apache and row["php"] == "8.5.13", row
            assert row["libcurl"] == "8.23.0" and row["ares"] == "1.34.9", row
            assert row["before"]["threads"] == row["after"]["threads"] == 1, row
            for field in ("fds", "sockets"):
                assert row["after"][field] == row["before"][field], row
            if bounds:
                assert bounds[0] <= row["elapsedMs"] <= bounds[1], row
            if mode == "cancel":
                assert row["active"]["threads"] == 1 and row["active"]["sockets"] > row["after"]["sockets"], row
        rows.extend(group)
        return group, requests

    warmed, _ = exercise("warm", 200, size=2, http_count=2)
    assert len({row["pid"] for row in warmed}) == 2, warmed
    for _ in range(9):
        group, _ = exercise("connect", "deadline_exceeded", size=2, bounds=(170, 700))
        assert len({row["pid"] for row in group}) == 2, group
    for _ in range(3):
        group, _ = exercise("connect", "deadline_exceeded", size=2, bounds=(170, 700))
        assert len({row["pid"] for row in group}) == 2, group
        exercise("logical", "deadline_exceeded", size=2, bounds=(190, 700))
        exercise("cancel", "cancelled", size=2, bounds=(50, 500))
        exercise("health", 200, size=2, http_count=2)
    group, _ = exercise("dns-retry", "deadline_exceeded", size=2, bounds=(350, 1250))
    assert all(row["events"] == ["attempt", "retry", "attempt"] for row in group)
    group, _ = exercise("strict-dns", "deadline_exceeded", bounds=(170, 700))
    assert group[0]["events"] == ["preflight"]

    _, first = exercise("cname", 200, http_count=1)
    peer.ipv4 = "127.0.0.2"
    _, second = exercise("cname", 200, http_count=1)
    _, ipv6 = exercise("v6", 200, http_count=1)
    assert [first[0][2], second[0][2], ipv6[0][2]] == ["127.0.0.1", "127.0.0.2", "::1"]
    exercise("untrusted", "tls_verification_failed")
    exercise("hostname", "tls_verification_failed")
    exercise("injected", "unsupported_resolver_worker", dns=False)

    for mode, expected, count in (("mismatch", "context_mismatch", 1), ("strict", 201, 2),
                                  ("assertion", "authorization", 2), ("lost-single", "unknown_outcome", 2),
                                  ("retry", 200, 3), ("late", "unknown_outcome", 2),
                                  ("redirect", "unknown_outcome", 2)):
        group, requests = exercise(mode, expected, http_count=count, bounds=(30_000, 39_000) if mode == "late" else None)
        assert requests[0][0:2] == ("GET", "/v1/auth/context")
        expected_key = "synthetic-wrong-account" if mode == "mismatch" else "synthetic-full"
        assert requests[0][3]["x-api-key"] == expected_key and "x-vat-expected-context" not in requests[0][3]
        for method, path, _, headers, posted in requests[1:]:
            assert (method, path, posted) == ("POST", "/v1/supplies", body)
            assert headers["x-api-key"] == expected_key and headers["x-vat-expected-context"] == CONTEXT
        expected_attempts = {"retry": 2, "mismatch": 0}.get(mode, 1)
        assert group[0]["events"].count("attempt") == expected_attempts, group
        if mode == "late":
            assert group[0]["events"] == ["preflight", "attempt"]
        if mode == "retry":
            assert requests[1] == requests[2]
        if mode == "assertion":
            assert group[0]["serverCode"] == "auth_context_mismatch" and group[0]["serverDetailMatches"], group
    for method, path, _, headers, _ in peer.http_seen:
        if (method, path) == ("GET", "/health"):
            assert "x-api-key" not in headers and "x-vat-expected-context" not in headers

    summary = {}
    for pid in {row["pid"] for row in rows}:
        worker = [row for row in rows if row["pid"] == pid]
        rss = [row["after"]["rssKiB"] for row in worker]
        anonymous = [row["after"]["anonymousKiB"] for row in worker]
        fds = [row["after"]["fds"] for row in worker]
        sockets = {row["after"]["sockets"] for row in worker}
        assert len(sockets) == 1 and max(fds) - min(fds) <= 1, (pid, fds, sockets)
        assert len(worker) > 4 and max(rss) - min(rss) < 8192 and max(anonymous) - min(anonymous) < 4096
        summary[pid] = {"requests": len(worker), "rssRangeKiB": [min(rss), max(rss)],
                        "anonymousRangeKiB": [min(anonymous), max(anonymous)]}
    assert len(summary) == 2, summary
    identities = [row["workerBinaryIdentity"] for row in warmed]
    assert identities[0] == identities[1] and identities[0] is not None, identities
    identity = identities[0]
    required = {"curl.so"}
    if apache:
        required.update(("mod_php85.so", "mod_mpm_prefork.so"))
    assert required <= identity["mappings"].keys(), identities
    assert identity["mappingFiles"].keys() == identity["mappings"].keys(), identities
    prefixes = ("libcurl.so.", "libcares.so.", "libssl.so.", "libcrypto.so.")
    assert all(any(name.startswith(prefix) for name in identity["mappings"]) for prefix in prefixes), identities
    print(json.dumps({"webSapi": profile, "workerBinaryIdentity": identities[0],
                      "installedPackages": sorted(subprocess.check_output(
                          ["apk", "--no-network", "info", "-v"], text=True).splitlines())}), flush=True)
    print(json.dumps({"workers": summary, "dnsQueries": len(peer.dns_seen),
                      "httpRequests": len(peer.http_seen), "webRequests": len(rows)}), flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("profile", choices=["fpm", "apache", "mismatched", "threaded", "missing-curl"])
    parser.add_argument("--archive", type=Path, help="Install an exact candidate ZIP from a read-only mount.")
    args = parser.parse_args()
    if not Path("/.dockerenv").exists() or {device.name for device in Path("/sys/class/net").iterdir()} != {"lo"}:
        raise RuntimeError("Run this qualification in its disposable Docker image with --network none.")
    with tempfile.TemporaryDirectory(prefix="vat-web-sapi-") as directory:
        root = Path(directory)
        root.chmod(0o755)
        consumer, body, fixture = install(root, args.archive)
        if args.profile == "mismatched":
            # Change the disposable image's file identity without changing curl_version().
            with Path("/usr/lib/libcurl.so.4.8.0").open("ab") as libcurl:
                libcurl.write(b"synthetic mismatched build")
        peer = Peers(root, consumer, fixture)
        apache = args.profile == "apache"
        master, port = start_pool(root, consumer, apache, missing_curl=args.profile == "missing-curl")
        try:
            wait_pool(master, port)
            qualify(consumer, port, args.profile, peer, body)
        finally:
            master.terminate()
            master.wait(timeout=8)


if __name__ == "__main__":
    main()
