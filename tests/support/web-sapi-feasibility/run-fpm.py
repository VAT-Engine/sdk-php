import http.server
import json
import os
import pathlib
import socket
import ssl
import struct
import subprocess
import threading
import time

root = pathlib.Path("/tmp/vat-fpm-probe")
root.mkdir(mode=0o755)
hostname = "sdk-cares-probe.invalid"
subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                "-subj", "/CN=synthetic FPM peer", "-addext", "subjectAltName=DNS:" + hostname,
                "-keyout", str(root / "loopback.key"), "-out", str(root / "loopback.pem")],
               check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
answer = threading.Event()
ledger = {"queries": 0, "http": 0}
dns = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
dns.bind(("127.0.0.1", 0))

def resolve():
    while True:
        packet, peer = dns.recvfrom(1024)
        ledger["queries"] += 1
        if not answer.is_set():
            continue
        end = 12
        while packet[end]:
            end += packet[end] + 1
        end += 1
        qtype, _ = struct.unpack_from("!HH", packet, end)
        record = bytes.fromhex("c00c000100010000000000047f000001") if qtype == 1 else b""
        dns.sendto(packet[:2] + struct.pack("!HHHHH", 0x8180, 1, bool(record), 0, 0)
                   + packet[12:end+4] + record, peer)

class Handler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        ledger["http"] += 1
        self.send_response(200)
        self.send_header("Content-Length", "17")
        self.end_headers()
        self.wfile.write(b'{"status":"okay"}')
    def log_message(self, *_):
        pass

web = http.server.HTTPServer(("127.0.0.1", 0), Handler)
tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
tls.load_cert_chain(root / "loopback.pem", root / "loopback.key")
web.socket = tls.wrap_socket(web.socket, server_side=True)
threading.Thread(target=resolve, daemon=True).start()
threading.Thread(target=web.serve_forever, daemon=True).start()
with socket.socket() as reservation:
    reservation.bind(("127.0.0.1", 0))
    fcgi_port = reservation.getsockname()[1]
config = root / "pool.conf"
config.write_text(f"""[global]
error_log = /dev/stderr
[probe]
user = www-data
group = www-data
listen = 127.0.0.1:{fcgi_port}
pm = static
pm.max_children = 1
clear_env = no
""")
env = dict(os.environ, VAT_TEST_DNS=str(dns.getsockname()[1]), VAT_TEST_TLS=str(web.server_port))
master = subprocess.Popen(["php-fpm", "-F", "-y", str(config)], env=env)
rows = []
try:
    for _ in range(50):
        try:
            with socket.create_connection(("127.0.0.1", fcgi_port), timeout=0.1):
                break
        except ConnectionRefusedError:
            time.sleep(0.1)
    else:
        raise RuntimeError("FPM unavailable")
    for mode in ["recover"] + (["timeout"] * 8 + ["cancel"] * 2 + ["recover"]) * 3:
        (answer.set if mode == "recover" else answer.clear)()
        before = ledger.copy()
        request = dict(env, SCRIPT_FILENAME="/probe/fpm-request.php", REQUEST_METHOD="GET",
                       QUERY_STRING="mode=" + mode, GATEWAY_INTERFACE="CGI/1.1")
        raw = subprocess.check_output(["cgi-fcgi", "-bind", "-connect", f"127.0.0.1:{fcgi_port}"],
                                      env=request, timeout=6)
        row = json.loads(raw.split(b"\r\n\r\n", 1)[1])
        assert row["sapi"] == "fpm-fcgi" and row["ares"] and row["counter"] == 1, row
        assert row["pid"] == (rows[0]["pid"] if rows else row["pid"]), row
        assert row["before"]["threads"] == row["after"]["threads"] == 1, row
        # The first request warms FPM itself. Compare the stable worker between later requests.
        baseline_fds = rows[1]["before"]["fds"] if len(rows) > 1 else row["before"]["fds"]
        assert row["before"]["fds"] == row["after"]["fds"] == baseline_fds, row
        assert ledger["queries"] > before["queries"], row
        if mode == "recover":
            assert row["errno"] == 0 and row["http"] == 200 and row["body"] == '{"status":"okay"}', row
            assert ledger["http"] == before["http"] + 1, row
        else:
            assert row["errno"] == (42 if mode == "cancel" else 28), row
            assert ledger["http"] == before["http"], row
        rows.append(row)
        print(json.dumps(row), flush=True)
    elapsed = {}
    for mode in ("timeout", "cancel", "recover"):
        samples = [row["elapsedMs"] for row in rows if row["mode"] == mode]
        elapsed[mode] = {"count": len(samples), "minMs": min(samples), "maxMs": max(samples)}
    print(json.dumps({"summary": {
        "requests": len(rows), **ledger, "timings": elapsed, "first": rows[0], "last": rows[-1],
    }}))
finally:
    master.terminate()
    master.wait(timeout=4)
