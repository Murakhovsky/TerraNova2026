#!/usr/bin/env python3
"""Actual AWS #431 staging only. No production data or external worker admission."""
import subprocess as sp,json,os,re,uuid,secrets,sys,urllib.request as u,urllib.parse as p,urllib.error as e,http.cookiejar as cj
from html.parser import HTMLParser
from datetime import datetime,timezone
P="cos-federation-staging"; ORG="federation-staging"; FOREIGN="431-foreign"; SHA="681c40e45ac21f3e5b08f1aba53153f311f13332"; BASE="http://127.0.0.1:18081"
def run(args,stdin=None):
    r=sp.run(args,input=stdin,text=True,stdout=sp.PIPE,stderr=sp.PIPE,timeout=150)
    if r.returncode: raise RuntimeError("Command failed: "+str(args[-1])[:80]+" exit="+str(r.returncode))
    return r.stdout.strip()
D=["docker"] if sp.run(["docker","info"],stdout=sp.DEVNULL,stderr=sp.DEVNULL).returncode==0 else ["sudo","-n","docker"]
def docker(*a,stdin=None): return run(D+list(a),stdin)
def check(cond,label,**kw):
    if not cond: raise RuntimeError(label)
    print(json.dumps({"status":"PASS","check":label,**kw},ensure_ascii=False),flush=True)
def cmd(*a): return docker("exec",php,"php","bin/console",*a)
ids=docker("ps","-q","--filter","label=com.docker.compose.project="+P).splitlines()
infos=json.loads(docker("inspect",*ids)); services={x["Config"]["Labels"]["com.docker.compose.service"]:x for x in infos}
check(set(services)=={"php","nginx","mysql","redis","mercure"},"S0 isolated five containers")
for n,x in services.items():
    check(x["State"]["Running"] and not x["State"]["OOMKilled"] and x["State"].get("Health",{}).get("Status")=="healthy","S0 "+n+" healthy")
php=services["php"]["Id"]; db=services["mysql"]["Id"]
env=dict(z.split("=",1) for z in services["php"]["Config"]["Env"] if "=" in z)
check(services["php"]["Config"]["Image"]=="cos-fed-staging-php:"+SHA and services["nginx"]["Config"]["Image"]=="cos-fed-staging-nginx:"+SHA,"S0 exact image SHA",sha=SHA)
check(env["COS_ORGANIZATION_ID"]==ORG and re.match(r"mysql://fed_staging:[^@]+@mysql:3306/fed_staging\?",env["DATABASE_URL"]) and env["REDIS_URL"]=="redis://redis:6379" and env["COS_AGENT_LLM_MODE"]=="fixture" and env["COS_WORKFLOW_ACTION_WORKER_ORGANIZATION"]=="" and all(env.get(k)=="0" for k in ("COS_SHOPIFY_WRITEBACK_ENABLED","COS_SHOPIFY_PUBLICATION_ENABLED","COS_MARKETING_META_ACTIVATION_ENABLED","COS_OPENCODE_ENABLED")),"S0 tenant/database and external effects fenced")
check(services["nginx"]["HostConfig"]["PortBindings"]=={"80/tcp":[{"HostIp":"127.0.0.1","HostPort":"18081"}]},"S0 loopback binding")
for n,x in services.items():
    check(all(m["Type"]=="volume" and m["Name"].startswith(P+"_") for m in x["Mounts"]),"S0 "+n+" owned volumes")
def sql(q): return docker("exec","-i",db,"sh","-ec",'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -N -s -u"$MYSQL_USER" "$MYSQL_DATABASE"',stdin=q)
check(sql("SELECT DATABASE();")=="fed_staging","S0 actual database")

