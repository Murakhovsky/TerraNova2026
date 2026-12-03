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
status=cmd("cos:schema:status"); print("S0 canonical migration status "+status[:18000],flush=True)
print("S0 Doctrine "+cmd("doctrine:migrations:status","--no-interaction"),flush=True)
print("S0 DI "+cmd("lint:container"),flush=True)
for route in ("/auth/login","/workspace/capabilities","/workspace/property/bulk","/sales/leads","/workspace/unified/property"):
    check("matches" in cmd("router:match",route,"--method=GET"),"S0 router "+route)
check(int(sql("SELECT COUNT(*) FROM cos_organizations WHERE id='"+ORG+"';"))<=1,"S0 fixture scope")
uid=uuid.uuid4().hex[:12]; aid="PROP-"+uuid.uuid4().hex[:20].upper(); fid="PROP-"+uuid.uuid4().hex[:20].upper()
def actor(role):
    mail="431-"+role+"-"+uid+"@example.test"; pw=secrets.token_hex(20)
    h=docker("exec","-i",php,"php","-r","echo password_hash(trim(stream_get_contents(STDIN)),PASSWORD_DEFAULT);",stdin=pw)
    sql(f"INSERT INTO tn_users(organization_id,email,password_hash,full_name,role,status) VALUES ('{ORG}','{mail}','{h}','431 {role}','{role}','active'); INSERT INTO cos_organization_memberships(organization_id,user_id,role,status) SELECT '{ORG}',id,'{role}','ACTIVE' FROM tn_users WHERE organization_id='{ORG}' AND email='{mail}';")
    return mail,pw
sql(f"""INSERT IGNORE INTO cos_organizations(id,name,status) VALUES ('{ORG}','431 isolated staging','ACTIVE'),('{FOREIGN}','431 foreign fixture','ACTIVE');
INSERT INTO cos_organization_modules(organization_id,module_id,enabled) VALUES ('{ORG}','federation',1),('{ORG}','sales',1),('{ORG}','property',1) ON DUPLICATE KEY UPDATE enabled=1;
INSERT INTO cos_module_installations(organization_id,module_id,status,installed_version,schema_version) VALUES ('{ORG}','federation','INSTALLED','1.0.0','1.0.0'),('{ORG}','sales','INSTALLED','1.0.0','0.8.6'),('{ORG}','property','INSTALLED','1.0.0','1.0.0') ON DUPLICATE KEY UPDATE status='INSTALLED';
INSERT INTO tn_property_assets(organization_id,asset_id,kind,type_code,lifecycle) VALUES ('{ORG}','{aid}','residential','house','unknown'),('{FOREIGN}','{fid}','residential','house','unknown');
INSERT INTO tn_property_inventory_items(organization_id,inventory_id,asset_id,transaction_type,status,price_amount,price_currency) VALUES ('{ORG}','INV-{uuid.uuid4().hex[:20].upper()}','{aid}','sale','available',100000,'USD'),('{FOREIGN}','INV-{uuid.uuid4().hex[:20].upper()}','{fid}','sale','available',100000,'USD');""")
admin=actor("admin"); buyer=actor("buyer")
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
a=Session(); csrf,html=a.login(admin,"/workspace/capabilities")
b=Session(); bt,_=b.login(buyer,"/account/access")
x=invoke(a,csrf,"property.asset.search",{"q":aid,"page":1,"per_page":10}); check(x.get("ok") and x["data"]["pagination"]["total"]==1 and x["data"]["items"][0]["property"]["asset_id"]==aid,"S1 native tenant search",asset=aid)
x=invoke(a,csrf,"property.asset.get",{"reference":aid}); check(x.get("ok") and x["data"]["property"]["asset_id"]==aid,"S1 native get")
x=invoke(a,csrf,"property.asset.search",{"q":fid}); check(x.get("ok") and x["data"]["pagination"]["total"]==0,"S1 foreign search denied")
x=invoke(a,csrf,"property.asset.get",{"reference":fid}); check(x.get("ok") and x["data"] is None,"S1 foreign get denied")
invoke(a,csrf,"property.asset.search",{"q":fid,"organization_id":FOREIGN},422)
x=invoke(a,csrf,"property.asset.search",{"q":"nothing-"+uid}); check(x.get("ok") and x["data"]["pagination"]["total"]==0,"S1 empty query")
check(a.req("/api/v1/properties/"+fid)[0]==404 and b.req("/api/v1/capabilities")[0]==403 and b.req("/workspace/capabilities")[0]==403,"S1 direct foreign and buyer denials")
def count(): return int(sql("SELECT COUNT(*) FROM tn_property_assets WHERE organization_id='"+ORG+"';"))
before=count(); key=Inputs(html).values.get("idempotency_key",""); check(bool(key),"S2 canonical form key")
form={"csrf_token":csrf,"idempotency_key":key,"type_code":"house","city":"Lviv","address":"431 "+uid,"region":"Lviv","area_total":"85.5"}
bad=dict(form,csrf_token="bad",idempotency_key="bad-"+uid)
check(a.req("/workspace/capabilities/property/create",form=bad)[0] in (400,403) and count()==before,"S2 invalid CSRF no write")
denied=dict(form,csrf_token=bt,idempotency_key="buyer-"+uid)
st,hr,_=b.req("/workspace/capabilities/property/create",form=denied)
check(st==303 and "notice=invalid" in hr.get("Location","") and count()==before,"S2 buyer form no write")
st,hr,_=a.req("/workspace/capabilities/property/create",form=form); ref=p.parse_qs(p.urlsplit(hr.get("Location","")).query).get("reference",[""])[0]
check(st==303 and re.fullmatch(r"PROP-[A-F0-9]{20}",ref) and count()==before+1,"S2 native create",asset=ref)
x=invoke(a,csrf,"property.asset.get",{"reference":ref}); check(x.get("ok") and x["data"]["property"]["asset_id"]==ref,"S2 independent readback")
st,hr,_=a.req("/workspace/capabilities/property/create",form=form)
check(st==303 and p.parse_qs(p.urlsplit(hr.get("Location","")).query).get("reference")==[ref] and count()==before+1,"S2 same-key replay exactly once",asset=ref)

