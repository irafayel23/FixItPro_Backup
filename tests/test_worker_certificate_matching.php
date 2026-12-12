<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
ini_set('session.save_path', sys_get_temp_dir());
require_once __DIR__.'/../includes/classes/WorkerSpecificServiceManagement.php';

$electrical = ['category_id'=>2, 'qualification_class'=>'technical_competency',
    'service_code'=>'catalog_2026_electrical_repair'];
$cleaning = ['category_id'=>3, 'qualification_class'=>'practical_experience',
    'service_code'=>'catalog_2026_general_cleaning'];
$tesda = ['category_id'=>2,'credential_type'=>'tesda_nc2',
    'cert_name'=>'Electrical Installation and Maintenance NC II','issuing_body'=>'TESDA'];
$cases = [
    [$electrical,$tesda,true],
    [$electrical,['cert_name'=>'Plumbing NC II']+$tesda,false],
    [$electrical,['issuing_body'=>null]+$tesda,false],
    [$electrical,['credential_type'=>'other_unclassified']+$tesda,false],
    [$cleaning,$tesda,false],
    [$cleaning,['category_id'=>3,'credential_type'=>'other_unclassified'],true],
];
foreach ($cases as $index=>[$service,$credential,$expected]) {
    if (WorkerSpecificServiceManagement::canAttachCredential($service,$credential)!==$expected) {
        throw new RuntimeException('Unexpected certificate match at case '.$index);
    }
}
echo "PASS: worker certificate title, issuer, category and credential type checks.\n";
