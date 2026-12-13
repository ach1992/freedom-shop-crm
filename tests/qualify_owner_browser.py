"""Optional real Chromium qualification over an isolated loopback HTTPS
fixture. Uses the same actual PHP-FPM and MariaDB as qualify_owner_web.
No production config, browser dependency in product or public listener."""
import os
from contextlib import contextmanager
import pathlib
import ssl
import subprocess
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit

ROOT=pathlib.Path(__file__).resolve().parents[1]


@contextmanager
def owner_browser_bridge(work,env,app):
    key=work/"owner-browser.key"
    cert=work/"owner-browser.crt"
    subprocess.run(["openssl","req","-x509","-newkey","rsa:2048","-nodes",
                    "-keyout",str(key),"-out",str(cert),"-days","1",
                    "-subj","/CN=localhost","-addext","subjectAltName=DNS:localhost,IP:127.0.0.1"],
                   stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True,timeout=15)
    key.chmod(0o600)
    class Handler(BaseHTTPRequestHandler):
        def log_message(self,*args):
            pass
        def request_owner(self):
            uri=urlsplit(self.path)
            if uri.path!="/owner.php":
                self.send_error(404)
                return
            body=self.rfile.read(int(self.headers.get("Content-Length","0"))) if self.command=="POST" else b""
            args=dict(env,SCRIPT_FILENAME=str(app/"owner.php"),SCRIPT_NAME="/owner.php",
                      DOCUMENT_ROOT=str(app),REQUEST_METHOD=self.command,QUERY_STRING=uri.query,
                      REQUEST_URI=self.path,SERVER_PROTOCOL="HTTP/1.1",
                      SERVER_NAME="localhost",SERVER_PORT=str(self.server.server_port),
                      HTTPS="on",REMOTE_ADDR="127.0.0.1",CONTENT_LENGTH=str(len(body)),
                      CONTENT_TYPE=self.headers.get("Content-Type","application/x-www-form-urlencoded"))
            if self.headers.get("Cookie"):
                args["HTTP_COOKIE"]=self.headers["Cookie"]
            proc=subprocess.run(["cgi-fcgi","-bind","-connect",str(work/"api.sock")],env=args,
                                input=body,capture_output=True,check=True,timeout=90)
            raw=proc.stdout
            if b"\r\n\r\n" in raw:
                head,payload=raw.split(b"\r\n\r\n",1)
            else:
                head,payload=raw.split(b"\n\n",1)
            pairs=[line.decode().split(": ",1) for line in head.splitlines()]
            code=next((int(v.split()[0]) for k,v in pairs if k.lower()=="status"),200)
            self.send_response(code)
            for k,v in pairs:
                if k.lower() not in ("status","content-length","connection","transfer-encoding"):
                    self.send_header(k,v)
            self.send_header("Content-Length",str(len(payload)))
            self.end_headers()
            self.wfile.write(payload)
        do_GET=request_owner
        do_POST=request_owner
    server=ThreadingHTTPServer(("127.0.0.1",0),Handler)
    tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain(cert,key)
    server.socket=tls.wrap_socket(server.socket,server_side=True)
    thread=threading.Thread(target=server.serve_forever,daemon=True)
    thread.start()
    try:
        yield f"https://127.0.0.1:{server.server_port}/owner.php"
    finally:
        server.shutdown()
        server.server_close()
        thread.join(timeout=5)


def run_browser_fixture(runtime,filename,base,*args):
    runtime=pathlib.Path(runtime).resolve()
    child_env=dict(os.environ,PLAYWRIGHT_BROWSERS_PATH=str(runtime/"browsers"))
    command=[str(runtime/"node/bin/node"),str(ROOT/"tests/fixtures"/filename),
             str(runtime/"node_modules/playwright"),base,*args]
    result=subprocess.run(command,env=child_env,text=True,capture_output=True,timeout=90)
    print(result.stdout,end="",flush=True)
    if result.returncode:
        raise RuntimeError(result.stderr[-5000:])


def qualify_owner_browser(work,env,app,operation,prepare,inspect,proposal):
    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if not runtime:
        return
    with owner_browser_bridge(work,env,app) as base:
        intent=prepare(proposal())
        run_browser_fixture(runtime,"owner_browser.cjs",base,intent["operation_id"])
        state=inspect(intent)
        assert state["state"]=="crm_committed" and state["executed_by"]["transport"]=="web",state
        assert len(state["attempts"])==1,state
        print("OWNER_BROWSER_PASS actual Chromium HTTPS, keyboard navigation, scoped records, responsive reflow, exact commit and reload",flush=True)


def qualify_update_browser(work,env,app,operation_id):
    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if not runtime:
        return False
    with owner_browser_bridge(work,env,app) as base:
        run_browser_fixture(runtime,"update_browser.cjs",base,operation_id)
    return True
