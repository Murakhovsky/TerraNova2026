<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root.'/bin/ci/cuw_wave2_release_review.php';
$sha = str_repeat('b', 40);
$url = 'https://example.test/review/1';
$pipeline = static fn (string $name): array =>
    ['name'=>$name,'source_sha'=>$sha,'conclusion'=>'success','evidence_url'=>$url];
$row = static fn (int $n): array => [
    'id'=>sprintf('AC-%02d',$n),'result'=>'PASS','source_sha'=>$sha,
    'tenant'=>'staging-cuw','environment'=>'staging',
    'independent_reviewer'=>'reviewer-2',
    'evidence_type'=>'NATIVE_READBACK','evidence_url'=>$url,
];
$packet = [
    'schema'=>'cos.cuw.wave2.operator_evidence.v1','candidate_sha'=>$sha,
    'pipelines'=>array_map($pipeline,CuwWave2ReleaseReview::PIPELINES),
    'operator_witness'=>[
        'source_sha'=>$sha,'environment'=>'staging','tenant'=>'staging-cuw',
        'operator'=>'operator-1','independent_reviewer'=>'reviewer-2',
        'rollback_exercised'=>true,'feature_flag_default_off'=>true,
        'worker_admission_observed'=>true,'evidence_url'=>$url,
    ],
    'acceptance'=>array_map($row,range(1,18)),
    'commercial_pilot'=>[
        'source_sha'=>$sha,'tenant'=>'staging-cuw',
        'result'=>'INDEPENDENT_READBACK_PASS','shopify_native_readback'=>true,
        'finance_spend_reconciled'=>true,'business_goal_evaluated'=>true,
        'unknown_external_outcome'=>false,'evidence_url'=>$url,
        'meta_in_scope'=>false,'meta_status'=>'EXCLUDED_BLOCKED',
        'meta_approved_test_write'=>false,
    ],
];
$assert = static function (bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException('UX-09 review evidence: '.$name);
};
$pass = CuwWave2ReleaseReview::assess($packet,$sha);
$assert($pass['status']==='EVIDENCE_PACKET_READY_FOR_MANUAL_REVIEW'
    && $pass['release_authorized']===false && $pass['external_writes_authorized']===false,
    'synthetic packet MUST NOT authorize release');
$assert(CuwWave2ReleaseReview::assess([],$sha)['status']==='BLOCKED', 'empty evidence');
$cases = [
    ['pipelines',0,'source_sha',str_repeat('c',40)],
    ['pipelines',2,'conclusion','failure'],
    ['operator_witness','independent_reviewer',null,'operator-1'],
    ['operator_witness','rollback_exercised',null,false],
    ['acceptance',7,'result','BLOCKED'],
    ['acceptance',10,'tenant','foreign'],
    ['acceptance',17,'evidence_url','http://insecure.example'],
    ['commercial_pilot','unknown_external_outcome',null,true],
    ['commercial_pilot','shopify_native_readback',null,false],
    ['commercial_pilot','meta_status',null,'LIVE'],
];
foreach ($cases as [$section,$a,$b,$value]) {
    $copy = $packet;
    if ($b === null) $copy[$section][$a]=$value;
    else $copy[$section][$a][$b]=$value;
    $assert(CuwWave2ReleaseReview::assess($copy,$sha)['status']==='BLOCKED',
        'bad evidence accepted: '.$section.'/'.$a.'/'.$b);
}
$copy=$packet;
$copy['commercial_pilot']['meta_in_scope']=true;
$assert(CuwWave2ReleaseReview::assess($copy,$sha)['status']==='BLOCKED', 'Meta missing approvals');
try {CuwWave2ReleaseReview::assess($packet,'bad');$assert(false,'short SHA');}
catch (InvalidArgumentException) {}
echo "UX-09 exact-SHA 18-case evidence review, independent witness, Meta gate and non-authorizing result PASS.\n";

