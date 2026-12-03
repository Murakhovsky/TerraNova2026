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
print(json.dumps({"status":"PARTIAL","remaining":["S1 Sales actual read/mobile","S3 independent approval and worker","S4 modes/browser","S5 correlation and operator witness"],"utc":datetime.now(timezone.utc).isoformat()}),flush=True)