failures=[]
def block(name,fn):
    try: fn()
    except Exception as exc:
        failures.append(name)
        print(json.dumps({"status":"FAIL","check":name,"reason":str(exc)[:180]}),flush=True)
def sales():
    own="431 Sales "+uid; other="431 Foreign "+uid
    sql(f"INSERT INTO tn_leads(organization_id,full_name,role,deal_type,status,assigned_user_id,source_page,email) SELECT '{ORG}','{own}','buyer','sale','new',id,'staging-431','lead-{uid}@example.test' FROM tn_users WHERE email='{admin[0]}'; INSERT INTO tn_leads(organization_id,full_name,role,deal_type,status,source_page) VALUES ('{FOREIGN}','{other}','buyer','sale','new','staging-431');")
    print("Sales fixture rows "+sql(f"SELECT organization_id,id,COALESCE(assigned_user_id,0) FROM tn_leads WHERE full_name IN ('{own}','{other}');"),flush=True)
    print("Sales activation "+sql(f"SELECT m.module_id,m.enabled,i.status,i.installed_version,i.schema_version FROM cos_organization_modules m JOIN cos_module_installations i ON m.organization_id=i.organization_id AND m.module_id=i.module_id WHERE m.organization_id='{ORG}' AND m.module_id='sales';"),flush=True)
    failed=False
    for scope in ("self","tenant"):
        path="?status=new&scope="+scope+"&q="+p.quote(uid)
        st,_,body=a.req("/api/v1/sales/leads"+path)
        x=json.loads(body) if st==200 else {}
        names=[i["name"] for i in x.get("data",{}).get("items",[])]
        check(st==200 and own in names and other not in names,"S1 Sales API tenant query "+scope)
        st,_,html=a.req("/sales/leads"+path)
        print(json.dumps({"check":"Sales web diagnostic","scope":scope,"http":st,"own":own in html,"foreign":other in html,"read_error":"тимчасово недоступний" in html,"page_state":re.findall(r'data-cos-page-state="([^"]+)"',html)[:3]}),flush=True)
        if st==200 and own in html and other not in html: check(True,"S1 Sales "+scope+" query/readmodel")
        else: raise RuntimeError("Sales scope "+scope)
    check(b.req("/sales/leads")[0] in (403,404),"S1 Sales buyer denied")
    st,_,body=a.req("/api/v1/sales/leads?q="+p.quote("no-"+uid))
    check(st==200 and not json.loads(body)["data"]["items"],"S1 Sales empty response")
    foreign_id=sql(f"SELECT id FROM tn_leads WHERE organization_id='{FOREIGN}' AND full_name='{other}';")
    check(a.req("/api/v1/sales/leads/"+foreign_id)[0]==404,"S1 Sales foreign direct denial")
def modes():
    path="/workspace/unified/property?reference="+ref
    for mode in ("result","process","expert","result"):
        st,_,_=a.req(path,form={"csrf_token":csrf,"mode":mode})
        check(st==303,"S4 mode selection "+mode)
        st,_,page=a.req(path)
        check(st==200 and 'data-experience-mode="'+mode+'"' in page and 'data-cos-native-property="'+ref+'"' in page and count()==before+1,"S4 same native Entity "+mode)
    check(b.req(path)[0] in (403,404),"S4 buyer cannot gain Entity access")
