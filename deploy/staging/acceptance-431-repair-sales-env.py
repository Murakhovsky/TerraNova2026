#!/usr/bin/env python3
"""Actual AWS #431 staging only. No production data or external worker admission."""
import subprocess as sp,json,os,re,uuid,secrets,urllib.request as u,urllib.parse as p,urllib.error as e,http.cookiejar as cj
from html.parser import HTMLParser
from datetime import datetime,timezone
P="cos-federation-staging"; ORG="federation-staging"; FOREIGN="431-foreign"; SHA="02841f5243373982f789d3bfe180fd3273e24705"; BASE="http://127.0.0.1:18081"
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
cfg=Path(services["php"]["Config"]["Labels"]["com.docker.compose.project.config_files"])
check(cfg.is_absolute() and re.fullmatch(r"/[^,]+/cos-staging-431\.[A-Za-z0-9]+/deploy/staging/federation-compose\.yml",str(cfg)) is not None and cfg.is_file() and not cfg.is_symlink(),"patch dedicated staging compose")
root=cfg.parents[2]; envfile=root/".staging.env"
check(envfile.is_file() and not envfile.is_symlink() and envfile.stat().st_uid==os.getuid(),"patch dedicated staging env file")
def available():
    return int(re.search(r"Mem:\s+(?:\d+\s+){5}(\d+)",run(["free","-m"])).group(1))
check(available()>=256,"patch physical host reserve")
C=D+["compose","-p",P,"--env-file",str(envfile),"-f",str(cfg)]
old=cfg.read_text()
extra='  COS_ENGINEERING_GITHUB_REPOSITORY: ""\n  COS_ENGINEERING_GITHUB_TOKEN: ""\n  COS_ENGINEERING_GITHUB_BASE_BRANCH: main\n'
marker='  COS_OPENCODE_ENABLED: "0"\n'
check(old.count(marker)==1 and "COS_ENGINEERING_GITHUB_REPOSITORY:" not in old,"patch exact missing variables")
original=json.loads(run(C+["config","--format","json"]))
new=old.replace(marker,marker+extra)
backup=cfg.with_name(cfg.name+".431-before-engineering-env")
if backup.exists(): check(backup.is_file() and not backup.is_symlink() and backup.read_text()==old,"patch rollback backup matches unchanged config")
else: backup.write_text(old); os.chmod(backup,0o600)
def save(content):
    tmp=cfg.with_name(cfg.name+".431-tmp")
    tmp.write_text(content); os.chmod(tmp,0o600); os.replace(tmp,cfg)
try:
    save(new)
    changed=json.loads(run(C+["config","--format","json"]))
    target=changed["services"]["php"]["environment"]
    for k,v in {"COS_ENGINEERING_GITHUB_REPOSITORY":"","COS_ENGINEERING_GITHUB_TOKEN":"","COS_ENGINEERING_GITHUB_BASE_BRANCH":"main"}.items():
        check(target.pop(k)==v,"patch fail-closed "+k)
    # Compose may retain the source YAML extension anchor in rendered JSON.
    anchor=changed.get("x-staging-app-env")
    if isinstance(anchor,dict):
        for k,v in {"COS_ENGINEERING_GITHUB_REPOSITORY":"","COS_ENGINEERING_GITHUB_TOKEN":"","COS_ENGINEERING_GITHUB_BASE_BRANCH":"main"}.items():
            check(anchor.pop(k)==v,"patch anchor "+k)
    def diffpaths(a,b,p=""):
        if isinstance(a,dict) and isinstance(b,dict):
            return [x for k in sorted(a.keys()|b.keys()) for x in (diffpaths(a[k],b[k],p+"/"+k) if k in a and k in b else [p+"/"+k])]
        return [] if a==b else [p]
    diff=diffpaths(original,changed)
    if diff: print("Unexpected config paths (no values): "+str(diff),flush=True)
    check(not diff,"patch only three environment values changed")
    print(run(C+["up","-d","--no-deps","--no-build","--wait","--wait-timeout","100","php"]),flush=True)
    new_id=docker("ps","-q","--filter","label=com.docker.compose.project="+P,"--filter","label=com.docker.compose.service=php")
    info=json.loads(docker("inspect",new_id))[0]; newenv=dict(z.split("=",1) for z in info["Config"]["Env"] if "=" in z)
    check(info["Config"]["Image"]=="cos-fed-staging-php:"+SHA and newenv.get("COS_ENGINEERING_GITHUB_TOKEN")=="","patch same application SHA no GitHub token")
    for n in ("mysql","redis","nginx","mercure"):
        check(docker("ps","-q","--filter","label=com.docker.compose.project="+P,"--filter","label=com.docker.compose.service="+n)==services[n]["Id"][:12],"patch unchanged "+n)
    check(available()>=256,"patch reserve after restart")
    with u.urlopen(BASE+"/health",timeout=10) as response: check(response.status==200,"patch health HTTP 200")
except Exception:
    save(old)
    run(C+["up","-d","--no-deps","--no-build","--wait","--wait-timeout","100","php"])
    raise
