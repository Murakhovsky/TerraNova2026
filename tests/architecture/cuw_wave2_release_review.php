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