def bulk():
    sql(f"""INSERT INTO cos_policies(id,organization_id,code,name,action_type,conditions,decision,priority,version,status) VALUES ('policy-431-plan-approval','{ORG}','431-plan-approval','431 isolated approval','cos.federation.plan.approval',JSON_ARRAY(),'APPROVAL_REQUIRED',10,1,'ACTIVE') ON DUPLICATE KEY UPDATE status='ACTIVE';""")
    check(a.req("/workspace/property/bulk")[0]==200,"S3 bulk UI available")
    def upload(csv):
        boundary="cos431"+uuid.uuid4().hex
        raw=(f"--{boundary}\r\nContent-Disposition: form-data; name=\"csrf_token\"\r\n\r\n{csrf}\r\n--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"431.csv\"\r\nContent-Type: text/csv\r\n\r\n{csv}\r\n--{boundary}--\r\n").encode()
        return a.req("/workspace/property/bulk/upload",raw=raw,headers={"Content-Type":"multipart/form-data; boundary="+boundary})
    header="type_code,city,address,area_total\n"; one="house,Lviv,431 bulk "+uid+" A,100\n"; two="apartment,Lviv,431 bulk "+uid+" B,60\n"
    check(upload(header+one+one)[0]==422,"S3 duplicate CSV rejected")
    check(upload(header+"unknown,Lviv,invalid,abc\n")[0]==422,"S3 invalid CSV rejected")
    st,hr,_=upload(header+one+two); batch=p.parse_qs(p.urlsplit(hr.get("Location","")).query).get("batch",[""])[0]
    check(st==303 and re.fullmatch(r"bulk-[a-f0-9]{24}",batch),"S3 valid CSV staged",batch=batch)
    api="/api/v1/property/bulk/"+batch
    st,_,body=a.req(api); x=json.loads(body)
    check(st==200 and x["state"]=="staged" and x["count"]==2 and all(i["native_asset_id"] is None for i in x["items"]),"S3 preview unexecuted")
    check(Session().req(api)[0] in (401,403,404),"S3 anonymous denied")
    propose="/workspace/property/bulk/"+batch+"/propose"
    check(a.req(propose,form={"csrf_token":csrf,"digest":"0"*64})[0]==422,"S3 forged digest denied")
    st,hr,_=a.req(propose,form={"csrf_token":csrf,"digest":x["digest"]})
    check(st==303 and "notice=planned" in hr.get("Location",""),"S3 canonical proposal")
    st,_,body=a.req(api); x=json.loads(body); plan=x["plan_id"]
    check(st==200 and x["state"]=="planned" and re.fullmatch(r"plan-[a-z0-9]{24}",plan) and all(i["native_asset_id"] is None for i in x["items"]),"S3 planned no native execution",batch=batch,plan=plan)
    st,hr,_=a.req("/workspace/goals/plans/"+plan+"/start",form={"csrf_token":csrf})
    check(st==303 and "blocker=" in hr.get("Location","") and count()==before+1,"S3 unapproved start denied no native write")
    st,hr,_=a.req("/workspace/goals/plans/"+plan+"/request-approval",form={"csrf_token":csrf})
    check(st==303 and "approval_requested" in hr.get("Location",""),"S3 approval requested")
    action=sql(f"SELECT id FROM cos_actions WHERE organization_id='{ORG}' AND type='cos.federation.plan.approval' AND target_id='{plan}' AND status='PENDING_APPROVAL';")
    check(bool(re.fullmatch(r"[a-f0-9]{32}",action)),"S3 canonical pending Action",action=action)
    approval=sql(f"SELECT id FROM cos_approvals WHERE organization_id='{ORG}' AND action_id='{action}' AND status='PENDING';")
    check(bool(re.fullmatch(r"[a-f0-9]{32}",approval)),"S3 independent approval pending",approval=approval)
    path="/workspace/property/bulk?batch="+batch
    for mode in ("result","process","expert","result"):
        st,_,_=a.req(path,form={"csrf_token":csrf,"mode":mode})
        check(st==303,"S4 batch mode "+mode)
        st,_,page=a.req(path)
        check(st==200 and 'data-experience-mode="'+mode+'"' in page and 'data-property-bulk-operation="'+batch+'"' in page and 'data-cos-adaptive-trigger="approval_required"' in page and 'data-cos-adaptive-trigger="external_outcome_unknown"' in page,"S4 truthful pending batch "+mode)
    st,_,body=a.req(api); x=json.loads(body)
    check(st==200 and x["state"]=="planned" and x["plan_id"]==plan and all(i["native_asset_id"] is None for i in x["items"]) and count()==before+1,"S4 modes did not execute batch")
    print(json.dumps({"status":"BLOCKED","check":"S3 independent human approval and worker not admitted","batch":batch,"plan":plan,"approval":approval}),flush=True)
def observe():
    st,h,_=a.req("/api/v1/properties/"+ref)
    corr=h.get("X-Correlation-ID","")
    check(st==200 and bool(re.fullmatch(r"[A-Za-z0-9_-]{8,80}",corr)),"S5 HTTP correlation header",correlation=corr,asset=ref)
    rows=sql(f"SELECT COUNT(*) FROM cos_audit_log WHERE organization_id='{ORG}' AND subject_id='{ref}';")
    print(json.dumps({"status":"EVIDENCE","check":"S5 native audit subject count","asset":ref,"rows":int(rows)}),flush=True)
for name,fn in (("S1 Sales",sales),("S4 Entity modes",modes),("S3/S4 bulk",bulk),("S5 correlation",observe)): block(name,fn)
print(json.dumps({"status":"COMPONENT_EVIDENCE","failed":failures,"remaining":["independent operator sign-off","full completion evidence in separate bounded worker runs"],"utc":datetime.now(timezone.utc).isoformat()}),flush=True)
if failures: raise SystemExit(2)
