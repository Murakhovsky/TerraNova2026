#!/usr/bin/env python3
"""Actual AWS #431 staging only. No production data or external worker admission."""
import subprocess as sp,json,os,re,uuid,secrets,sys,urllib.request as u,urllib.parse as p,urllib.error as e,http.cookiejar as cj
from html.parser import HTMLParser
from datetime import datetime,timezone
P="cos-federation-staging"; ORG="federation-staging"; FOREIGN="431-foreign"; SHA=sys.argv[1]; assert re.fullmatch("[a-f0-9]{40}",SHA); BASE="http://127.0.0.1:18081"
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
check(env["COS_ORGANIZATION_ID"]==ORG and re.match(r"mysql://fed_staging:[^@]+@mysql:3306/fed_staging\?",env["DATABASE_URL"]) and env["REDIS_URL"]=="redis://redis:6379" and env["COS_AGENT_LLM_MODE"]=="fixture" and env["COS_WORKFLOW_ACTION_WORKER_ORGANIZATION"]==env["COS_FEDERATION_CANONICAL_ORGANIZATION"]=="" and all(env.get(k)=="0" for k in ("COS_SHOPIFY_WRITEBACK_ENABLED","COS_SHOPIFY_PUBLICATION_ENABLED","COS_MARKETING_META_ACTIVATION_ENABLED","COS_OPENCODE_ENABLED")),"S0 tenant/database and external effects fenced")
check(services["nginx"]["HostConfig"]["PortBindings"]=={"80/tcp":[{"HostIp":"127.0.0.1","HostPort":"18081"}]},"S0 loopback binding")
for n,x in services.items():
    check(all(m["Type"]=="volume" and m["Name"].startswith(P+"_") for m in x["Mounts"]),"S0 "+n+" owned volumes")
def sql(q): return docker("exec","-i",db,"sh","-ec",'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -N -s -u"$MYSQL_USER" "$MYSQL_DATABASE"',stdin=q)
check(sql("SELECT DATABASE();")=="fed_staging","S0 actual database")
status=cmd("cos:schema:status"); print("S0 canonical migration status "+status[:18000],flush=True)
print("S0 Doctrine "+cmd("doctrine:migrations:status","--no-interaction"),flush=True)
print("S0 DI "+cmd("lint:container"),flush=True)
for route in ("/auth/login","/workspace/capabilities","/workspace/property/bulk","/sales/leads","/workspace/unified/property"):
    check("matches" in cmd("router:match",route,"--method=GET"),"S0 router "+route)
check(int(sql("SELECT COUNT(*) FROM cos_organizations WHERE id='"+ORG+"';"))<=1,"S0 fixture scope")
uid=uuid.uuid4().hex[:12]; aid="PROP-"+uuid.uuid4().hex[:20].upper(); fid="PROP-"+uuid.uuid4().hex[:20].upper()
def actor(role,label=""):
    mail="431-"+role+"-"+label+uid+"@example.test"; pw=secrets.token_hex(20)
    h=docker("exec","-i",php,"php","-r","echo password_hash(trim(stream_get_contents(STDIN)),PASSWORD_DEFAULT);",stdin=pw)
    sql(f"INSERT INTO tn_users(organization_id,email,password_hash,full_name,role,status) VALUES ('{ORG}','{mail}','{h}','431 {role}','{role}','active'); INSERT INTO cos_organization_memberships(organization_id,user_id,role,status) SELECT '{ORG}',id,'{role}','ACTIVE' FROM tn_users WHERE organization_id='{ORG}' AND email='{mail}';")
    return mail,pw
sql(f"INSERT IGNORE INTO cos_organizations(id,name,status) VALUES ('{ORG}','431 isolated staging','ACTIVE'),('{FOREIGN}','431 foreign fixture','ACTIVE');")
admin=actor("admin"); reviewer=actor("admin","reviewer-")
check(True,"S0 synthetic staging identities and inventory",tenant=ORG,foreign=FOREIGN)
class NoRedirect(u.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs): return None
class Inputs(HTMLParser):
    def __init__(self,html):
        super().__init__(); self.values={}; self.feed(html)
    def handle_starttag(self,t,a):
        d=dict(a)
        if t=="input" and d.get("name") and "value" in d: self.values.setdefault(d["name"],d["value"])
