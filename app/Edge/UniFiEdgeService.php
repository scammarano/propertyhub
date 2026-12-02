<?php
declare(strict_types=1);

/**
 * Driver local UniFi (Access + Protect) del Property Edge Agent.
 *
 * - Guarda la configuración LAN cifrada en bh_connector_instances (conector `unifi`).
 * - Ejecuta los comandos `unifi.*` que el Property Node deja en cola.
 * - Lee la bitácora de aperturas de Access y la reenvía al Node (sin puertos entrantes).
 * - Importa las cámaras de Protect (incluidos los lectores con cámara) al pipeline de
 *   video Edge existente, para que el Node las vea como cualquier otra cámara.
 *
 * Property Hub sigue siendo el modelo de negocio; UniFi es el ejecutor físico.
 */
final class UniFiEdgeService
{
    public const CODE='unifi';
    public const PROTECT_SCHEME='unifi-protect://';
    private const ACTOR_ID='property-hub';
    private const ACTOR_NAME='Property Hub';

    public function __construct(private PDO $pdo){}

    private function assertEdge(): void{if(!InstallationMode::isEdge())throw new RuntimeException('El driver UniFi local corresponde al Property Edge Agent.');}

    private function installationId(): int
    {
        $uuid=trim((string)config('deployment.installation_uuid'));
        if($uuid!==''){$q=$this->pdo->prepare('SELECT id FROM bh_installations WHERE public_uuid=? LIMIT 1');$q->execute([$uuid]);$id=(int)$q->fetchColumn();if($id>0)return $id;}
        $ids=array_map('intval',$this->pdo->query('SELECT id FROM bh_installations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)?:[]);
        if(count($ids)===1&&$ids[0]>0)return $ids[0];
        throw new RuntimeException('No se encontró una instalación Edge local inequívoca.');
    }

    private function definitionId(): int
    {
        $q=$this->pdo->prepare('SELECT id FROM bh_connector_definitions WHERE code=? LIMIT 1');$q->execute([self::CODE]);$id=(int)$q->fetchColumn();
        if($id>0)return $id;
        (new CatalogSeeder($this->pdo,base_path()))->seedConnectorDefinitions();
        $q->execute([self::CODE]);$id=(int)$q->fetchColumn();if($id<1)throw new RuntimeException('El conector UniFi no está en el catálogo local.');return $id;
    }

    /** @return array<string,mixed> */
    public function config(): array
    {
        $this->assertEdge();$q=$this->pdo->prepare('SELECT * FROM bh_connector_instances WHERE installation_id=? AND connector_definition_id=? ORDER BY id LIMIT 1');$q->execute([$this->installationId(),$this->definitionId()]);$row=$q->fetch();
        if(!is_array($row))return ['configured'=>false,'status'=>'disabled','access_url'=>'','protect_url'=>'','verify_tls'=>false,'access_enabled'=>true,'protect_enabled'=>false,'has_access_token'=>false,'has_protect_key'=>false,'capabilities'=>[]];
        $secret=EdgeSecretStore::decrypt((string)($row['configuration_encrypted']??''));$caps=json_decode((string)($row['capabilities_json']??''),true);
        return $row+[
            'configured'=>trim((string)($secret['access_token']??''))!==''||trim((string)($secret['protect_api_key']??''))!=='',
            'access_url'=>(string)($row['endpoint_url']??''),'protect_url'=>(string)($secret['protect_url']??''),'verify_tls'=>!empty($secret['verify_tls']),
            'access_enabled'=>!array_key_exists('access_enabled',$secret)||!empty($secret['access_enabled']),'protect_enabled'=>!empty($secret['protect_enabled']),
            'has_access_token'=>trim((string)($secret['access_token']??''))!=='','has_protect_key'=>trim((string)($secret['protect_api_key']??''))!=='',
            'access_token_masked'=>self::mask((string)($secret['access_token']??'')),'protect_key_masked'=>self::mask((string)($secret['protect_api_key']??'')),
            'capabilities'=>is_array($caps)?$caps:[],
        ];
    }

    private static function mask(string $v): string{$v=trim($v);return $v===''?'':'••••••••'.substr($v,-4);}

    private function secret(array $cfg): array{return EdgeSecretStore::decrypt((string)($cfg['configuration_encrypted']??''));}

    public function save(array $data): void
    {
        $this->assertEdge();LocalIntegrationProvisioning::assertEdgeEnabled(self::CODE);
        $iid=$this->installationId();$def=$this->definitionId();$cfg=$this->config();$old=$this->secret($cfg);
        $accessUrl=trim((string)($data['access_url']??''));$protectUrl=trim((string)($data['protect_url']??''));
        $accessUrl=$accessUrl!==''?UniFiAccessClient::normalizeBaseUrl($accessUrl):'';
        $protectUrl=$protectUrl!==''?UniFiProtectClient::normalizeBaseUrl($protectUrl):'';
        if($protectUrl===''&&$accessUrl!==''){$h=parse_url($accessUrl,PHP_URL_HOST);if(is_string($h)&&$h!=='')$protectUrl=UniFiProtectClient::normalizeBaseUrl('https://'.$h);}
        $token=trim((string)($data['access_token']??''));if($token==='')$token=trim((string)($old['access_token']??''));
        $key=trim((string)($data['protect_api_key']??''));if($key==='')$key=trim((string)($old['protect_api_key']??''));
        $accessEnabled=!empty($data['access_enabled']);$protectEnabled=!empty($data['protect_enabled']);
        if($accessEnabled&&($accessUrl===''||$token===''))throw new InvalidArgumentException('Para UniFi Access indique la URL de la consola y el API Token.');
        if($protectEnabled&&($protectUrl===''||$key===''))throw new InvalidArgumentException('Para UniFi Protect indique la URL y la API Key.');
        $enc=EdgeSecretStore::encrypt(['access_token'=>$token,'protect_api_key'=>$key,'protect_url'=>$protectUrl,'verify_tls'=>!empty($data['verify_tls']),'access_enabled'=>$accessEnabled,'protect_enabled'=>$protectEnabled]);
        if(!empty($cfg['id'])){
            $this->pdo->prepare("UPDATE bh_connector_instances SET name='UniFi Console',target_type='platform_server',platform_product='UniFi Access / Protect',endpoint_url=NULLIF(?,''),configuration_encrypted=?,authentication_mode='api_token',api_family='UniFi Access API · Protect Integration API',integration_mode='local_rest',status='configured',last_error=NULL WHERE id=?")->execute([$accessUrl,$enc,(int)$cfg['id']]);
        }else{
            $this->pdo->prepare("INSERT INTO bh_connector_instances (installation_id,connector_definition_id,name,target_type,manages_downstream_assets,direct_device_policy,platform_product,integration_mode,api_family,authentication_mode,endpoint_url,configuration_encrypted,status) VALUES (?,?,'UniFi Console','platform_server',1,'forbidden','UniFi Access / Protect','local_rest','UniFi Access API · Protect Integration API','api_token',NULLIF(?,''),?,'configured')")->execute([$iid,$def,$accessUrl,$enc]);
        }
    }

    public function accessClient(?array $cfg=null): UniFiAccessClient
    {
        $cfg??=$this->config();$s=$this->secret($cfg);
        if(empty($cfg['id'])||empty($cfg['access_enabled']))throw new RuntimeException('UniFi Access no está configurado en este Edge.');
        return new UniFiAccessClient((string)$cfg['access_url'],(string)($s['access_token']??''),!empty($s['verify_tls']));
    }

    public function protectClient(?array $cfg=null): UniFiProtectClient
    {
        $cfg??=$this->config();$s=$this->secret($cfg);
        if(empty($cfg['id'])||empty($cfg['protect_enabled']))throw new RuntimeException('UniFi Protect no está habilitado en este Edge.');
        return new UniFiProtectClient((string)($s['protect_url']??''),(string)($s['protect_api_key']??''),!empty($s['verify_tls']));
    }

    private function updateCapabilities(array $cfg,array $patch,?string $status=null,?string $error=null,?int $deviceCount=null): void
    {
        if(empty($cfg['id']))return;$caps=(array)($cfg['capabilities']??[]);$caps=array_replace($caps,$patch);
        $this->pdo->prepare('UPDATE bh_connector_instances SET capabilities_json=?,status=COALESCE(?,status),last_error=?,last_health_at=CASE WHEN ? IS NULL THEN NOW() ELSE last_health_at END,device_count=COALESCE(?,device_count) WHERE id=?')
            ->execute([json_encode($caps,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),$status,$error,$error,$deviceCount,(int)$cfg['id']]);
    }

    public function test(): array
    {
        $this->assertEdge();LocalIntegrationProvisioning::assertEdgeEnabled(self::CODE);$cfg=$this->config();if(empty($cfg['id']))throw new RuntimeException('Configure primero la consola UniFi.');
        $out=['ok'=>true,'access'=>null,'protect'=>null];$errors=[];
        if(!empty($cfg['access_enabled'])){
            try{$c=$this->accessClient($cfg);$started=microtime(true);$doors=$c->doors();$devices=$c->devices();$roles=['hub'=>0,'reader'=>0,'other'=>0];foreach($devices as $d)$roles[UniFiAccessClient::deviceRole($d)]++;
                $out['access']=['ok'=>true,'latency_ms'=>(int)round((microtime(true)-$started)*1000),'doors'=>count($doors),'devices'=>count($devices),'hubs'=>$roles['hub'],'readers'=>$roles['reader'],'door_sample'=>array_slice(array_map(static fn($d)=>['id'=>$d['id']??'','name'=>$d['full_name']??$d['name']??''],$doors),0,30)];}
            catch(Throwable $e){$out['access']=['ok'=>false,'message'=>$e->getMessage()];$errors[]='Access: '.$e->getMessage();}
        }
        if(!empty($cfg['protect_enabled'])){
            try{$p=$this->protectClient($cfg);$cams=$p->cameras();$readers=count(array_filter($cams,[UniFiProtectClient::class,'isAccessReader']));$meta=[];try{$meta=$p->metaInfo();}catch(Throwable $ignore){}
                $out['protect']=['ok'=>true,'cameras'=>count($cams),'access_reader_cameras'=>$readers,'version'=>(string)($meta['applicationVersion']??''),'camera_sample'=>array_slice(array_map(static fn($c)=>['id'=>$c['id']??'','name'=>$c['name']??'','state'=>$c['state']??''],$cams),0,30)];}
            catch(Throwable $e){$out['protect']=['ok'=>false,'message'=>$e->getMessage()];$errors[]='Protect: '.$e->getMessage();}
        }
        $out['ok']=$errors===[];$out['message']=$errors===[]?'La consola UniFi respondió correctamente.':implode(' · ',$errors);
        $this->updateCapabilities($cfg,['last_test'=>['at'=>date(DATE_ATOM),'access'=>$out['access'],'protect'=>$out['protect']]],$errors===[]?'online':'error',$errors===[]?null:implode(' · ',$errors),(int)(($out['access']['devices']??0)));
        return $out;
    }

    /** Inventario compacto Edge → Node, sin secretos. */
    public function accessInventoryPayload(): array
    {
        $this->assertEdge();LocalIntegrationProvisioning::assertEdgeEnabled(self::CODE);$cfg=$this->config();$c=$this->accessClient($cfg);
        $doors=$c->doors();$devices=$c->devices();$sets=['door'=>[],'device'=>[],'reader'=>[]];
        foreach($doors as $d){$id=trim((string)($d['id']??''));if($id==='')continue;$sets['door'][]=['id'=>$id,'name'=>(string)($d['full_name']??$d['name']??$id),'short_name'=>(string)($d['name']??''),'floor_id'=>$d['floor_id']??null,'type'=>$d['type']??'door','is_bind_hub'=>$d['is_bind_hub']??null,'door_lock_relay_status'=>$d['door_lock_relay_status']??null,'door_position_status'=>$d['door_position_status']??null];}
        foreach($devices as $d){$id=trim((string)($d['id']??$d['unique_id']??''));if($id==='')continue;$role=UniFiAccessClient::deviceRole($d);$row=['id'=>$id,'name'=>(string)($d['alias']??$d['name']??$id),'type'=>(string)($d['type']??''),'model'=>(string)($d['model']??$d['type']??''),'location_id'=>$d['location_id']??null,'mac'=>$d['mac']??null,'ip'=>$d['ip']??null,'firmware'=>$d['firmware']??$d['version']??null,'is_online'=>$d['is_online']??$d['online']??null,'is_adopted'=>$d['is_adopted']??null,'role'=>$role];$sets[$role==='reader'?'reader':'device'][]=$row;}
        $this->updateCapabilities($cfg,['last_inventory_at'=>date(DATE_ATOM),'inventory_counts'=>array_map('count',$sets)],'online',null,count($devices));
        return ['ok'=>true,'inventory'=>$sets,'counts'=>array_map('count',$sets),'generated_at'=>date(DATE_ATOM)];
    }

    public function unlock(array $payload): array
    {
        $this->assertEdge();$c=$this->accessClient();$ctx=(array)($payload['context']??[]);
        $extra=array_filter(['source'=>'property_hub','correlation_uuid'=>(string)($ctx['correlation_uuid']??'')],static fn($v)=>$v!=='');
        $actorName=trim((string)($payload['actor_name']??''))?:self::ACTOR_NAME;
        $r=$c->unlockDoor((string)($payload['door_id']??''),self::ACTOR_ID,mb_substr($actorName,0,60),$extra);
        return ['ok'=>true,'door_id'=>(string)($payload['door_id']??''),'http_status'=>$r['http_status'],'latency_ms'=>$r['latency_ms'],'executed_at'=>date(DATE_ATOM)];
    }

    /**
     * Crea (o actualiza) el visitante UniFi de una invitación Property, le asigna QR y
     * devuelve la imagen en base64 para que el Node la entregue al anfitrión.
     */
    public function provisionVisitor(array $payload): array
    {
        $this->assertEdge();$c=$this->accessClient();$v=(array)($payload['visitor']??[]);$existing=trim((string)($payload['external_id']??''));
        foreach(['first_name','start_time','end_time'] as $k)if(trim((string)($v[$k]??''))==='')throw new InvalidArgumentException('Visitante UniFi: falta '.$k.'.');
        if((int)$v['end_time']<=(int)$v['start_time'])throw new InvalidArgumentException('Visitante UniFi: el fin debe ser posterior al inicio.');
        $resources=array_values(array_filter(array_map(static fn($r)=>is_array($r)&&trim((string)($r['id']??''))!==''?['id'=>(string)$r['id'],'type'=>(string)($r['type']??'door')]:null,(array)($v['resources']??[]))));
        if($resources===[])throw new InvalidArgumentException('Visitante UniFi: no hay puertas autorizadas para esta invitación.');
        $body=['first_name'=>mb_substr((string)$v['first_name'],0,60),'last_name'=>mb_substr((string)($v['last_name']??''),0,60),'remarks'=>mb_substr((string)($v['remarks']??''),0,200),'mobile_phone'=>(string)($v['mobile_phone']??''),'email'=>(string)($v['email']??''),'visitor_company'=>mb_substr((string)($v['visitor_company']??''),0,60),'visit_reason'=>(string)($v['visit_reason']??'Others'),'start_time'=>(int)$v['start_time'],'end_time'=>(int)$v['end_time'],'resources'=>$resources];
        $body=array_filter($body,static fn($x)=>$x!==''&&$x!==null);
        $visitorId='';$mode='created';
        if($existing!==''){try{$c->updateVisitor($existing,$body);$visitorId=$existing;$mode='updated';}catch(Throwable $e){$visitorId='';}}
        if($visitorId===''){$r=$c->createVisitor($body);$data=$r['data'];$visitorId=is_array($data)?trim((string)($data['id']??'')):'';if($visitorId==='')throw new RuntimeException('UniFi Access creó el visitante pero no devolvió su ID.');}
        $qrWarning=null;try{$c->assignVisitorQr($visitorId);}catch(Throwable $e){$qrWarning=$e->getMessage();}
        $qr=null;try{$img=$c->downloadVisitorQr($visitorId);$qr=['mime'=>$img['mime'],'base64'=>base64_encode($img['bytes']),'sha256'=>hash('sha256',$img['bytes'])];}
        catch(Throwable $e){throw new RuntimeException('Visitante UniFi '.$mode.' ('.$visitorId.'), pero no fue posible obtener su QR'.($qrWarning?': '.$qrWarning:': '.$e->getMessage()).'. Verifique que Access sea 3.3.10 o posterior.');}
        return ['ok'=>true,'visitor_id'=>$visitorId,'mode'=>$mode,'qr'=>$qr,'resources'=>$resources,'executed_at'=>date(DATE_ATOM)];
    }

    public function revokeVisitor(array $payload): array
    {
        $this->assertEdge();$id=trim((string)($payload['external_id']??''));if($id==='')throw new InvalidArgumentException('Falta el ID del visitante UniFi.');
        $this->accessClient()->deleteVisitor($id);return ['ok'=>true,'visitor_id'=>$id,'revoked_at'=>date(DATE_ATOM)];
    }

    /**
     * Crea o actualiza el usuario UniFi permanente de un miembro Cowork con su horario,
     * su política (puertas) y, si se envía, su PIN. Idempotente: reutiliza los IDs conocidos.
     */
    public function syncMember(array $payload): array
    {
        $this->assertEdge();$c=$this->accessClient();$u=(array)($payload['user']??[]);
        $first=trim((string)($u['first_name']??''));if($first==='')throw new InvalidArgumentException('Miembro UniFi: falta el nombre.');
        $last=trim((string)($u['last_name']??''))?:'.';
        $label=mb_substr(trim((string)($payload['label']??'Property Cowork')),0,80);$tag=preg_replace('/[^a-z0-9]/','',strtolower((string)($payload['person_uuid']??'')))?:bin2hex(random_bytes(4));
        $resources=array_values(array_filter(array_map(static fn($r)=>is_array($r)&&trim((string)($r['id']??''))!==''?['type'=>(string)($r['type']??'door'),'id'=>(string)$r['id']]:null,(array)($payload['resources']??[]))));
        if($resources===[])throw new InvalidArgumentException('Miembro UniFi: no hay puertas para su contrato.');
        $days=['sunday','monday','tuesday','wednesday','thursday','friday','saturday'];$week=[];
        foreach($days as $d){$week[$d]=array_values(array_filter(array_map(static fn($r)=>is_array($r)&&preg_match('/^\d{2}:\d{2}:\d{2}$/',(string)($r['start_time']??''))&&preg_match('/^\d{2}:\d{2}:\d{2}$/',(string)($r['end_time']??''))?['start_time'=>(string)$r['start_time'],'end_time'=>(string)$r['end_time']]:null,(array)(($payload['week_schedule']??[])[$d]??[]))));}
        $warnings=[];$userBody=array_filter(['first_name'=>mb_substr($first,0,60),'last_name'=>mb_substr($last,0,60),'user_email'=>trim((string)($u['email']??'')),'employee_number'=>mb_substr((string)($u['employee_number']??''),0,40)],static fn($v)=>$v!=='');
        // 1. Usuario
        $userId=trim((string)($payload['external_user_id']??''));
        if($userId!==''){try{$c->updateUser($userId,$userBody+['status'=>'ACTIVE']);}catch(Throwable $e){$warnings[]='Usuario '.$userId.' no se pudo actualizar; se crea de nuevo: '.$e->getMessage();$userId='';}}
        if($userId===''){$r=$c->createUser($userBody+['onboard_time'=>time()]);$userId=is_array($r['data'])?trim((string)($r['data']['id']??'')):'';if($userId==='')throw new RuntimeException('UniFi Access creó el usuario pero no devolvió su ID.');}
        // 2. Horario
        $scheduleId=trim((string)($payload['external_schedule_id']??''));$scheduleBody=['name'=>mb_substr($label.' · horario · '.$tag,0,120),'week_schedule'=>$week];
        if($scheduleId!==''){try{$c->updateSchedule($scheduleId,$scheduleBody);}catch(Throwable $e){$warnings[]='Horario '.$scheduleId.' no se pudo actualizar; se crea uno nuevo.';$scheduleId='';}}
        if($scheduleId===''){$scheduleBody['name'].=' · '.date('ymdHis');$r=$c->createSchedule($scheduleBody);$scheduleId=is_array($r['data'])?trim((string)($r['data']['id']??'')):'';if($scheduleId==='')throw new RuntimeException('UniFi Access creó el horario pero no devolvió su ID.');}
        // 3. Política
        $policyId=trim((string)($payload['external_policy_id']??''));$policyBody=['name'=>mb_substr($label.' · '.$tag,0,120),'resources'=>$resources,'schedule_id'=>$scheduleId];
        if($policyId!==''){try{$c->updatePolicy($policyId,$policyBody);}catch(Throwable $e){$warnings[]='Política '.$policyId.' no se pudo actualizar; se crea una nueva.';$policyId='';}}
        if($policyId===''){$policyBody['name'].=' · '.date('ymdHis');$r=$c->createPolicy($policyBody);$policyId=is_array($r['data'])?trim((string)($r['data']['id']??'')):'';if($policyId==='')throw new RuntimeException('UniFi Access creó la política pero no devolvió su ID.');}
        // 4. Asignación y PIN
        $c->assignUserPolicies($userId,[$policyId]);
        $pin=preg_replace('/\D/','',(string)($payload['pin_code']??''));$pinSet=false;
        if($pin!==''){try{$c->assignUserPin($userId,$pin);$pinSet=true;}catch(Throwable $e){$warnings[]='PIN no asignado: '.$e->getMessage();}}
        return ['ok'=>true,'user_id'=>$userId,'schedule_id'=>$scheduleId,'policy_id'=>$policyId,'pin_set'=>$pinSet,'doors'=>count($resources),'warnings'=>$warnings,'executed_at'=>date(DATE_ATOM)];
    }

    /** Quita las puertas al miembro, desactiva su usuario y elimina su política y horario. */
    public function disableMember(array $payload): array
    {
        $this->assertEdge();$c=$this->accessClient();$userId=trim((string)($payload['external_user_id']??''));$warnings=[];
        if($userId!==''){
            try{$c->assignUserPolicies($userId,[]);}catch(Throwable $e){$warnings[]='Políticas: '.$e->getMessage();}
            try{$c->updateUser($userId,['status'=>'DEACTIVATED']);}catch(Throwable $e){$warnings[]='Usuario: '.$e->getMessage();}
        }
        foreach(['policy'=>'external_policy_id','schedule'=>'external_schedule_id'] as $kind=>$key){$id=trim((string)($payload[$key]??''));if($id==='')continue;try{$kind==='policy'?$c->deletePolicy($id):$c->deleteSchedule($id);}catch(Throwable $e){$warnings[]=ucfirst($kind).': '.$e->getMessage();}}
        if($userId!==''&&count($warnings)>=2)throw new RuntimeException('UniFi no pudo desactivar al miembro: '.implode(' · ',$warnings));
        return ['ok'=>true,'user_id'=>$userId,'disabled'=>true,'warnings'=>$warnings,'executed_at'=>date(DATE_ATOM)];
    }

    public function executeCommand(string $type,array $payload): array
    {
        LocalIntegrationProvisioning::assertEdgeEnabled(self::CODE);
        return match($type){
            'unifi.access.inventory'=>$this->accessInventoryPayload(),
            'unifi.access.unlock'=>$this->unlock($payload),
            'unifi.access.visitor.provision'=>$this->provisionVisitor($payload),
            'unifi.access.visitor.revoke'=>$this->revokeVisitor($payload),
            'unifi.access.member.sync'=>$this->syncMember($payload),
            'unifi.access.member.disable'=>$this->disableMember($payload),
            'unifi.access.events.pull'=>$this->pollAndForwardEvents(true),
            'unifi.protect.import'=>$this->importProtectCameras(true),
            default=>throw new InvalidArgumentException('Comando UniFi desconocido: '.$type),
        };
    }

    /**
     * Lee door_openings desde el último cursor y los reenvía al Node. El cursor solo avanza
     * cuando el Node confirma la recepción; el Node deduplica por external_event_id.
     */
    public function pollAndForwardEvents(bool $force=false): array
    {
        $this->assertEdge();if(!LocalIntegrationProvisioning::edgeEnabled(self::CODE))return ['ok'=>false,'skipped'=>'not_enabled'];
        $cfg=$this->config();if(empty($cfg['id'])||empty($cfg['access_enabled'])||empty($cfg['has_access_token']))return ['ok'=>false,'skipped'=>'not_configured'];
        $caps=(array)($cfg['capabilities']??[]);$last=(int)($caps['events_cursor']??0);$now=time();
        if(!$force&&$last>0&&($now-(int)($caps['events_polled_at_unix']??0))<15)return ['ok'=>true,'skipped'=>'throttled'];
        $since=$last>0?max($last-5,$now-86400):$now-600;$events=[];$page=1;$maxTime=$last;
        $c=$this->accessClient($cfg);
        do{$r=$c->doorOpenings($since,$now,$page,200);foreach($r['hits'] as $hit){$ev=UniFiAccessClient::normalizeDoorEvent($hit);if($ev===null)continue;$events[]=$ev;$maxTime=max($maxTime,(int)$ev['event_time']);}$page++;}
        while(count($r['hits'])>=200&&$page<=10);
        $forwarded=['ok'=>true,'received'=>0];
        if($events!==[])$forwarded=EdgeNodeClient::pushAccessEvents(self::CODE,$events);
        if(!empty($forwarded['ok']))$this->updateCapabilities($cfg,['events_cursor'=>max($maxTime,$since),'events_polled_at'=>date(DATE_ATOM),'events_polled_at_unix'=>$now,'events_last_batch'=>count($events)]);
        return ['ok'=>!empty($forwarded['ok']),'events'=>count($events),'node'=>$forwarded,'since'=>$since,'until'=>$now];
    }

    /**
     * Crea/actualiza fuentes de video Edge a partir de UniFi Protect. Los lectores con cámara
     * se marcan para que el Node pueda enlazarlos automáticamente con su puerta.
     */
    public function importProtectCameras(bool $syncNode=true): array
    {
        $this->assertEdge();LocalIntegrationProvisioning::assertEdgeEnabled(self::CODE);$cfg=$this->config();$p=$this->protectClient($cfg);$iid=$this->installationId();
        $host=(string)(parse_url($p->baseUrl(),PHP_URL_HOST)?:'unifi-protect');$cams=$p->cameras();$created=0;$updated=0;$warnings=[];$seen=[];
        foreach($cams as $cam){
            $pid=trim((string)$cam['id']);$name=trim((string)($cam['name']??''))?:('Protect '.$pid);$uuid=self::stableUuid('unifi-protect|'.$pid);$seen[]=$uuid;
            $rtsp='';try{$rtsp=$p->rtspsStreamUrl($pid);}catch(Throwable $e){$warnings[]=$name.': sin RTSPS ('.$e->getMessage().')';}
            $isReader=UniFiProtectClient::isAccessReader($cam);$online=UniFiProtectClient::isOnline($cam);
            $model=trim((string)($cam['marketName']??$cam['type']??$cam['modelKey']??''));
            $meta=['provider'=>'unifi_protect','protect_camera_id'=>$pid,'is_access_reader'=>$isReader,'protect_state'=>(string)($cam['state']??''),'model_key'=>(string)($cam['modelKey']??''),'imported_at'=>date(DATE_ATOM)];
            $enc=EdgeSecretStore::encrypt(['provider'=>'unifi_protect','verify_tls'=>false]);
            $q=$this->pdo->prepare('SELECT id,name FROM bh_edge_cameras WHERE installation_id=? AND camera_uuid=? LIMIT 1');$q->execute([$iid,$uuid]);$row=$q->fetch();
            $finalName=$this->uniqueCameraName($iid,$name,is_array($row)?(int)$row['id']:0);
            $args=[$finalName,$host,self::PROTECT_SCHEME.'camera/'.$pid,$rtsp,self::PROTECT_SCHEME.'snapshot/'.$pid,$enc,$model,(string)($cam['mac']??''),$online?'online':'offline',json_encode($meta,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)];
            if(is_array($row)){
                $this->pdo->prepare("UPDATE bh_edge_cameras SET name=?,source_kind='camera',host=?,onvif_url=?,rtsp_url=NULLIF(?,''),snapshot_url=?,configuration_encrypted=?,manufacturer='Ubiquiti',model=NULLIF(?,''),hardware_id=NULLIF(?,''),status=?,metadata_json=?,last_test_at=NOW(),last_error=NULL,sync_status='pending',deleted_at=NULL,deleted_synced_at=NULL,webrtc_status=CASE WHEN webrtc_status='disabled' THEN 'pending' ELSE webrtc_status END WHERE id=?")->execute([...$args,(int)$row['id']]);$updated++;
            }else{
                $this->pdo->prepare("INSERT INTO bh_edge_cameras (installation_id,camera_uuid,name,source_kind,host,onvif_url,rtsp_url,snapshot_url,configuration_encrypted,manufacturer,model,hardware_id,status,metadata_json,last_test_at,sync_status,webrtc_status) VALUES (?,?,?,'camera',?,?,NULLIF(?,''),?,?,'Ubiquiti',NULLIF(?,''),NULLIF(?,''),?,?,NOW(),'pending','pending')")->execute([$iid,$uuid,...$args]);$created++;
            }
        }
        // Las cámaras Protect que ya no existen se archivan; nunca se tocan fuentes ONVIF manuales.
        $archived=0;$q=$this->pdo->prepare("SELECT id,camera_uuid FROM bh_edge_cameras WHERE installation_id=? AND deleted_at IS NULL AND onvif_url LIKE 'unifi-protect://%'");$q->execute([$iid]);
        if($cams!==[])foreach($q->fetchAll()?:[] as $r)if(!in_array((string)$r['camera_uuid'],$seen,true)){$this->pdo->prepare('UPDATE bh_edge_cameras SET deleted_at=NOW(),deleted_synced_at=NULL WHERE id=?')->execute([(int)$r['id']]);$archived++;}
        $this->updateCapabilities($cfg,['protect_imported_at'=>date(DATE_ATOM),'protect_cameras'=>count($cams)]);
        $sync=null;if($syncNode){try{$sync=EdgeNodeClient::syncCameras(true);}catch(Throwable $e){$warnings[]='Sincronización con el Node: '.$e->getMessage();}}
        return ['ok'=>true,'cameras'=>count($cams),'created'=>$created,'updated'=>$updated,'archived'=>$archived,'readers'=>count(array_filter($cams,[UniFiProtectClient::class,'isAccessReader'])),'warnings'=>array_slice($warnings,0,30),'node_sync'=>$sync];
    }

    private function uniqueCameraName(int $iid,string $name,int $selfId): string
    {
        $base=mb_substr($name,0,170);$candidate=$base;$n=1;
        while(true){$q=$this->pdo->prepare('SELECT id,onvif_url FROM bh_edge_cameras WHERE installation_id=? AND name=? AND id<>? LIMIT 1');$q->execute([$iid,$candidate,$selfId]);$r=$q->fetch();if(!is_array($r))return $candidate;$n++;$candidate=$base.($n===2?' · UniFi':' · UniFi '.$n);}
    }

    public static function isProtectSource(array $edgeCamera): bool{return str_starts_with((string)($edgeCamera['onvif_url']??''),self::PROTECT_SCHEME);}

    public static function protectIdFromUrl(string $url): string
    {
        return str_starts_with($url,self::PROTECT_SCHEME)?trim((string)preg_replace('#^.*/#','',$url)):'';
    }

    /** Snapshot de una cámara Protect, con la misma forma que EdgeConnectorLab::captureSnapshotFromSource. */
    public function protectSnapshot(string $snapshotUrl,string $logicalUuid,string $logicalName): array
    {
        $id=self::protectIdFromUrl($snapshotUrl);if($id==='')throw new RuntimeException('Referencia de snapshot Protect no válida.');
        $img=$this->protectClient()->snapshot($id);$ext=$img['mime']==='image/png'?'png':'jpg';
        $dir=base_path('storage/uploads/edge-camera-cache');if(!is_dir($dir)&&!@mkdir($dir,0775,true)&&!is_dir($dir))throw new RuntimeException('No se pudo crear el cache temporal de snapshots.');
        $path=$dir.'/'.$logicalUuid.'-'.bin2hex(random_bytes(4)).'.'.$ext;if(file_put_contents($path,$img['bytes'])===false)throw new RuntimeException('No se pudo guardar el snapshot.');
        return ['ok'=>true,'path'=>$path,'mime'=>$img['mime'],'size_bytes'=>strlen($img['bytes']),'camera_uuid'=>$logicalUuid,'camera_name'=>$logicalName];
    }

    /** Sustituye la prueba ONVIF para fuentes importadas desde Protect. */
    public function testProtectSource(array $camera): array
    {
        $id=self::protectIdFromUrl((string)($camera['onvif_url']??''));$p=$this->protectClient();$found=null;
        foreach($p->cameras() as $c)if((string)($c['id']??'')===$id){$found=$c;break;}
        if($found===null){$this->pdo->prepare("UPDATE bh_edge_cameras SET status='error',last_test_at=NOW(),last_error=? WHERE id=?")->execute(['La cámara ya no existe en UniFi Protect.',(int)$camera['id']]);throw new RuntimeException('La cámara ya no existe en UniFi Protect.');}
        $rtsp=$p->rtspsStreamUrl($id);$online=UniFiProtectClient::isOnline($found);
        $this->pdo->prepare("UPDATE bh_edge_cameras SET status=?,rtsp_url=NULLIF(?,''),last_test_at=NOW(),last_error=NULL,sync_status='pending' WHERE id=?")->execute([$online?'online':'offline',$rtsp,(int)$camera['id']]);
        return ['ok'=>true,'camera_id'=>(int)$camera['id'],'camera_name'=>(string)$camera['name'],'provider'=>'unifi_protect','online'=>$online,'rtsp_available'=>$rtsp!=='','channels'=>[],'channel_count'=>0,'source_kind'=>'camera'];
    }

    /** Telemetría no sensible para el heartbeat. */
    public function telemetry(): array
    {
        $cfg=$this->config();$caps=(array)($cfg['capabilities']??[]);
        return ['configured'=>!empty($cfg['configured']),'status'=>(string)($cfg['status']??'disabled'),'platform'=>'UniFi Access / Protect','access_enabled'=>!empty($cfg['access_enabled'])&&!empty($cfg['has_access_token']),'protect_enabled'=>!empty($cfg['protect_enabled'])&&!empty($cfg['has_protect_key']),'token_present'=>!empty($cfg['has_access_token']),'last_health_at'=>$cfg['last_health_at']??null,'last_error'=>$cfg['last_error']??null,'device_count'=>(int)($cfg['device_count']??0),'events_polled_at'=>$caps['events_polled_at']??null,'protect_cameras'=>(int)($caps['protect_cameras']??0)];
    }

    private static function stableUuid(string $seed): string
    {
        $h=substr(hash('sha256',$seed),0,32);$h[12]='5';$h[16]=dechex((hexdec($h[16])&0x3)|0x8);
        return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20,12);
    }
}
