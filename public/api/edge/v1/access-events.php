<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')edge_api_response(['ok'=>false,'error'=>'method_not_allowed'],405);
$input=edge_api_input();$agent=edge_api_auth(Connection::pdo());
try{
    $connector=DesiredConnectorPolicy::canonical((string)($input['connector_code']??''));$events=$input['events']??[];
    if(!is_array($events))edge_api_response(['ok'=>false,'error'=>'invalid_events'],422);
    if($connector!=='unifi')edge_api_response(['ok'=>false,'error'=>'unsupported_connector'],422);
    edge_api_response((new UniFiAccessOperationalService(Connection::pdo()))->ingestEvents($agent,array_values($events)));
}catch(Throwable $e){ErrorReporter::report($e,['operation'=>'edge_access_events','agent_code'=>$agent['agent_code']??'']);edge_api_response(['ok'=>false,'error'=>'edge_access_events_failed','message'=>$e->getMessage()],422);}