// Gate 5 is a bounded UI review, not a replacement for the full 18-AC gate
// or the Domain P7/DAS-001 release authority. Use synthetic packets only.
$tree = str_repeat('d',40);
$checkout = str_repeat('e',40);
$at = '2026-12-03T07:00:00+00:00';
$makeScoped = static function (string $scope) use ($sha,$tree,$checkout,$url,$pipeline,$at): array {
    $write = $scope === CuwWave2ReleaseReview::PRODUCT_WRITE;
    $result = [
        'schema'=>'cos.cuw.wave2.scoped_operator_evidence.v1','scope'=>$scope,
        'candidate_sha'=>$sha,'candidate_tree_sha'=>$tree,
        'pipelines'=>array_map(static fn(string $name): array => $pipeline($name)+[
            'tested_checkout_sha'=>$checkout,'tested_tree_sha'=>$tree,'performed_at'=>$at,
        ], CuwWave2ReleaseReview::PIPELINES),
        'operator_witness'=>[
            'source_sha'=>$sha,'deployed_sha'=>$sha,'deployed_tree_sha'=>$tree,
            'environment'=>'staging','tenant'=>'staging-cuw','operator'=>'operator-1',
            'operator_role'=>'manager','independent_reviewer'=>'reviewer-2',
            'rollback_exercised'=>true,'feature_flag_default_off'=>true,
            'tenant_override_only'=>true,'evidence_url'=>$url,'performed_at'=>$at,
        ],
        'boundaries'=>[
            'shopify'=>'BLOCKED','meta'=>'BLOCKED','hermes_live'=>'BLOCKED',
            'external_writes'=>false,'external_worker_admission'=>false,
            'native_mutations'=>$write,'native_worker'=>$write?'OBSERVED_AUTHORIZED':'DISABLED',
            'evidence_url'=>$url,'performed_at'=>$at,
        ],
        'qa_matrix_review'=>[
            'source_sha'=>$sha,'scope'=>$scope,'tenant'=>'staging-cuw','independent_reviewer'=>'reviewer-2',
            'scope_route_count'=>10,'reviewed_route_count'=>10,'open_p0_p1_defects'=>0,
            'tabler_visual_reviewed'=>true,'minimum_page_scores'=>[
                'functionality'=>4,'ux'=>4,'visual'=>4,'responsive'=>4,'accessibility'=>4,'content'=>4,
            ],'evidence_url'=>$url,'performed_at'=>$at,
        ],
        'scenario_evidence'=>array_map(static fn(string $id): array => [
            'id'=>$id,'result'=>'PASS','source_sha'=>$sha,'environment'=>'staging','tenant'=>'staging-cuw',
            'independent_reviewer'=>'reviewer-2','evidence_type'=>'BROWSER_E2E','evidence_url'=>$url,'performed_at'=>$at,
        ],CuwWave2ReleaseReview::requiredScopedChecks($scope)),
    ];
    if ($write) $result['native_readback'] = [
        'source_sha'=>$sha,'tenant'=>'staging-cuw','independent_reviewer'=>'reviewer-2',
        'capability_id'=>'product_management.governed.stock.receive','authority_receipt_id'=>'fixture-receipt',
        'native_record_id'=>'fixture-product','replay_no_duplicate'=>true,'evidence_url'=>$url,'performed_at'=>$at,
    ];
    return $result;
};
$read = CuwWave2ReleaseReview::PRODUCT_READ;
$write = CuwWave2ReleaseReview::PRODUCT_WRITE;
foreach ([$read,$write] as $scope) {
    $scoped = $makeScoped($scope);
    $result = CuwWave2ReleaseReview::assessScoped($scoped,$sha,$scope);
    $assert($result['status']==='SCOPED_EVIDENCE_READY_FOR_MANUAL_REVIEW'
        && $result['scope']===$scope && $result['release_authorized']===false
        && $result['external_writes_authorized']===false && $result['full_ux09_acceptance']==='NOT_ASSESSED'
        && $result['domain_release_readiness']==='NOT_ASSESSED','scoped packet must not authorize or promote');
    $assert(CuwWave2ReleaseReview::assess($scoped,$sha)['status']==='BLOCKED','scoped packet is not full acceptance');
    $assert(CuwWave2ReleaseReview::assessScoped([],$sha,$scope)['status']==='BLOCKED','missing scope evidence');
    $assert(CuwWave2ReleaseReview::assessScoped($packet,$sha,$scope)['status']==='BLOCKED','legacy packet is not scoped acceptance');
    $scoped['boundaries']['shopify']='READ_ONLY';
    $assert(CuwWave2ReleaseReview::assessScoped($scoped,$sha,$scope)['status']==='SCOPED_EVIDENCE_READY_FOR_MANUAL_REVIEW',
        'read-only Shopify optional, no R6 requirement');
    $mutations = [
        static function(array &$p):void {$p['candidate_tree_sha']=str_repeat('f',40);},
        static function(array &$p):void {$p['pipelines'][1]['tested_tree_sha']=str_repeat('f',40);},
        static function(array &$p):void {$p['pipelines'][1]['conclusion']='cancelled';},
        static function(array &$p):void {$p['pipelines'][]=$p['pipelines'][0];},
        static function(array &$p):void {$p['operator_witness']['deployed_sha']=str_repeat('a',40);},
        static function(array &$p):void {$p['operator_witness']['tenant']='default';},
        static function(array &$p):void {$p['operator_witness']['independent_reviewer']=' OPERATOR-1 ';},
        static function(array &$p):void {$p['operator_witness']['tenant_override_only']=false;},
        static function(array &$p):void {$p['operator_witness']['rollback_exercised']=false;},
        static function(array &$p):void {$p['boundaries']['external_writes']=true;},
        static function(array &$p):void {$p['boundaries']['external_worker_admission']=true;},
        static function(array &$p):void {$p['boundaries']['meta']='LIVE';},
        static function(array &$p):void {$p['boundaries']['hermes_live']='LIVE';},
        static function(array &$p):void {$p['boundaries']['shopify']='LIVE';},
        static function(array &$p):void {$p['commercial_pilot']=['meta_in_scope'=>true];},
        static function(array &$p):void {$p['qa_matrix_review']['reviewed_route_count']=9;},
        static function(array &$p):void {$p['qa_matrix_review']['open_p0_p1_defects']=1;},
        static function(array &$p):void {$p['qa_matrix_review']['minimum_page_scores']['visual']=3;},
        static function(array &$p):void {$p['qa_matrix_review']['tabler_visual_reviewed']=false;},
        static function(array &$p):void {$p['scenario_evidence'][0]['result']='NOT_TESTED';},
        static function(array &$p):void {$p['scenario_evidence'][0]['tenant']='foreign';},
        static function(array &$p):void {$p['scenario_evidence'][0]['evidence_url']='http://insecure.example';},
        static function(array &$p):void {$p['scenario_evidence'][0]['performed_at']='2026-02-31T07:00:00+00:00';},
        static function(array &$p):void {unset($p['operator_witness']['performed_at']);},
        static function(array &$p):void {$p['scenario_evidence'][]=$p['scenario_evidence'][0];},
        static function(array &$p):void {array_pop($p['scenario_evidence']);},
        static function(array &$p):void {$p['scenario_evidence']='malformed';},
        static function(array &$p):void {$p['boundaries']['native_mutations']=!$p['boundaries']['native_mutations'];},
    ];
    foreach ($mutations as $index=>$mutate) {
        $bad=$scoped;$mutate($bad);
        $assert(CuwWave2ReleaseReview::assessScoped($bad,$sha,$scope)['status']==='BLOCKED',"scoped bad evidence $scope/$index");
    }
}
$assert(CuwWave2ReleaseReview::assessScoped($makeScoped($read),$sha,$write)['status']==='BLOCKED','read must not imply write');
$assert(CuwWave2ReleaseReview::assessScoped($makeScoped($write),$sha,$read)['status']==='BLOCKED','write packet must not qualify read scope');
$bad=$makeScoped($write);unset($bad['native_readback']);
$assert(CuwWave2ReleaseReview::assessScoped($bad,$sha,$write)['status']==='BLOCKED','missing native receipt');
$bad=$makeScoped($write);$bad['native_readback']['replay_no_duplicate']=false;
$assert(CuwWave2ReleaseReview::assessScoped($bad,$sha,$write)['status']==='BLOCKED','duplicate native effect');
foreach (['product_management.product.get','product_management.not_a_command','product_management.shopify.draft.writeback','sales.order.create'] as $id) {
    $bad=$makeScoped($write);$bad['native_readback']['capability_id']=$id;
    $assert(CuwWave2ReleaseReview::assessScoped($bad,$sha,$write)['status']==='BLOCKED','invalid or provider receipt: '.$id);
}
$bad=$makeScoped($read);$bad['native_readback']=$makeScoped($write)['native_readback'];
$assert(CuwWave2ReleaseReview::assessScoped($bad,$sha,$read)['status']==='BLOCKED','unexpected write receipt in read-only packet');
try {CuwWave2ReleaseReview::assessScoped([],$sha,'GA');$assert(false,'unknown review scope');}
catch (InvalidArgumentException) {}
echo "UX-09 scoped Product read/write evidence, exact tree, human quality, and fail-closed rollout boundary PASS.\n";