class Session:
    def __init__(self): self.op=u.build_opener(u.ProxyHandler({}),u.HTTPCookieProcessor(cj.CookieJar()),NoRedirect())
    def req(self,path,form=None,data=None,headers=None,raw=None):
        h=dict(headers or {}); body=None
        if form is not None: body=p.urlencode(form).encode(); h["Content-Type"]="application/x-www-form-urlencoded"
        if data is not None: body=json.dumps(data).encode(); h["Content-Type"]="application/json"
        if raw is not None: body=raw
        try: r=self.op.open(u.Request(BASE+path,data=body,headers=h),timeout=30)
        except e.HTTPError as ex: r=ex
        with r: return r.status,r.headers,r.read().decode(errors="replace")
    def login(self,cred,path):
        st,_,_=self.req("/auth/login"); check(st==200,"login form")
        st,_,_=self.req("/auth/login",form={"email":cred[0],"password":cred[1]}); check(st in (302,303),"authenticated test actor")
        st,_,html=self.req(path); check(st==200,"authenticated "+path)
        token=Inputs(html).values.get("csrf_token",""); check(len(token)>10,"session csrf present")
        return token,html
def invoke(s,token,cap,data,expected=200):
    st,hr,body=s.req("/api/v1/capabilities/"+cap+"/invoke",data=data,headers={"X-CSRF-Token":token})
    check(st==expected,cap+" HTTP "+str(st))
    return json.loads(body) if st==200 else {}



from pathlib import Path
a=Session(); csrf,_=a.login(admin,"/workspace/capabilities")
b=Session(); bt,_=b.login(reviewer,"/workspace/capabilities")
owner=sql(f"SELECT id FROM tn_users WHERE email='{admin[0]}' AND organization_id='{ORG}';")
review=sql(f"SELECT id FROM tn_users WHERE email='{reviewer[0]}' AND organization_id='{ORG}';")
check(owner.isdigit() and review.isdigit() and owner!=review,"S3 two separate authenticated synthetic actors")
def count(): return int(sql(f"SELECT COUNT(*) FROM tn_property_assets WHERE organization_id='{ORG}';"))
before=count()
sql(f"""INSERT INTO cos_policies(id,organization_id,code,name,action_type,conditions,decision,priority,version,status) VALUES ('policy-431-bulk-step','{ORG}','431-bulk-step','431 isolated native batch step','property.bulk.create',JSON_ARRAY(),'APPROVAL_REQUIRED',1,1,'ACTIVE') ON DUPLICATE KEY UPDATE status='ACTIVE';""")
def queue(action,admit=False):
    # Queue worker is global to its DB; refuse unrelated pending/running jobs before EVERY bounded invocation.
    rows=sql("SELECT CONCAT(organization_id,'|',type,'|',JSON_UNQUOTE(JSON_EXTRACT(payload,'$.action_id'))) FROM cos_jobs WHERE status IN ('PENDING','RUNNING','FAILED');").splitlines()
    check(rows==[ORG+"|ACTION_EXECUTION|"+action],"S3 queue only expected isolated Action",action=action)
    opts=["-e","COS_WORKFLOW_ACTION_WORKER_ORGANIZATION="+ORG] if admit else []
    result=json.loads(docker("exec",*opts,php,"php","bin/console","cos:queue:run","--worker-id=431-"+uid,"--limit=1"))
    check(result.get("processed")==1,"S3 bounded canonical worker processed one")
