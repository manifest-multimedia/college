#!/usr/bin/env python3
"""Actual loopback HTTPS HTTP smoke test. Synthetic databases only; no live configuration."""
import argparse
import base64
import contextlib
import hashlib
import hmac
import http.client
import http.server
import json
import os
from pathlib import Path
import re
import secrets
import socket
import ssl
import struct
import subprocess
import tempfile
import threading
import time
from urllib.parse import urlparse, parse_qs, urlencode

import requests

COLLEGE = Path(__file__).resolve().parents[2]
PASSWORD = "Synthetic-Central-Only!2"
LOCAL = "Synthetic-College-Only!3"
NEW_PASSWORD = "Synthetic-Changed-Only!4"
TOTP_SECRET = "JBSWY3DPEHPK3PXP"
NAMES = ("staff", "revoked", "unbound", "mismatch", "inactive", "mfa", "localmfa", "forced", "student", "canteen")
PHP_PREFIX = """<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
"""

def check(condition, label):
    if not condition:
        raise AssertionError(label)
    print("PASS:", label, flush=True)

def run(args, *, cwd=None, env=None, data=None, timeout=180):
    proc = subprocess.run(args, cwd=cwd, env=env, input=data, text=True,
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=timeout)
    if proc.returncode:
        # Only local synthetic processes can reach this branch. Avoid printing bodies/keys.
        raise RuntimeError(f"{Path(args[0]).name} exited {proc.returncode}; {proc.stderr[-1200:]}")
    return proc.stdout

def php(root, env, code):
    output = run(["php","-d","curl.cainfo="+env.get("PAIRED_CA",""),"-d","openssl.cafile="+env.get("PAIRED_CA","")], cwd=root, env=env, data=PHP_PREFIX+code)
    marker = output.rfind("PAIRED_RESULT:")
    if marker < 0:
        raise RuntimeError("Fixture command did not return its result")
    return json.loads(output[marker+len("PAIRED_RESULT:"):])

def port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]

class Proxy(http.server.ThreadingHTTPServer):
    daemon_threads = True

