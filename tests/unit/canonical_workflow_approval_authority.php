<?php
declare(strict_types=1);
use App\Infrastructure\Automation\FederationPlanApprovalAuthority;
use Kernel\Action\Action;
use Kernel\Approval\Approval;
use Kernel\Approval\ApprovalStatus;

$root=dirname(__DIR__,2);
spl_autoload_register(static function(string $name) use($root):void {
    foreach(['Kernel\\'=>'/app/Kernel/','Domains\\'=>'/app/Domains/','App\\'=>'/symfony/src/'] as $prefix=>$dir){
        if(str_starts_with($name,$prefix)){
            $file=$root.$dir.str_replace('\\','/',substr($name,strlen($prefix))).'.php';
            if(is_file($file)) require $file;
            return;
        }
    }
});
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE tn_users(id INTEGER PRIMARY KEY,status TEXT);
CREATE TABLE cos_organization_memberships(organization_id TEXT,user_id INTEGER,role TEXT,status TEXT);
INSERT INTO tn_users VALUES (1,'active'),(2,'active'),(3,'active'),(4,'inactive'),(5,'active');
INSERT INTO cos_organization_memberships VALUES ('stage',1,'admin','ACTIVE'),('stage',2,'manager','ACTIVE'),('foreign',3,'admin','ACTIVE'),('stage',4,'admin','ACTIVE'),('stage',5,'member','ACTIVE')");
$authority=new FederationPlanApprovalAuthority($db);
$a=new Action('action','stage','property.bulk.create','batch','batch',[],'USER','1','APPROVAL_REQUIRED','HIGH','wf:'.str_repeat('a',64),new DateTimeImmutable());
$approval=new Approval('approval','stage','action',ApprovalStatus::Pending,'ROLE','manager');
foreach(['1','3','4','5','invalid'] as $user) {
    try {$authority->assertCanDecide('stage',$user,$approval,$a);}
    catch(DomainException){continue;}
    throw new RuntimeException('Workflow approval accepted unauthorized actor '.$user);
}
$authority->assertCanDecide('stage','2',$approval,$a);
echo "PASS canonical Workflow independent approval gate\n";