def state(action): return sql(f"SELECT status FROM cos_actions WHERE organization_id='{ORG}' AND id='{action}';")
def approve(action):
    approval=sql(f"SELECT id FROM cos_approvals WHERE organization_id='{ORG}' AND action_id='{action}' AND status='PENDING';")
    check(bool(re.fullmatch("[a-f0-9]{32}",approval)),"S3 pending canonical approval",approval=approval)
    path="/cos/approval/"+approval+"/approve"
    a.req(path,form={"csrf_token":csrf,"note":"Synthetic owner negative test"})
    check(sql(f"SELECT status FROM cos_approvals WHERE organization_id='{ORG}' AND id='{approval}';")=="PENDING","S3 owner self approval denied")
    st,hr,_=b.req(path,form={"csrf_token":bt,"note":"Synthetic second actor functional test; not human operator certificate"})
    check(st in (302,303) and "APPROVED" in hr.get("Location",""),"S3 second synthetic actor approval via Web")
    check(sql(f"SELECT CONCAT(status,'|',decided_by_type,'|',decided_by_id) FROM cos_approvals WHERE organization_id='{ORG}' AND id='{approval}';")=="APPROVED|USER|"+review,"S3 distinct actor recorded",approval=approval)
    return approval
def post(path,form):
    st,hr,_=a.req(path,form=dict(form,csrf_token=csrf))
    check(st==303,"S3 Web command "+path.split("/")[-1])
    return hr.get("Location","")
# Preserve invalid historical approval and close its sole job through the canonical
# fail-closed execution gate. Never enable worker admission for this Action.
bad="b4c467475ed58e07ed30fe56601da70b"
bad_batch="bulk-391d977f7e7a413cd25563cd"
check(sql(f"SELECT COUNT(*) FROM cos_actions a JOIN cos_approvals p ON p.organization_id=a.organization_id AND p.action_id=a.id WHERE a.organization_id='{ORG}' AND a.id='{bad}' AND a.target_id='{bad_batch}' AND a.type='property.bulk.create' AND a.idempotency_key LIKE 'wf:%' AND a.status='QUEUED' AND p.status='APPROVED' AND p.decided_by_id=a.source_id AND p.decided_by_type='USER';")=="1","S3 exact historical self-approved Action")
check(sql(f"SELECT COUNT(*) FROM cos_action_attempts WHERE organization_id='{ORG}' AND action_id='{bad}';")=="0","S3 historical Action never attempted")
check(sql(f"SELECT COUNT(*) FROM cos_property_bulk_items WHERE organization_id='{ORG}' AND batch_id='{bad_batch}' AND native_asset_id IS NOT NULL;")=="0","S3 historical batch no receipts")
queue(bad)
check(state(bad)=="FAILED" and count()==before,"S3 fail-closed worker refused old Action with zero native writes")
check(sql(f"SELECT CONCAT(status,'|',attempts) FROM cos_jobs WHERE organization_id='{ORG}' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.action_id'))='{bad}';")=="DEAD|1","S3 invalid Action terminal job, no retry")
check(sql(f"SELECT COUNT(*) FROM cos_action_attempts WHERE organization_id='{ORG}' AND action_id='{bad}' AND status='FAILED' AND error LIKE '%disabled pending canonical worker cutover%';")=="1","S3 explicit closed gate receipt")
boundary="cos431"+uuid.uuid4().hex
csv="type_code,city,address,area_total\nhouse,Lviv,431 execution "+uid+" A,100\napartment,Lviv,431 execution "+uid+" B,60\n"
raw=(f"--{boundary}\r\nContent-Disposition: form-data; name=\"csrf_token\"\r\n\r\n{csrf}\r\n--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"431.csv\"\r\nContent-Type: text/csv\r\n\r\n{csv}\r\n--{boundary}--\r\n").encode()
st,hr,_=a.req("/workspace/property/bulk/upload",raw=raw,headers={"Content-Type":"multipart/form-data; boundary="+boundary})
batch=p.parse_qs(p.urlsplit(hr.get("Location","")).query).get("batch",[""])[0]
check(st==303 and re.fullmatch(r"bulk-[a-f0-9]{24}",batch),"S3 real fresh CSV batch",batch=batch)
api="/api/v1/property/bulk/"+batch
def read():
    st,_,body=a.req(api); check(st==200,"S3 batch API read"); return json.loads(body)