from pathlib import Path
bundle=Path(sys.argv[1]); source,checkout,tree=sys.argv[2:5]
check(all(re.fullmatch("[a-f0-9]{40}",z) for z in (source,checkout,tree)),"upgrade revision args")
check(bundle.is_dir() and re.fullmatch(r"/[^,]+/cos-staging-431-upgrade\.[A-Za-z0-9]+/staging-image-bundle",str(bundle)) is not None,"upgrade dedicated image bundle")
def verify_bundle():
    r=sp.run(["sha256sum","--check","SHA256SUMS"],cwd=bundle,stdout=sp.PIPE,stderr=sp.PIPE,timeout=120,text=True)
    check(r.returncode==0,"upgrade artifact checksum")
verify_bundle()
check(set((bundle/"revision.txt").read_text().splitlines())=={"source_sha="+source,"checkout_sha="+checkout,"tree_sha="+tree},"upgrade exact artifact revision")
cfg=Path(services["php"]["Config"]["Labels"]["com.docker.compose.project.config_files"])
check(cfg.is_absolute() and re.fullmatch(r"/[^,]+/cos-staging-431\.[A-Za-z0-9]+/deploy/staging/federation-compose\.yml",str(cfg)) is not None and cfg.is_file() and not cfg.is_symlink(),"upgrade dedicated staging compose")
root=cfg.parents[2]; envfile=root/".staging.env"
check(envfile.is_file() and not envfile.is_symlink() and envfile.stat().st_uid==os.getuid(),"upgrade dedicated staging env file")
def mem(): return int(re.search(r"Mem:\s+(?:\d+\s+){5}(\d+)",run(["free","-m"])).group(1))
check(mem()>=384,"upgrade pre-load host RAM reserve")
docker("load","-i",str(bundle/"images.tar.gz"))
for n in ("php","nginx"): docker("image","inspect","cos-fed-staging-"+n+":"+checkout)
check(mem()>=256,"upgrade post-load physical reserve")
C=D+["compose","-p",P,"--env-file",str(envfile),"-f",str(cfg)]
old=envfile.read_text(); marker="COS_FED_STAGING_SHA="+SHA
check(old.splitlines().count(marker)==1,"upgrade currently pinned env")
original=json.loads(run(C+["config","--format","json"]))
def save(value):
    tmp=envfile.with_name(".staging.env.431-upgrade-tmp"); tmp.write_text(value); os.chmod(tmp,0o600); os.replace(tmp,envfile)
backup=envfile.with_name(".staging.env.before-"+checkout)
check(not backup.exists(),"upgrade backup new")
backup.write_text(old); os.chmod(backup,0o600)
try:
    save(old.replace(marker,"COS_FED_STAGING_SHA="+checkout))
    changed=json.loads(run(C+["config","--format","json"]))
    for n in ("php","nginx"):
        check(changed["services"][n]["image"]=="cos-fed-staging-"+n+":"+checkout,"upgrade pinned "+n)
        changed["services"][n]["image"]=original["services"][n]["image"]
    check(changed==original,"upgrade only two image tags changed")
    run(C+["up","-d","--no-deps","--no-build","--wait","--wait-timeout","130","php","nginx"])
    for n in ("mysql","redis","mercure"):
        check(docker("ps","-q","--filter","label=com.docker.compose.project="+P,"--filter","label=com.docker.compose.service="+n)==services[n]["Id"][:12],"upgrade preserved "+n)
    for n in ("php","nginx"):
        id=docker("ps","-q","--filter","label=com.docker.compose.project="+P,"--filter","label=com.docker.compose.service="+n)
        info=json.loads(docker("inspect",id))[0]
        check(info["Config"]["Image"]=="cos-fed-staging-"+n+":"+checkout and info["State"]["Health"]["Status"]=="healthy","upgrade healthy "+n)
    check(mem()>=256,"upgrade final host reserve")
    with u.urlopen(BASE+"/health",timeout=15) as response: check(response.status==200,"upgrade actual HTTP health")
except Exception:
    save(old)
    run(C+["up","-d","--no-deps","--no-build","--wait","--wait-timeout","130","php","nginx"])
    raise
print(json.dumps({"status":"PASS","check":"upgrade exact candidate ready","source":source,"checkout":checkout,"tree":tree}),flush=True)