def proxy(upstream, context):
    class Handler(http.server.BaseHTTPRequestHandler):
        def log_message(self, *_): pass
        def handle_request(self):
            backend = http.client.HTTPConnection("127.0.0.1", upstream, timeout=25)
            try:
                body = self.rfile.read(int(self.headers.get("Content-Length", 0)))
                headers = {k:v for k,v in self.headers.items() if k.lower() not in
                           ("connection", "transfer-encoding", "accept-encoding")}
                backend.request(self.command, self.path, body=body, headers=headers)
                resp = backend.getresponse()
                payload = resp.read()
                self.send_response(resp.status)
                for k,v in resp.getheaders():
                    if k.lower() not in ("connection", "transfer-encoding", "content-length", "server", "date"):
                        self.send_header(k,v)
                self.send_header("Content-Length", str(len(payload)))
                self.end_headers()
                self.wfile.write(payload)
            except (OSError, http.client.HTTPException):
                self.send_error(502, "Isolated backend unavailable")
            finally:
                backend.close()
        do_GET = do_POST = do_PUT = do_DELETE = handle_request

    server = Proxy(("127.0.0.1",0), Handler)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    return server

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--authcentral", required=True, type=Path)
    parser.add_argument("--mysql-container", required=True)
    args = parser.parse_args()
    auth = args.authcentral.resolve()
    # Only a known local isolated Podman fixture, with fresh random schemas, is accepted.
    if not re.fullmatch(r"college-auth-acceptance-[a-zA-Z0-9-]+", args.mysql_container):
        raise SystemExit("Refusing a non-acceptance container")
    config = json.loads(run(["podman","inspect",args.mysql_container]))[0]
    bindings = config["NetworkSettings"]["Ports"]["3306/tcp"]
    if len(bindings) != 1 or bindings[0]["HostIp"] != "127.0.0.1" or "mysql" not in config["ImageName"]:
        raise SystemExit("Expected an isolated loopback MySQL container")
    dbport = str(bindings[0]["HostPort"])
    password = run(["podman","exec",args.mysql_container,"printenv","MYSQL_ROOT_PASSWORD"]).strip()
    if not password: raise SystemExit("Missing disposable database password")
    for root in (COLLEGE,auth):
        if (root/".env").exists() or (root/"bootstrap/cache/config.php").exists():
            raise SystemExit("Use clean isolated worktrees without .env or cached configuration")
        if not (root/"vendor/autoload.php").is_file():
            raise SystemExit("Install locked PHP dependencies in isolated worktrees first")
    suffix = secrets.token_hex(5)
    dbs = ["college_authorization_ci_paired_"+suffix, "authcentral_ci_paired_"+suffix]
    created = []
    def mysql(sql):
        # Credentials stay inside the disposable container, not in command output.
        return run(["podman","exec",args.mysql_container,"sh","-c",
                    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -N -e "$1"',"paired",sql])
    with tempfile.TemporaryDirectory(prefix="college-paired-") as tmp, contextlib.ExitStack() as cleanup:
        tmp = Path(tmp)
        def clean_db():
            for db in reversed(created): mysql("DROP DATABASE `"+db+"`")
        cleanup.callback(clean_db)
        for db in dbs:
            mysql("CREATE DATABASE `"+db+"` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
            created.append(db)
        cert, key = tmp/"ca.pem", tmp/"key.pem"
        run(["openssl","req","-x509","-newkey","rsa:2048","-nodes","-days","1",
             "-subj","/CN=127.0.0.1","-addext","subjectAltName=IP:127.0.0.1",
             "-keyout",str(key),"-out",str(cert)])
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(cert,key)
        cport, aport = port(), port()
        cp, ap = proxy(cport,tls), proxy(aport,tls)
        for p in (cp,ap):
            cleanup.callback(p.server_close)
            cleanup.callback(p.shutdown)
        college_url = f"https://127.0.0.1:{cp.server_port}"
        auth_url = f"https://127.0.0.1:{ap.server_port}"
        secret = secrets.token_hex(32)
        common = dict(PATH=os.environ["PATH"], HOME=os.environ["HOME"], APP_ENV="testing",
            APP_DEBUG="false", PAIRED_CA=str(cert), APP_KEY="base64:"+base64.b64encode(secrets.token_bytes(32)).decode(),
            DB_CONNECTION="mysql",DB_HOST="127.0.0.1",DB_PORT=dbport,DB_USERNAME="root",DB_PASSWORD=password,
            CACHE_STORE="database",SESSION_DRIVER="database",SESSION_SECURE_COOKIE="true",
            SESSION_DOMAIN="",QUEUE_CONNECTION="sync",MAIL_MAILER="array",BCRYPT_ROUNDS="4",
            LOG_CHANNEL="stderr",TELESCOPE_ENABLED="false",PULSE_ENABLED="false")
        ce = dict(common, APP_URL=college_url, DB_DATABASE=dbs[0], SESSION_COOKIE="paired_college_"+suffix,
            VIEW_COMPILED_PATH=str(tmp/"cv"), AUTH_THEME="modern", AUTH_METHOD="authcentral",
            AUTHCENTRAL_SSO_SIGNIN_ENABLED="true",AUTHCENTRAL_IDENTITY_NAMESPACE="paired-acceptance",
            AUTHCENTRAL_LOGIN_URL=auth_url+"/login",AUTHCENTRAL_API_URL=auth_url+"/api/v1/college/sso-identity",
            AUTHCENTRAL_CREDENTIAL_VERIFY_URL=auth_url+"/api/v1/college/verify-credentials",
            AUTHCENTRAL_SERVICE_KEY=secret,AUTHCENTRAL_CA_FILE=str(cert),
            AUTHCENTRAL_DB_HOST="127.0.0.1",AUTHCENTRAL_DB_PORT=dbport,AUTHCENTRAL_DB_DATABASE=dbs[1],
            AUTHCENTRAL_DB_USERNAME="root",AUTHCENTRAL_DB_PASSWORD=password,
            PASSWORD_SYNC_ENABLED="true",PASSWORD_SYNC_API_KEY=secret,AUTHCENTRAL_REGISTRY_ENABLED="false")
        ae = dict(common, APP_KEY="base64:"+base64.b64encode(secrets.token_bytes(32)).decode(), APP_URL=auth_url,
            DB_DATABASE=dbs[1],SESSION_COOKIE="paired_auth_"+suffix,VIEW_COMPILED_PATH=str(tmp/"av"),
            SSO_ALLOWED_CALLBACKS=college_url+"/auth/callback",COLLEGE_CALLBACK_URL=college_url+"/auth/callback",
            COLLEGE_IDENTITY_NAMESPACE="paired-acceptance",COLLEGE_SERVICE_KEY=secret,
            CIS_PASSWORD_SYNC_URL=college_url+"/api/auth-sync/password",CIS_PASSWORD_SYNC_API_KEY=secret)
        (tmp/"cv").mkdir(); (tmp/"av").mkdir()
        for root,env in ((COLLEGE,ce),(auth,ae)):
            run(["php","artisan","migrate","--force","--no-ansi"],cwd=root,env=env)
        print("Fresh isolated College and AuthCentral MySQL migrations passed.",flush=True)
        # Both sets are synthetic. Fixture events are disabled until all bindings exist.
        ae["PAIRED_NAMES"] = json.dumps(NAMES); ae["PAIRED_PASSWORD"] = PASSWORD
        ae["PAIRED_TOTP"] = TOTP_SECRET
        remote_ids = php(auth, ae, """
$ids=[]; foreach(json_decode(getenv('PAIRED_NAMES'),true) as $name){
 $u=App\\Models\\User::withoutEvents(fn()=>App\\Models\\User::create(['name'=>'Synthetic '.$name,'email'=>$name.'@example.test','password'=>getenv('PAIRED_PASSWORD'),'status'=>$name==='inactive'?'inactive':'active']));
 $u->email_verified_at=now();
 if($name==='mfa'){$u->two_factor_secret=encrypt(getenv('PAIRED_TOTP'));$u->two_factor_recovery_codes=encrypt(json_encode(['synthetic-recovery-code']));$u->two_factor_confirmed_at=now();}
 $u->saveQuietly(); $ids[$name]=$u->id;
}
echo 'PAIRED_RESULT:'.json_encode($ids);
""")
        ce["PAIRED_IDS"]=json.dumps(remote_ids);ce["PAIRED_LOCAL"]=LOCAL;ce["PAIRED_TOTP"]=TOTP_SECRET
        local_ids = php(COLLEGE, ce, """
$ids=[]; $roles=Spatie\\Permission\\Models\\Role::firstOrCreate(['name'=>'Staff','guard_name'=>'web']);
$student=Spatie\\Permission\\Models\\Role::firstOrCreate(['name'=>'Student','guard_name'=>'web']);
$perm=Spatie\\Permission\\Models\\Permission::firstOrCreate(['name'=>'synthetic paired permission','guard_name'=>'web']);
foreach(json_decode(getenv('PAIRED_IDS'),true) as $name=>$remote){
 $u=App\\Models\\User::withoutEvents(fn()=>App\\Models\\User::create(['name'=>'Synthetic '.$name,'email'=>($name==='mismatch'?'different':$name).'@example.test','password'=>getenv('PAIRED_LOCAL'),'force_password_change'=>$name==='forced']));
 $u->email_verified_at=now();
 if($name==='localmfa'){$u->two_factor_secret=encrypt(getenv('PAIRED_TOTP'));$u->two_factor_recovery_codes=encrypt(json_encode(['synthetic-recovery-code']));$u->two_factor_confirmed_at=now();}
 $u->saveQuietly();
 if($name==='student') {$u->assignRole($student); App\\Models\\Student::withoutEvents(fn()=>App\\Models\\Student::create(['student_id'=>'SYNTH/PAIRED/001','first_name'=>'Synthetic','last_name'=>'Student','email'=>$u->email,'user_id'=>$u->id,'status'=>'active']));}
 elseif($name!=='revoked') $u->assignRole($roles);
 if($name==='staff')$u->givePermissionTo($perm);
 if($name==='canteen')$u->givePermissionTo('canteen.access');
 if(!in_array($name,['unbound','student']))app(App\\Services\\Authorization\\AuthCentralIdentity::class)->bindVerified($u->id,$remote,'synthetic-test');
 $ids[$name]=$u->id;
}
echo 'PAIRED_RESULT:'.json_encode($ids);
""")
        # PHP is intentionally loopback-only; the TLS proxy is the sole client.
        router = tmp/"router.php"
        router.write_text("""<?php
$_SERVER['HTTPS']='on';
$_SERVER['SERVER_PORT']=parse_url('https://'.$_SERVER['HTTP_HOST'],PHP_URL_PORT);
require getcwd().'/public/index.php';
""")
        procs={}
        def start(label,root,env,backend):
            log=(tmp/(label+".log")).open("ab")
            p=subprocess.Popen(["php","-d","curl.cainfo="+str(cert),"-d","openssl.cafile="+str(cert),
                                "-S",f"127.0.0.1:{backend}","-t","public",str(router)],
                               cwd=root,env=env,stdout=log,stderr=log)
            log.close();procs[label]=p
            def stop():
                if p.poll() is None:
                    p.terminate()
                    try:p.wait(5)
                    except subprocess.TimeoutExpired:p.kill();p.wait()
            cleanup.callback(stop)
        start("college",COLLEGE,ce,cport);start("provider",auth,ae,aport)
        def client():
            s=requests.Session();s.trust_env=False;s.verify=str(cert);return s
        def get(s,url):return s.get(url,allow_redirects=False,timeout=30)
        def post(s,url,data=None,**kw):return s.post(url,data=data,allow_redirects=False,timeout=30,**kw)
        def path(resp):return urlparse(resp.headers.get("Location","")).path
        def token(resp):
            if resp.status_code!=200:
                raise AssertionError(f"Expected form HTTP 200, got {resp.status_code}")
            m=re.search(r'name="_token"\s+value="([^"]+)"',resp.text)
            if not m:raise AssertionError("No CSRF token in real login form")
            return m.group(1)
        def totp():
            digest=hmac.new(base64.b32decode(TOTP_SECRET),struct.pack(">Q",int(time.time())//30),hashlib.sha1).digest()
            n=digest[-1]&15
            return str((struct.unpack(">I",digest[n:n+4])[0]&0x7fffffff)%1000000).zfill(6)
        def login_start(s, name, password=PASSWORD):
            init=get(s,college_url+"/authcentral/start")
            assert init.status_code==302 and init.headers["Location"].startswith(auth_url+"/login?")
            provider_form=get(s,init.headers["Location"])
            csrf=token(provider_form)
            result=post(s,auth_url+"/login",{"email":name+"@example.test","password":password,"_token":csrf})
            return result,csrf
        def authorized(s):
            return path(get(s,college_url+"/")) in ("/dashboard","/portal")
        def complete(s,result):
            assert result.status_code==302 and result.headers["Location"].startswith(college_url+"/auth/callback?")
            callback=result.headers["Location"]
            finish=get(s,callback)
            return finish,callback
        def snapshot():
            return php(COLLEGE,ce,"""
$result=[];foreach(App\\Models\\User::with(['roles','permissions'])->get() as $u){$result[$u->email]=[$u->roles->pluck('name')->sort()->values()->all(),$u->permissions->pluck('name')->sort()->values()->all(),$u->password,$u->authcentral_user_id,$u->force_password_change];}
echo 'PAIRED_RESULT:'.json_encode($result);
""")
        # Wait for both actual app kernels.
        for _ in range(30):
            try:
                if get(client(),college_url+"/").status_code==302 and get(client(),auth_url+"/").status_code==302:break
            except requests.RequestException:pass
            time.sleep(.3)
        original=snapshot()
        s=client();res,_=login_start(s,"staff");finish,callback=complete(s,res)
        check(path(finish) in ("/dashboard","/portal") and authorized(s),"paired verified HTTPS staff login")
        check(path(get(s,callback))=="/login","College callback replay rejected")
        q=parse_qs(urlparse(callback).query)
        replay=client().get(auth_url+"/api/v1/college/sso-identity",headers={"Accept":"application/json","Authorization":"Bearer "+q["token"][0],"X-College-SSO-State":q["state"][0]},timeout=20)
        check(replay.status_code==401,"provider bearer token consumed once")
        for label in ("staff","revoked"):
            s=client();res,_=login_start(s,label);finish,_=complete(s,res)
            check(path(finish) in ("/dashboard","/portal") and authorized(s),"repeated SSO without role provisioning: "+label)
        for label in ("unbound","mismatch","student"):
            s=client();res,_=login_start(s,label);finish,_=complete(s,res)
            check(path(finish)=="/login" and not authorized(s),"unverified identity denied: "+label)
        s=client();result,_=login_start(s,"inactive")
        check(not result.headers.get("Location","").startswith(college_url+"/auth/callback") and not authorized(s),"inactive remote account denied")
        s=client();res,_=login_start(s,"staff")
        callback=res.headers["Location"];q=parse_qs(urlparse(callback).query)
        bad=college_url+"/auth/callback?"+urlencode({"token":q["token"][0],"state":"0"*64})
        check(path(get(s,bad))=="/login" and not authorized(s),"wrong initiating state denied")
        s=client();res,csrf=login_start(s,"mfa")
        check(path(res)=="/two-factor-challenge" and not authorized(s),"provider MFA challenge before College sign-in")
        csrf=token(get(s,auth_url+"/two-factor-challenge"))
        result=post(s,auth_url+"/two-factor-challenge",{"_token":csrf,"code":totp()})
        finish,_=complete(s,result)
        check(path(finish) in ("/dashboard","/portal") and authorized(s),"real provider TOTP completes state-bound SSO")
        s=client();res,_=login_start(s,"forced");finish,_=complete(s,res)
        check(path(finish) in ("/dashboard","/portal") and path(get(s,college_url+"/"))=="/force-password-change","forced password change remains enforced")
        s=client();res,_=login_start(s,"localmfa");finish,_=complete(s,res)
        check(path(finish)=="/two-factor-challenge" and not authorized(s),"provider SSO cannot bypass College-local MFA")
        csrf=token(get(s,college_url+"/two-factor-challenge"))
        finish=post(s,college_url+"/two-factor-challenge",{"_token":csrf,"code":totp()})
        check(path(finish) in ("/dashboard","/portal") and authorized(s),"College local TOTP completes SSO")
        s=client();csrf=token(get(s,college_url+"/login"))
        finish=post(s,college_url+"/regular-login",{"email":"localmfa@example.test","password":LOCAL,"_token":csrf})
        check(path(finish)=="/two-factor-challenge" and not authorized(s),"regular-login cannot bypass College-local MFA")
        csrf=token(get(s,college_url+"/two-factor-challenge"))
        finish=post(s,college_url+"/two-factor-challenge",{"_token":csrf,"recovery_code":"synthetic-recovery-code"})
        check(path(finish) in ("/dashboard","/portal") and authorized(s),"College local recovery code completes login")
        check(snapshot()==original,"all roles, direct permissions, local password hashes and bindings unchanged")
        s=client();csrf=token(get(s,college_url+"/login"))
        result=post(s,college_url+"/regular-login",{"email":"student@example.test","password":LOCAL,"_token":csrf})
        check(path(result) in ("/dashboard","/portal") and authorized(s),"explicit linked student can authenticate locally")
        csrf=token(get(s,college_url+"/authcentral/link"))
        result=post(s,college_url+"/authcentral/link",{"password":LOCAL,"_token":csrf})
        csrf=token(get(s,result.headers["Location"]))
        result=post(s,auth_url+"/login",{"email":"student@example.test","password":PASSWORD,"_token":csrf})
        finish,_=complete(s,result)
        after_link=snapshot()["student@example.test"]
        check(after_link[3]==remote_ids["student"] and after_link[:3]==original["student@example.test"][:3],"real student dual-proof binding preserves access and local password")
        s=client();r=post(s,college_url+"/api/v1/canteen/login",json={"username":"canteen@example.test","password":PASSWORD},headers={"Accept":"application/json"})
        check(r.status_code==200 and r.json()["user"]["id"]==local_ids["canteen"],"real paired canteen credential login")
        tok=r.json()["token"]
        r=s.get(college_url+"/api/v1/canteen/session",headers={"Authorization":"Bearer "+tok,"Accept":"application/json"},timeout=20)
        check(r.status_code==200 and r.json()["user"]["id"]==local_ids["canteen"],"scoped canteen bearer session")
        r=post(client(),college_url+"/api/v1/canteen/login",json={"username":"unbound@example.test","password":PASSWORD},headers={"Accept":"application/json"})
        check(r.status_code==401,"unbound canteen credential denied")
        r=post(client(),college_url+"/api/v1/canteen/login",json={"username":"revoked@example.test","password":PASSWORD},headers={"Accept":"application/json"})
        check(r.status_code==403,"roleless canteen account denied")
        php(COLLEGE,ce,r"""
$u=App\Models\User::where('email','canteen@example.test')->firstOrFail();$access=app(App\Services\Authorization\UserAccess::class);$roles=$u->roles()->pluck('roles.id')->all();$permissions=$u->permissions()->where('name','!=','canteen.access')->pluck('permissions.id')->all();$access->update($u,$roles,$permissions,null);$access->update($u,$roles,array_merge($permissions,[Spatie\Permission\Models\Permission::findByName('canteen.access','web')->id]),null);echo 'PAIRED_RESULT:'.json_encode(true);
""")
        r=s.get(college_url+"/api/v1/canteen/session",headers={"Authorization":"Bearer "+tok,"Accept":"application/json"},timeout=20)
        check(r.status_code==401,"old canteen token permanently invalid after permission revocation and restoration")
        # Provider's real password update event reaches College over TLS; local binding is enforced.
        ae["PAIRED_NEW"]=NEW_PASSWORD
        php(auth,ae,"""
$u=App\\Models\\User::where('email','staff@example.test')->firstOrFail();$u->update(['password'=>getenv('PAIRED_NEW')]);echo 'PAIRED_RESULT:'.json_encode(true);
""")
        changed=snapshot()
        check(changed["staff@example.test"][2]!=original["staff@example.test"][2] and
              changed["staff@example.test"][:2]==original["staff@example.test"][:2],"real credential event changed password only")
        s=client();csrf=token(get(s,college_url+"/login"))
        finish=post(s,college_url+"/regular-login",{"email":"staff@example.test","password":NEW_PASSWORD,"_token":csrf})
        check(path(finish) in ("/dashboard","/portal") and authorized(s),"local login with synchronized password")
        # Deliberately stop only our disposable provider backend.
        s=client();res,_=login_start(s,"staff",NEW_PASSWORD)
        callback=res.headers["Location"]
        assert callback.startswith(college_url+"/auth/callback?")
        procs["provider"].terminate();procs["provider"].wait(5)
        check(path(get(s,callback))=="/login" and not authorized(s),"in-flight SSO callback fails closed during provider outage")
        s=client();csrf=token(get(s,college_url+"/login"))
        finish=post(s,college_url+"/regular-login",{"email":"revoked@example.test","password":LOCAL,"_token":csrf})
        check(path(finish) in ("/dashboard","/portal") and authorized(s),"local login during provider outage, revoked role remains revoked")
        check(snapshot()["revoked@example.test"]==original["revoked@example.test"],"revoked entitlements not restored by fallback")
        print("PAIRED HTTPS CORE ACCEPTANCE PASSED",flush=True)

if __name__=="__main__":
    main()