x=read(); check(x["state"]=="staged" and x["count"]==2,"S3 staged two CSV entries")
check("notice=planned" in post("/workspace/property/bulk/"+batch+"/propose",{"digest":x["digest"]}),"S3 proposal")
x=read(); plan=x["plan_id"]; check(bool(re.fullmatch("plan-[a-f0-9]{24}",plan)),"S3 exact Plan",plan=plan)
check("approval_requested" in post("/workspace/goals/plans/"+plan+"/request-approval",{}),"S3 Plan approval requested")
action=sql(f"SELECT id FROM cos_actions WHERE organization_id='{ORG}' AND type='cos.federation.plan.approval' AND target_id='{plan}';")
check(bool(re.fullmatch("[a-f0-9]{32}",action)) and state(action)=="PENDING_APPROVAL","S3 Plan approval Action")
approve(action); queue(action)
check(state(action)=="COMPLETED" and sql(f"SELECT state FROM cos_federation_plans WHERE organization_id='{ORG}' AND plan_id='{plan}';")=="approved" and count()==before,"S3 authoritative Plan approval receipt")
# Temporarily enable ONLY new-run HTTP rollout in the isolated existing project.
cfg=Path(services["php"]["Config"]["Labels"]["com.docker.compose.project.config_files"])
check(cfg.is_absolute() and re.fullmatch(r"/[^,]+/cos-staging-431\.[A-Za-z0-9]+/deploy/staging/federation-compose\.yml",str(cfg)) is not None and cfg.is_file() and not cfg.is_symlink(),"S3 stage-only config")
root=cfg.parents[2]; ef=root/".staging.env"; check(ef.is_file() and not ef.is_symlink(),"S3 staging env")
C=D+["compose","-p",P,"--env-file",str(ef),"-f",str(cfg)]
old=cfg.read_text(); marker='  COS_FEDERATION_CANONICAL_ORGANIZATION: ""\n'
check(old.count(marker)==1 and '  COS_WORKFLOW_ACTION_WORKER_ORGANIZATION: ""' in old,"S3 both rollout flags normally closed")
original=json.loads(run(C+["config","--format","json"]))
def save(value):
    tmp=cfg.with_name(cfg.name+".431-run-tmp"); tmp.write_text(value); os.chmod(tmp,0o600); os.replace(tmp,cfg)
def restart():
    global php
    run(C+["up","-d","--no-deps","--no-build","--wait","--wait-timeout","100","php"])
    php=docker("ps","-q","--filter","label=com.docker.compose.project="+P,"--filter","label=com.docker.compose.service=php")
    check(bool(php),"S3 staging PHP restarted")
    for n in ("mysql","redis","nginx","mercure"):
        check(docker("ps","-q","--filter","label=com.docker.compose.project="+P,"--filter","label=com.docker.compose.service="+n)==services[n]["Id"][:12],"S3 unchanged "+n)
