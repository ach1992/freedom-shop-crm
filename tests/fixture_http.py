"""Shared isolated HTTP transport for the existing PHP-FPM qualification.

Use the installed FastCGI client or real Nginx over private Unix sockets.
No host configuration, public listener, or product dependency.
"""
from contextlib import contextmanager
from pathlib import Path
import os
import shutil
import subprocess
import time


def transport():
    selected=os.environ.get("CRM_FIXTURE_TRANSPORT")
    if selected not in (None,"fastcgi","nginx"):
        raise RuntimeError("Unknown CRM_FIXTURE_TRANSPORT")
    if selected in (None,"fastcgi") and shutil.which("cgi-fcgi"):
        return "fastcgi"
    if selected in (None,"nginx") and all(shutil.which(p) for p in ("nginx","curl","openssl")):
        return "nginx"
    raise RuntimeError("API qualification requires cgi-fcgi or Nginx, curl and OpenSSL")


@contextmanager
def fixture_ingress(work,app,socket,env):
    kind=transport()
    if kind=="fastcgi":
        yield
        return
    root=work/"nginx-fixture";root.mkdir(mode=0o700)
    plain=work/"api-http.sock";secure=work/"api-https.sock"
    key=root/"key.pem";cert=root/"cert.pem";conf=root/"nginx.conf"
    subprocess.run(["openssl","req","-x509","-newkey","rsa:2048","-nodes",
                    "-keyout",str(key),"-out",str(cert),"-days","1",
                    "-subj","/CN=fixture.local","-addext","subjectAltName=DNS:fixture.local"],check=True,capture_output=True,timeout=15)
    key.chmod(0o600)
    # Only exact public entrypoints, real request method/body/query and
    # server-owned HTTPS. Do not pass arbitrary client-supplied CGI params.
    conf.write_text(f"""daemon off;
master_process off;
pid {root}/nginx.pid;
error_log {root}/error.log;
events {{}}
http {{
    access_log off;
    client_body_temp_path {root}/body;
    fastcgi_temp_path {root}/fastcgi;
    proxy_temp_path {root}/proxy;
    uwsgi_temp_path {root}/uwsgi;
    scgi_temp_path {root}/scgi;
    client_max_body_size 0;
    server {{
        listen unix:{plain};
        listen unix:{secure} ssl;
        ssl_certificate {cert};
        ssl_certificate_key {key};
        server_name fixture.local localhost;
        root {app};
        location ~ ^/(api|owner|openapi)\\.php$ {{
            fastcgi_pass unix:{socket};
            fastcgi_read_timeout 180s;
            fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
            fastcgi_param SCRIPT_NAME $fastcgi_script_name;
            fastcgi_param DOCUMENT_ROOT $document_root;
            fastcgi_param REQUEST_METHOD $request_method;
            fastcgi_param QUERY_STRING $query_string;
            fastcgi_param REQUEST_URI $request_uri;
            fastcgi_param SERVER_PROTOCOL $server_protocol;
            fastcgi_param SERVER_NAME $host;
            fastcgi_param SERVER_PORT $server_port;
            fastcgi_param HTTPS $https if_not_empty;
            fastcgi_param REMOTE_ADDR 127.0.0.1;
            fastcgi_param CONTENT_TYPE $content_type;
            fastcgi_param CONTENT_LENGTH $content_length;
            fastcgi_param HTTP_AUTHORIZATION $http_authorization;
            fastcgi_param HTTP_COOKIE $http_cookie;
            fastcgi_param REDIRECT_STATUS 200;
        }}
        location / {{ return 404; }}
    }}
}}
""")
    proc=subprocess.Popen(["nginx","-p",str(root)+"/","-c",str(conf)],env=env,
                          stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    try:
        for _ in range(200):
            if proc.poll() is not None:
                raise RuntimeError("Owned Nginx fixture exited")
            if plain.is_socket() and secure.is_socket():break
            time.sleep(.025)
        else:raise RuntimeError("Owned Nginx sockets unavailable")
        print("FIXTURE_NGINX_INGRESS_READY actual HTTP/TLS on private Unix sockets",flush=True)
        yield
    except BaseException:
        log=root/"error.log"
        if log.exists():print("Fixture Nginx diagnostic:",log.read_text(errors="replace")[-3000:],flush=True)
        raise
    finally:
        if proc.poll() is None:proc.terminate()
        try:proc.wait(timeout=8)
        except subprocess.TimeoutExpired:proc.kill();proc.wait(timeout=5)
        # This fixture can reuse the same FPM work directory on a later run.
        for path in (plain,secure):
            if path.is_socket():path.unlink()
        shutil.rmtree(root)


def fixture_request(socket,args,payload,timeout=90):
    """Return existing CGI-shaped header/body bytes for both transports."""
    socket=Path(socket)
    if transport()=="fastcgi":
        return subprocess.run(["cgi-fcgi","-bind","-connect",str(socket)],env=args,
                              input=payload,capture_output=True,check=True,timeout=timeout).stdout
    secure=args.get("HTTPS","").lower() in ("on","1")
    scheme="https" if secure else "http"
    http=socket.parent/("api-https.sock" if secure else "api-http.sock")
    url=scheme+"://fixture.local"+args["REQUEST_URI"]
    # Only requests to this fixture's own Unix socket, with synthetic
    # fixture credentials. The cert is locally generated and ephemeral.
    cmd=["curl","--silent","--show-error","--http1.1","--noproxy","*",
         "--unix-socket",str(http),"--include","--request",args["REQUEST_METHOD"],
         "--max-time",str(timeout),"-H","Expect:"]
    if secure:cmd+=["--cacert",str(socket.parent/"nginx-fixture/cert.pem")]
    for envname,header in (("HTTP_AUTHORIZATION","Authorization"),("HTTP_COOKIE","Cookie"),("CONTENT_TYPE","Content-Type")):
        if args.get(envname):cmd+=["-H",header+": "+args[envname]]
    if payload or args["REQUEST_METHOD"]=="POST":cmd+=["--data-binary","@-"]
    raw=subprocess.run(cmd+[url],env=args,input=payload,capture_output=True,
                       check=True,timeout=timeout+5).stdout
    head,body=raw.split(b"\r\n\r\n",1)
    lines=head.split(b"\r\n")
    assert lines[0].startswith(b"HTTP/1."),lines[0]
    # The previous test callers use CGI Status and canonical field names.
    fields=[b"Status: "+lines[0].split(b" ",1)[1]]
    for line in lines[1:]:
        name,value=line.split(b":",1)
        if name.lower() in (b"server",b"date",b"connection",b"transfer-encoding",b"content-length"):continue
        fields.append(name.title()+b":"+value)
    return b"\r\n".join(fields)+b"\r\n\r\n"+body
