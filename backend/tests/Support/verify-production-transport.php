<?php
// Run with isolated production settings and TRUSTED_PROXY_IPS=192.0.2.8.
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
foreach ([
 ['http://api.example.test/api/v1/auth/login','203.0.113.6',403],
 ['http://api.example.test/api/v1/auth/login','192.0.2.8',422],
 ['https://api.example.test/api/v1/auth/login','203.0.113.6',403],
 ['http://api.example.test/reset-password','203.0.113.6',403],
 ['https://api.example.test/reset-password','203.0.113.6',403],
 ['https://api.example.test/reset-password','192.0.2.8',200],
 ['http://api.example.test/','203.0.113.6',403],
 ['http://api.example.test/','192.0.2.8',200],
] as [$url,$ip,$expected]) {
    $request=Illuminate\Http\Request::create($url,str_contains($url,'login')?'POST':'GET',[],[],[],['REMOTE_ADDR'=>$ip,'HTTP_X_FORWARDED_PROTO'=>'https','HTTP_ACCEPT'=>'application/json']);
    $response=$kernel->handle($request);
    echo $url.' '.$ip.' '.$response->getStatusCode().PHP_EOL;
    if ($response->getStatusCode()!==$expected) exit(1);
    $kernel->terminate($request,$response);
}
echo route('evidences.download',['evidence_id'=>1]).PHP_EOL;