try:
    save(old.replace(marker,'  COS_FEDERATION_CANONICAL_ORGANIZATION: '+ORG+'\n'))
    modified=json.loads(run(C+["config","--format","json"]))
    v=modified["services"]["php"]["environment"]
    check(v["COS_FEDERATION_CANONICAL_ORGANIZATION"]==ORG and v["COS_WORKFLOW_ACTION_WORKER_ORGANIZATION"]=="","S3 HTTP only rollout")
    v["COS_FEDERATION_CANONICAL_ORGANIZATION"]=""
    if "x-staging-app-env" in modified: modified["x-staging-app-env"]["COS_FEDERATION_CANONICAL_ORGANIZATION"]=""
    check(modified==original,"S3 exact config diff one stage flag")
    restart()
    result=post("/workspace/goals/plans/"+plan+"/start",{})
    check("run_started" in result,"S3 canonical run started "+result[:150])
    rid=sql(f"SELECT run_id FROM cos_workflow_runs WHERE organization_id='{ORG}' AND source_plan_id='{plan}';")
    check(bool(re.fullmatch("run-[a-f0-9]{24}",rid)),"S3 one canonical run",run=rid)
    advance="/workspace/goals/runs/"+rid+"/advance"
    result=post(advance,{})
    if "run_advanced" in result: result=post(advance,{})
    check("step_approval_waiting" in result,"S3 Step awaiting second approval "+result[:150])
    step=sql(f"SELECT id FROM cos_actions WHERE organization_id='{ORG}' AND type='property.bulk.create' AND target_id='{batch}';")
    check(bool(re.fullmatch("[a-f0-9]{32}",step)) and state(step)=="PENDING_APPROVAL" and count()==before,"S3 step cannot write before approval",action=step)
    approve(step)
    check("action_queued" in post(advance,{}),"S3 approved step claimed and queued")
    queue(step,True)
    check(state(step)=="COMPLETED","S3 authoritative property Action completed",action=step)
    check(count()==before+2,"S3 exactly two native Property writes")
    post(advance,{}); post(advance,{})
    x=read()
    check(x["state"]=="verified" and all(i["native_asset_id"] for i in x["items"]),"S3 two native receipts",batch=batch,assets=[i["native_asset_id"] for i in x["items"]])
    check(sql(f"SELECT state FROM cos_workflow_runs WHERE organization_id='{ORG}' AND run_id='{rid}';")=="completed","S3 canonical Run completed")
    post(advance,{})
    check(count()==before+2 and sql(f"SELECT COUNT(*) FROM cos_action_attempts WHERE organization_id='{ORG}' AND action_id='{step}';")=="1","S3 replay no extra writes or attempts")
    check(sql(f"SELECT COUNT(*) FROM cos_federation_runs WHERE organization_id='{ORG}' AND plan_id='{plan}';")=="0","S3 no legacy execution writer")
    corr=sql(f"SELECT correlation_id FROM cos_workflow_runs WHERE organization_id='{ORG}' AND run_id='{rid}';")
    check(bool(re.fullmatch("[A-Za-z0-9_.:-]{1,40}",corr)) and sql(f"SELECT correlation_id FROM cos_actions WHERE organization_id='{ORG}' AND id='{step}';")==corr,"S5 Workflow to Action correlation")
    for item in x["items"]:
        asset=item["native_asset_id"]
        check(bool(re.fullmatch("PROP-[A-F0-9]{20}",asset)),"S5 exact native Asset ID")
        check(int(sql(f"SELECT COUNT(*) FROM cos_audit_log WHERE organization_id='{ORG}' AND subject_id='{asset}' AND correlation_id='{corr}';"))>=1,"S5 native audit correlation",asset=asset)
    for mode in ("result","process","expert"):
        st,hr,_=a.req("/workspace/goals/mode",form={"csrf_token":csrf,"mode":mode,"run":rid})
        check(st==303,"S4 selected "+mode)
        st,_,html=a.req("/workspace/goals?run="+rid)
        check(st==200 and 'data-run-id="'+rid+'"' in html and 'data-experience-mode="'+mode+'"' in html,"S4 same completed Run "+mode)
    print(json.dumps({"status":"EVIDENCE","check":"S3 synthetic two-actor functional acceptance; independent operator sign-off still required","batch":batch,"plan":plan,"run":rid,"action":step}),flush=True)
finally:
    save(old)
    restart()
    info=json.loads(docker("inspect",php))[0]; e=dict(z.split("=",1) for z in info["Config"]["Env"] if "=" in z)
    check(e["COS_FEDERATION_CANONICAL_ORGANIZATION"]==e["COS_WORKFLOW_ACTION_WORKER_ORGANIZATION"]=="","S3 rollback both gates closed")
