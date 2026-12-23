<?php
declare(strict_types=1);
require __DIR__.'/../cloudways/public_html/cv-analysis.php';
function checkCv(bool $value,string $name):void{if(!$value)throw new RuntimeException($name);echo "PASS $name\n";}
$r=['matchPercentage'=>65,'strengths'=>['Relevant skill'],'weaknesses'=>['Missing skill'],'recommendation'=>'Advisory','summary'=>'Synthetic example','atsCompatible'=>true,'atsIssues'=>[]];
$response=static fn(array $value)=>['status'=>'completed','output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($value)]]]]];
checkCv(alwdaifCvValidateResult($response($r))===$r,'valid structured analysis');
checkCv(alwdaifCvValidateResult($response(array_replace($r,['matchPercentage'=>101])))===null,'reject score outside range');
checkCv(alwdaifCvValidateResult($response(array_replace($r,['strengths'=>'invalid'])))===null,'reject invalid list');
checkCv(alwdaifCvValidateResult(['status'=>'incomplete','output'=>[]])===null,'reject incomplete provider response');
checkCv(alwdaifCvValidateResult(['status'=>'completed','output'=>[['type'=>'message','content'=>[['type'=>'refusal']]]]])===null,'reject provider refusal');
checkCv(alwdaifCvUsage(['cv_analysis_used'=>3,'cv_analysis_paid_credits'=>8,'cv_analysis_paid_credits_expires_at'=>10],11,false)['paidCredits']===0,'expired credits are not usable');
checkCv(!alwdaifCvAvailable([]),'provider disabled without explicit configuration');
