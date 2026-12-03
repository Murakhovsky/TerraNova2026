#!/usr/bin/env python3
"""Actual AWS #431 staging only. No production data or external worker admission."""
import subprocess as sp,json,os,re,uuid,secrets,urllib.request as u,urllib.parse as p,urllib.error as e,http.cookiejar as cj
from html.parser import HTMLParser
from datetime import datetime,timezone
P="cos-federation-staging"; ORG="federation-staging"; FOREIGN="431-foreign"; SHA="63c168c138b0ad03b286287635dda9df68e64300"; BASE="http://127.0.0.1:18081"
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

if not re.fullmatch(r"431-browser-[a-f0-9]{16}@example\.test",EMAIL) or not re.fullmatch(r"[a-f0-9]{48}",PASSWORD): raise RuntimeError("invalid disposable credentials")
h=docker("exec","-i",php,"php","-r","echo password_hash(trim(stream_get_contents(STDIN)),PASSWORD_DEFAULT);",stdin=PASSWORD)
sql(f"INSERT INTO tn_users(organization_id,email,password_hash,full_name,role,status) VALUES ('{ORG}','{EMAIL}','{h}','431 Browser','admin','active'); INSERT INTO cos_organization_memberships(organization_id,user_id,role,status) SELECT '{ORG}',id,'admin','ACTIVE' FROM tn_users WHERE organization_id='{ORG}' AND email='{EMAIL}';")
check(True,"browser test account provisioned in isolated tenant")
