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
sql(f"INSERT IGNORE INTO cos_organizations(id,name,status) VALUES ('{ORG}','431 isolated staging','ACTIVE'),('{FOREIGN}','431 foreign fixture','ACTIVE');")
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

a=Session(); csrf,_=a.login(admin,"/workspace/capabilities")
b=Session(); bt,_=b.login(buyer,"/account/access")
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
    else: failed=True; print("FAIL Sales scope "+scope,flush=True)
check(b.req("/sales/leads")[0] in (403,404),"S1 Sales buyer denied")

st,_,body=a.req("/api/v1/sales/leads?q="+p.quote("no-"+uid))
check(st==200 and not json.loads(body)["data"]["items"],"S1 Sales empty response")
foreign_id=sql(f"SELECT id FROM tn_leads WHERE organization_id='{FOREIGN}' AND full_name='{other}';")
check(a.req("/api/v1/sales/leads/"+foreign_id)[0]==404,"S1 Sales foreign direct denial")
# Only this application's exact error category, not raw request/session logs.
r=sp.run(D+["logs","--since","10m",php],stdout=sp.PIPE,stderr=sp.STDOUT,text=True,timeout=30)
for line in r.stdout.splitlines():
    if "sales.leads.read_failed" in line:
        print(line.split("sales.leads.read_failed",1)[1][:500],flush=True)

if failed: raise SystemExit(2)
