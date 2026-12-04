<?php
declare(strict_types=1);

namespace App\Application\Identity\Service;

use DateTimeImmutable;
use DomainException;
use Infrastructure\Platform\Persistence\Pdo\PdoConnection;
use Kernel\Audit\AuditEntry;
use Kernel\Audit\Contract\AuditRepositoryInterface;
use Kernel\Module\Contract\ModuleLifecycleRepositoryInterface;
use Kernel\Module\Contract\ModuleStateRepositoryInterface;
use Kernel\Module\ModuleCatalog;
use Kernel\Module\ModuleInstallation;
use Kernel\Tenant\Model\TenantContext;
use Kernel\Tenant\Model\TenantPermissions;
use PDO;
use Throwable;

/** Company metadata and invitations over the existing organization/membership authority. */
final readonly class CompanyWorkspaceService
{
    public const INVITABLE_ROLES = ['manager', 'buyer', 'seller', 'investor', 'realtor', 'developer', 'partner'];

    public function __construct(
        private PdoConnection $database,
        private AuditRepositoryInterface $audit,
        private ModuleCatalog $catalog,
        private ModuleStateRepositoryInterface $states,
        private ModuleLifecycleRepositoryInterface $installations,
    ) {}

    /** @return list<array<string,mixed>> */
    public function memberships(int $userId): array
    {
        return $this->database->fetchAll(
            "SELECT o.id, o.name, o.timezone, m.role, c.owner_user_id
             FROM cos_organization_memberships m
             JOIN cos_organizations o ON o.id=m.organization_id AND o.status='ACTIVE'
             JOIN tn_users u ON u.id=m.user_id AND u.status='active'
             LEFT JOIN cos_company_ownership c ON c.organization_id=o.id
             WHERE m.user_id=:user AND m.status='ACTIVE' ORDER BY o.name,o.id",
            ['user'=>$userId],
        );
    }

    public function selectable(int $userId, string $org): bool
    {
        foreach ($this->memberships($userId) as $membership) {
            if ($membership['id'] === $org) return true;
        }
        return false;
    }

    public function company(string $org): ?array
    {
        return $this->database->fetchOne(
            "SELECT o.id,o.name,o.timezone,c.owner_user_id FROM cos_organizations o
             LEFT JOIN cos_company_ownership c ON c.organization_id=o.id
             WHERE o.id=:org AND o.status='ACTIVE'",
            ['org'=>$org],
        );
    }

    public function create(TenantContext $actor, string $name, string $timezone, string $key): string
    {
        [$name,$timezone]=$this->validateCompany($name,$timezone);
        if (!preg_match('/^[a-f0-9]{32}$/D',$key)) throw new DomainException('Invalid company request. Reload and try again.');
        $user=$this->actorId($actor);

        return $this->transaction(function () use ($user,$name,$timezone,$key): string {
            // Serialize duplicate company submissions by the same account.
            $active=$this->database->fetchOne("SELECT id FROM tn_users WHERE id=:user AND status='active' FOR UPDATE",['user'=>$user]);
            if ($active===null) throw new DomainException('Account is inactive.');
            $existing=$this->database->fetchOne(
                'SELECT organization_id FROM cos_company_ownership WHERE owner_user_id=:user AND creation_key=:key',
                ['user'=>$user,'key'=>$key],
            );
            if ($existing!==null) return (string)$existing['organization_id'];
            $org='company-'.bin2hex(random_bytes(12));
            $this->execute("INSERT INTO cos_organizations (id,name,status,timezone) VALUES (:org,:name,'ACTIVE',:timezone)",[
                'org'=>$org,'name'=>$name,'timezone'=>$timezone,
            ]);
            $this->execute('INSERT INTO cos_company_ownership (organization_id,owner_user_id,creation_key) VALUES (:org,:user,:key)',[
                'org'=>$org,'user'=>$user,'key'=>$key,
            ]);
            $this->execute("INSERT INTO cos_organization_memberships (organization_id,user_id,role,status) VALUES (:org,:user,'admin','ACTIVE')",[
                'org'=>$org,'user'=>$user,
            ]);
            // Legacy tenants inherit deployed defaults, but a new company must explicitly
            // select and provision its modules. Use the canonical module repositories.
            foreach ($this->catalog->all() as $module) {
                $this->states->setEnabled($org,$module->id,false);
                $this->installations->record($org,$module,ModuleInstallation::UNINSTALLED);
            }
            $this->record($org,$user,'company.created','organization',$org,['name'=>$name,'timezone'=>$timezone]);
            return $org;
        });
    }

    public function configure(TenantContext $actor, string $name, string $timezone): void
    {
        [$name,$timezone]=$this->validateCompany($name,$timezone);
        $this->transaction(function () use ($actor,$name,$timezone): void {
            $org=$this->adminLock($actor);
            $this->execute('UPDATE cos_organizations SET name=:name,timezone=:timezone WHERE id=:org',[
                'name'=>$name,'timezone'=>$timezone,'org'=>$org,
            ]);
            $this->record($org,$this->actorId($actor),'company.updated','organization',$org,['name'=>$name,'timezone'=>$timezone]);
        });
    }

    public function team(TenantContext $actor): array
    {
        if (!$actor->allows(TenantPermissions::ADMIN)) return [];
        return $this->database->fetchAll(
            'SELECT m.user_id,u.full_name,u.email,m.role,m.status,u.status AS account_status,u.organization_id AS home_org
             FROM cos_organization_memberships m JOIN tn_users u ON u.id=m.user_id
             WHERE m.organization_id=:org ORDER BY u.full_name,m.user_id',
            ['org'=>$actor->organizationId()->value()],
        );
    }

    public function invitations(TenantContext $actor): array
    {
        if (!$actor->allows(TenantPermissions::ADMIN)) return [];
        return $this->database->fetchAll(
            "SELECT id,email,role,status,expires_at,
             CASE WHEN status='PENDING' AND expires_at<=UTC_TIMESTAMP(6) THEN 'EXPIRED' ELSE status END AS effective_status
             FROM cos_company_invitations WHERE organization_id=:org ORDER BY created_at DESC LIMIT 100",
            ['org'=>$actor->organizationId()->value()],
        );
    }

    /** Returns the secret once; it must never be stored in audit or URLs. */
    public function invite(TenantContext $actor, string $email, string $role): string
    {
        $email=mb_strtolower(trim($email));
        $this->validateRole($role);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)||mb_strlen($email)>160) throw new DomainException('Enter a valid email.');
        return $this->transaction(function () use ($actor,$email,$role): string {
            $org=$this->adminLock($actor);
            $existing=$this->database->fetchOne(
                "SELECT m.user_id FROM cos_organization_memberships m JOIN tn_users u ON u.id=m.user_id
                 WHERE m.organization_id=:org AND u.email=:email AND m.status='ACTIVE'",
                ['org'=>$org,'email'=>$email],
            );
            if ($existing!==null) throw new DomainException('This account is already a member.');
            $pending=$this->database->fetchOne(
                "SELECT id FROM cos_company_invitations WHERE organization_id=:org AND email=:email
                 AND status='PENDING' AND expires_at>UTC_TIMESTAMP(6) FOR UPDATE",
                ['org'=>$org,'email'=>$email],
            );
            if ($pending!==null) throw new DomainException('An active invitation already exists. Revoke it before issuing a new one.');
            $secret=bin2hex(random_bytes(32));
            $id=bin2hex(random_bytes(16));
            $this->execute(
                "INSERT INTO cos_company_invitations (id,organization_id,email,role,token_digest,invited_by,status,expires_at)
                 VALUES (:id,:org,:email,:role,:digest,:actor,'PENDING',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 7 DAY))
                 ON DUPLICATE KEY UPDATE id=VALUES(id),role=VALUES(role),token_digest=VALUES(token_digest),
                 invited_by=VALUES(invited_by),status='PENDING',expires_at=VALUES(expires_at),accepted_by=NULL",
                ['id'=>$id,'org'=>$org,'email'=>$email,'role'=>$role,'digest'=>hash('sha256',$secret),'actor'=>$this->actorId($actor)],
            );
            $this->record($org,$this->actorId($actor),'company.invitation.created','invitation',$id,['role'=>$role]);
            return $secret;
        });
    }

    public function accept(TenantContext $actor, string $secret): string
    {
        $secret=trim($secret);
        if (!preg_match('/^[a-f0-9]{64}$/D',$secret)) throw new DomainException('Invalid, expired or already used invitation.');
        $user=$this->actorId($actor);
        return $this->transaction(function () use ($user,$secret): string {
            $digest=hash('sha256',$secret);
            $candidate=$this->database->fetchOne(
                'SELECT organization_id FROM cos_company_invitations WHERE token_digest=:digest',
                ['digest'=>$digest],
            );
            if ($candidate===null) throw new DomainException('Invalid, expired or already used invitation.');
            $org=(string)$candidate['organization_id'];
            // All invitation and membership writes take the same tenant lock.
            $this->lockCompany($org);
            $row=$this->database->fetchOne(
                "SELECT i.id,i.email,i.role FROM cos_company_invitations i
                 WHERE i.organization_id=:org AND i.token_digest=:digest AND i.status='PENDING'
                 AND i.expires_at>UTC_TIMESTAMP(6) FOR UPDATE",
                ['org'=>$org,'digest'=>$digest],
            );
            $account=$this->database->fetchOne("SELECT email FROM tn_users WHERE id=:user AND status='active'",['user'=>$user]);
            if ($row===null||$account===null||!hash_equals(mb_strtolower((string)$row['email']),mb_strtolower((string)$account['email']))) {
                throw new DomainException('Invalid, expired or already used invitation.');
            }
            $this->validateRole((string)$row['role']);
            $membership=$this->database->fetchOne(
                'SELECT role,status FROM cos_organization_memberships WHERE organization_id=:org AND user_id=:user FOR UPDATE',
                ['org'=>$org,'user'=>$user],
            );
            if ($membership!==null && ($membership['status']==='ACTIVE'||$membership['role']==='admin'||$membership['status']==='SUSPENDED')) {
                throw new DomainException('Membership already exists; ask the company administrator.');
            }
            $this->execute(
                "INSERT INTO cos_organization_memberships (organization_id,user_id,role,status) VALUES (:org,:user,:role,'ACTIVE')
                 ON DUPLICATE KEY UPDATE role=VALUES(role),status='ACTIVE'",
                ['org'=>$org,'user'=>$user,'role'=>$row['role']],
            );
            $this->execute("UPDATE cos_company_invitations SET status='ACCEPTED',accepted_by=:user WHERE id=:id AND organization_id=:org",[
                'user'=>$user,'id'=>$row['id'],'org'=>$org,
            ]);
            $this->record($org,$user,'company.invitation.accepted','membership',(string)$user,['role'=>$row['role']]);
            return $org;
        });
    }

    public function revokeInvitation(TenantContext $actor, string $id): void
    {
        $this->transaction(function () use ($actor,$id): void {
            $org=$this->adminLock($actor);
            $updated=$this->execute("UPDATE cos_company_invitations SET status='REVOKED' WHERE organization_id=:org AND id=:id AND status='PENDING'",['org'=>$org,'id'=>$id]);
            if ($updated!==1) throw new DomainException('Pending invitation not found.');
            $this->record($org,$this->actorId($actor),'company.invitation.revoked','invitation',$id,[]);
        });
    }

    public function changeMember(TenantContext $actor, int $target, string $role, string $status): void
    {
        $this->validateRole($role);
        if (!in_array($status,['ACTIVE','SUSPENDED','REVOKED'],true)) throw new DomainException('Invalid membership status.');
        $this->transaction(function () use ($actor,$target,$role,$status): void {
            $org=$this->adminLock($actor);
            $user=$this->actorId($actor);
            $company=$this->company($org);
            if ($target<1||$target===$user||$target===(int)($company['owner_user_id']??0)) {
                throw new DomainException('You cannot change your own or the owner’s access.');
            }
            $member=$this->database->fetchOne(
                'SELECT m.role,m.status,u.organization_id AS home_org,u.status AS account_status
                 FROM cos_organization_memberships m JOIN tn_users u ON u.id=m.user_id
                 WHERE m.organization_id=:org AND m.user_id=:target FOR UPDATE',
                ['org'=>$org,'target'=>$target],
            );
            if ($member===null||$member['role']==='admin'||$member['status']==='INVITED') throw new DomainException('Membership cannot be changed here.');
            // Legacy home-account administration owns global user status. Do not overwrite it.
            if ($member['home_org']===$org) throw new DomainException('Manage this legacy home account in User Administration.');
            if ($status==='ACTIVE'&&$member['account_status']!=='active') throw new DomainException('The user account is inactive.');
            $this->execute('UPDATE cos_organization_memberships SET role=:role,status=:status WHERE organization_id=:org AND user_id=:target',[
                'role'=>$role,'status'=>$status,'org'=>$org,'target'=>$target,
            ]);
            $this->record($org,$user,'company.membership.changed','membership',(string)$target,[
                'before'=>['role'=>$member['role'],'status'=>$member['status']],
                'after'=>['role'=>$role,'status'=>$status],
            ]);
        });
    }

    private function adminLock(TenantContext $actor): string
    {
        if (!$actor->allows(TenantPermissions::ADMIN)) throw new DomainException('Company administrator required.');
        $org=$actor->organizationId()->value();
        $this->lockCompany($org);
        $authority=$this->database->fetchOne(
            "SELECT m.user_id FROM cos_organization_memberships m JOIN tn_users u ON u.id=m.user_id
             WHERE m.organization_id=:org AND m.user_id=:user AND m.status='ACTIVE' AND m.role='admin' AND u.status='active' FOR UPDATE",
            ['org'=>$org,'user'=>$this->actorId($actor)],
        );
        if ($authority===null) throw new DomainException('Company administrator required.');
        return $org;
    }

    private function lockCompany(string $org): void
    {
        if ($this->database->fetchOne("SELECT id FROM cos_organizations WHERE id=:org AND status='ACTIVE' FOR UPDATE",['org'=>$org])===null) {
            throw new DomainException('Company is unavailable.');
        }
    }

    private function actorId(TenantContext $actor): int
    {
        $id=$actor->userId()->value();
        if (!ctype_digit($id)||(int)$id<1||!$actor->allows(TenantPermissions::ACCESS)) throw new DomainException('Authenticated account required.');
        return (int)$id;
    }

    private function validateRole(string $role): void
    {
        if (!in_array($role,self::INVITABLE_ROLES,true)) throw new DomainException('Unsupported company role.');
    }

    private function validateCompany(string $name,string $timezone): array
    {
        $name=trim($name);
        if ($name===''||mb_strlen($name)>180||preg_match('/[\x00-\x1f\x7f]/',$name)) throw new DomainException('Enter a company name (1–180 characters).');
        if (!in_array($timezone,\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC),true)) throw new DomainException('Select a valid time zone.');
        return [$name,$timezone];
    }

    private function execute(string $sql,array $params): int
    {
        $statement=$this->database->connection()->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }

    private function transaction(callable $operation): mixed
    {
        $pdo=$this->database->connection();
        $pdo->beginTransaction();
        try {
            $result=$operation();
            $pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    private function record(string $org,int $actor,string $action,string $type,string $id,array $data): void
    {
        $this->audit->append(new AuditEntry(
            bin2hex(random_bytes(16)),$org,'IDENTITY','USER',(string)$actor,$type,$id,null,
            ['action'=>$action,'changes'=>$data,'result'=>['status'=>'SUCCESS']],
            bin2hex(random_bytes(16)),new DateTimeImmutable(),
        ));
    }
}
