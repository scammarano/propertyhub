<?php
declare(strict_types=1);

/**
 * Capa operativa UniFi (Access + Protect) en el Property Node.
 *
 * Property Hub conserva el modelo de negocio (accesos, invitaciones, eventos, cámaras);
 * el Edge Agent habla localmente con la consola UniFi. Mismo contrato que ZKBio:
 * inventario → adopción de puertas → apertura remota → credenciales de visitante → eventos.
 */
final class UniFiAccessOperationalService
{
    public const CODE='unifi';
    private const QR_DIR='storage/uploads/unifi-visitor-qr';

    public function __construct(private PDO $pdo){}

    private function assertNode(): void{if(!InstallationMode::isNode())throw new RuntimeException('La operación UniFi de negocio corresponde al Property Node.');}

    private function installationId(): int
    {
        $q=$this->pdo->prepare('SELECT id FROM bh_installations WHERE public_uuid=? LIMIT 1');$q->execute([(string)config('deployment.installation_uuid')]);$id=(int)$q->fetchColumn();
        if($id<1)throw new RuntimeException('Instalación Node no encontrada.');return $id;
    }

    public function connectorId(): int
    {
        $this->assertNode();$all=LocalIntegrationProvisioning::nodeIntegrations($this->pdo);$id=(int)($all[self::CODE]['connector_instance_id']??0);
        if($id<1||empty($all[self::CODE]['enabled']))throw new RuntimeException('UniFi no está habilitado en Sistemas conectados del Node.');return $id;
    }

    public function enabled(): bool{try{$this->connectorId();return true;}catch(Throwable $e){return false;}}

    private static function uuid(): string
    {
        $d=random_bytes(16);$d[6]=chr((ord($d[6])&0x0f)|0x40);$d[8]=chr((ord($d[8])&0x3f)|0x80);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($d),4));
    }

    private static function json(mixed $v): string{return (string)json_encode($v,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}

    /** El Agent con UniFi configurado y en línea más reciente. */
    public function preferredAgent(): array
    {
        $this->assertNode();$best=null;$bestScore=-1;
        foreach((new EdgeNodeService($this->pdo))->agents() as $a){
            $meta=json_decode((string)($a['metadata_json']??''),true);$u=(array)($meta['connectors']['unifi']??[]);$score=0;
            if(($a['status']??'')==='active')$score+=100;if(!empty($u['configured']))$score+=50;if(!empty($u['access_enabled']))$score+=50;if(($u['status']??'')==='online')$score+=50;
            $seen=strtotime((string)($a['last_seen_at']??''))?:0;$score+=min(49,max(0,(int)(($seen-(time()-3600))/75)));
            if($score>$bestScore){$best=$a;$bestScore=$score;}
        }
        if(!is_array($best))throw new RuntimeException('No hay Property Edge Agent disponible para UniFi.');return $best;
    }

    /** Encola un comando UniFi hacia el Agent preferido (uso del módulo Cowork). */
    public function queueCommand(string $type,array $payload,?int $userId=null): array{$this->connectorId();return $this->queue($type,$payload,$userId);}

    private function queue(string $type,array $payload,?int $userId): array
    {
        $agent=$this->preferredAgent();return (new EdgeNodeService($this->pdo))->queueUniFiCommand((int)$agent['id'],$type,$payload,$userId);
    }

    public function queueInventory(?int $userId=null): array{$this->connectorId();return $this->queue('unifi.access.inventory',['requested_at'=>date(DATE_ATOM)],$userId);}
    public function queueProtectImport(?int $userId=null): array{$this->connectorId();return $this->queue('unifi.protect.import',['requested_at'=>date(DATE_ATOM)],$userId);}
    public function queueEventsPull(?int $userId=null): array{$this->connectorId();return $this->queue('unifi.access.events.pull',['requested_at'=>date(DATE_ATOM)],$userId);}

    public function commands(int $limit=60): array{return (new EdgeNodeService($this->pdo))->commandsByPrefix('unifi.',$limit);}

    public function agents(): array{return (new EdgeNodeService($this->pdo))->agents();}

    // ------------------------------------------------------------------ inventario

    public function inventory(): array
    {
        $cid=$this->connectorId();$iid=$this->installationId();
        $q=$this->pdo->prepare("SELECT eo.*,m.local_entity_id mapped_local_id,ap.name mapped_access_name,ap.code mapped_access_code,ap.capabilities_json mapped_capabilities,ap.property_id mapped_property_id,ap.area_id mapped_area_id,pr.name mapped_property_name,ar.name mapped_area_name FROM bh_external_objects eo LEFT JOIN bh_external_mappings m ON m.connector_instance_id=eo.connector_instance_id AND m.external_object_type=eo.object_type AND m.external_id=eo.external_id AND m.local_entity_type='access_point' LEFT JOIN bh_access_points ap ON ap.id=m.local_entity_id LEFT JOIN bh_properties pr ON pr.id=ap.property_id LEFT JOIN bh_areas ar ON ar.id=ap.area_id WHERE eo.installation_id=? AND eo.connector_instance_id=? ORDER BY FIELD(eo.object_type,'door','device','reader'),eo.name,eo.external_id");
        $q->execute([$iid,$cid]);$by=['door'=>[],'device'=>[],'reader'=>[]];
        foreach($q->fetchAll()?:[] as $r){$r['payload']=json_decode((string)($r['payload_json']??''),true)?:[];$caps=json_decode((string)($r['mapped_capabilities']??''),true);$r['visitor_default']=is_array($caps)&&!empty($caps['unifi_visitor_default']);$by[(string)$r['object_type']][]=$r;}
        return ['connector_id'=>$cid,'counts'=>array_map('count',$by),'doors'=>$by['door'],'devices'=>$by['device'],'readers'=>$by['reader']];
    }

    /** @param array<string,array<int,array<string,mixed>>> $sets */
    public function persistInventory(array $sets): array
    {
        $this->assertNode();$iid=$this->installationId();$cid=$this->connectorId();$counts=[];
        $ins=$this->pdo->prepare("INSERT INTO bh_external_objects (installation_id,connector_instance_id,object_type,external_id,external_code,name,status,payload_json,discovered_at,last_seen_at) VALUES (?,?,?,?,?,?,?,?,NOW(),NOW()) ON DUPLICATE KEY UPDATE external_code=VALUES(external_code),name=VALUES(name),status=VALUES(status),payload_json=VALUES(payload_json),last_seen_at=NOW()");
        foreach(['door','device','reader'] as $type){
            $rows=(array)($sets[$type]??[]);$count=0;
            foreach($rows as $row){if(!is_array($row))continue;$id=trim((string)($row['id']??''));if($id==='')continue;
                $status=$type==='door'?(string)($row['door_lock_relay_status']??''):(isset($row['is_online'])?(!empty($row['is_online'])?'online':'offline'):'');
                $ins->execute([$iid,$cid,$type,mb_substr($id,0,190),mb_substr((string)($row['model']??$row['type']??''),0,190)?:null,mb_substr((string)($row['name']??''),0,255)?:null,$status?:null,self::json($row)]);$count++;}
            $counts[$type]=$count;
        }
        $this->pdo->prepare("UPDATE bh_connector_instances SET status='online',last_health_at=NOW(),device_count=? WHERE id=?")->execute([(int)(($counts['device']??0)+($counts['reader']??0)),$cid]);
        return ['counts'=>$counts];
    }

    // ------------------------------------------------------------------ puertas

    public function adoptDoor(int $externalObjectId,array $placement=[]): int
    {
        $this->assertNode();$iid=$this->installationId();$cid=$this->connectorId();
        $q=$this->pdo->prepare("SELECT * FROM bh_external_objects WHERE id=? AND installation_id=? AND connector_instance_id=? AND object_type='door' LIMIT 1");$q->execute([$externalObjectId,$iid,$cid]);$door=$q->fetch();
        if(!is_array($door))throw new InvalidArgumentException('Puerta UniFi no encontrada en el inventario del Node.');
        $propertyId=(int)($placement['property_id']??0)?:null;$areaId=(int)($placement['area_id']??0)?:null;$visitorDefault=!empty($placement['visitor_default']);
        if($propertyId!==null){$p=$this->pdo->prepare("SELECT id FROM bh_properties WHERE id=? AND installation_id=? AND status<>'inactive' LIMIT 1");$p->execute([$propertyId,$iid]);if(!$p->fetchColumn())throw new InvalidArgumentException('Ubicación estructural Property no válida.');}
        if($areaId!==null){$a=$this->pdo->prepare("SELECT property_id FROM bh_areas WHERE id=? AND installation_id=? AND status<>'inactive' LIMIT 1");$a->execute([$areaId,$iid]);$areaProperty=$a->fetchColumn();if($areaProperty===false)throw new InvalidArgumentException('Área/espacio Property no válido.');if($propertyId===null)$propertyId=(int)$areaProperty?:null;elseif((int)$areaProperty!==$propertyId)throw new InvalidArgumentException('El área seleccionada no pertenece a la ubicación estructural indicada.');}
        [$scope,$scopePropertyId]=$this->scopeFor($propertyId,$iid);
        $existing=$this->pdo->prepare("SELECT local_entity_id FROM bh_external_mappings WHERE connector_instance_id=? AND local_entity_type='access_point' AND external_object_type='door' AND external_id=? LIMIT 1");$existing->execute([$cid,(string)$door['external_id']]);$apId=(int)$existing->fetchColumn();
        if($apId>0){
            $this->pdo->prepare('UPDATE bh_access_points SET property_id=?,area_id=?,access_scope=?,access_scope_property_id=? WHERE id=? AND installation_id=?')->execute([$propertyId,$areaId,$scope,$scopePropertyId,$apId,$iid]);
            $this->setVisitorDefault($apId,$visitorDefault);return $apId;
        }
        $base=preg_replace('/[^A-Z0-9]+/','_',mb_strtoupper((string)($door['name']?:'UNIFI_DOOR')))?:'UNIFI_DOOR';$base=trim(substr($base,0,48),'_')?:'UNIFI_DOOR';$code=$base;$n=1;
        while(true){$c=$this->pdo->prepare('SELECT COUNT(*) FROM bh_access_points WHERE installation_id=? AND code=?');$c->execute([$iid,$code]);if((int)$c->fetchColumn()===0)break;$n++;$code=substr($base,0,52).'_'.$n;}
        $name=(string)($door['name']?:$code);$ext=(string)$door['external_id'];
        $this->pdo->beginTransaction();try{
            $this->pdo->prepare("INSERT INTO bh_access_points (installation_id,property_id,area_id,device_id,code,name,access_type,operation_mode,remote_policy,status,logical_state,capabilities_json,access_scope,access_scope_property_id) VALUES (?,?,?,NULL,?,?,'door','hybrid','allowed','active','mapped',?,?,?)")
                ->execute([$iid,$propertyId,$areaId,$code,$name,self::json(['remote_open'=>true,'provider'=>'unifi','unifi_visitor_default'=>$visitorDefault]),$scope,$scopePropertyId]);$apId=(int)$this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO bh_external_mappings (installation_id,connector_instance_id,local_entity_type,local_entity_id,external_object_type,external_id,external_name,authority,sync_status,last_synced_at) VALUES (?,?,'access_point',?,'door',?,?,'external','synced',NOW())")->execute([$iid,$cid,$apId,$ext,$name]);
            $this->pdo->prepare("INSERT INTO bh_asset_bindings (installation_id,logical_type,logical_id,binding_role,connector_instance_id,external_object_type,external_id,external_name,execution_mode,priority,status,last_seen_at) VALUES (?,'access_point',?,'actuator',?,'door',?,?,'realtime',100,'online',NOW())")->execute([$iid,$apId,$cid,$ext,$name]);$bindingId=(int)$this->pdo->lastInsertId();
            $this->pdo->prepare("INSERT INTO bh_access_execution_paths (installation_id,access_point_id,name,path_type,binding_id,connector_instance_id,external_object_type,external_id,topology_target,depends_on_controller,vendor_event_expected,priority,is_primary,enabled,pulse_ms,capabilities_json) VALUES (?,?,?,'vendor_api',?,?,'door',?,'controller',1,1,100,1,1,3000,?)")
                ->execute([$iid,$apId,'UniFi Access · '.$name,$bindingId,$cid,$ext,self::json(['remote_open'=>true,'command'=>'PUT /doors/{id}/unlock'])]);
            $this->pdo->prepare("INSERT IGNORE INTO bh_access_point_bindings (installation_id,access_point_id,connector_instance_id,driver_key,actuator_type,external_id,external_name,execution_mode,pulse_seconds,status) VALUES (?,?,?,'unifi_access','door',?,?,'realtime',3.00,'active')")->execute([$iid,$apId,$cid,$ext,$name]);
            $this->pdo->prepare("INSERT INTO bh_access_authenticators (installation_id,access_point_id,name,authenticator_type,validation_owner,capabilities_json,allow_residents,allow_visitors,allow_temporary_credentials,status) VALUES (?,?,'Property App','property_app','property_hub',?,1,1,1,'online')")->execute([$iid,$apId,self::json(['remote_request'=>true])]);
            $this->pdo->prepare("UPDATE bh_external_objects SET adoption_status='adopted',adopted_at=NOW() WHERE id=?")->execute([$externalObjectId]);
            $this->pdo->commit();return $apId;
        }catch(Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }

    /** Adopta todas las puertas UniFi aún no vinculadas, sin ubicación (se ubican después). */
    public function adoptAllDoors(): array
    {
        $inv=$this->inventory();$adopted=0;$already=0;$errors=[];
        foreach($inv['doors'] as $d){if(!empty($d['mapped_local_id'])){$already++;continue;}try{$this->adoptDoor((int)$d['id']);$adopted++;}catch(Throwable $e){$errors[]=(string)$d['name'].': '.$e->getMessage();}}
        return ['adopted'=>$adopted,'already'=>$already,'errors'=>$errors];
    }

    /** @return array{0:string,1:?int} */
    private function scopeFor(?int $propertyId,int $iid): array
    {
        if(!$propertyId)return ['common',null];$q=$this->pdo->prepare('SELECT property_type FROM bh_properties WHERE id=? AND installation_id=? LIMIT 1');$q->execute([$propertyId,$iid]);$type=(string)$q->fetchColumn();
        $scope=match($type){'apartment','office','commercial_unit','house','townhouse','warehouse','storage'=>'unit','floor','ground_floor','basement','mezzanine','terrace','roof','technical_floor'=>'floor','tower'=>'tower',default=>'property'};
        return [$scope,$propertyId];
    }

    /** Marca si una puerta UniFi se incluye por defecto en las invitaciones (p. ej. Recepción). */
    public function setVisitorDefault(int $accessPointId,bool $enabled): void
    {
        $iid=$this->installationId();$q=$this->pdo->prepare('SELECT capabilities_json FROM bh_access_points WHERE id=? AND installation_id=? LIMIT 1');$q->execute([$accessPointId,$iid]);$raw=$q->fetchColumn();
        if($raw===false)throw new InvalidArgumentException('Acceso Property no encontrado.');$caps=json_decode((string)$raw,true);if(!is_array($caps))$caps=[];$caps['unifi_visitor_default']=$enabled;
        $this->pdo->prepare('UPDATE bh_access_points SET capabilities_json=? WHERE id=? AND installation_id=?')->execute([self::json($caps),$accessPointId,$iid]);
        // Rol de puerta independiente de la marca (0.14.72).
        try{$this->pdo->prepare('UPDATE bh_access_points SET visitor_access=?,is_main_entrance=IF(?,1,is_main_entrance) WHERE id=? AND installation_id=?')->execute([$enabled?1:0,$enabled?1:0,$accessPointId,$iid]);}catch(Throwable $e){}
    }

    public function accessExecutionPath(int $accessPointId): array
    {
        $q=$this->pdo->prepare("SELECT ep.*,ap.name access_name FROM bh_access_execution_paths ep JOIN bh_access_points ap ON ap.id=ep.access_point_id WHERE ep.installation_id=? AND ep.access_point_id=? AND ep.enabled=1 AND ep.connector_instance_id=? AND ep.external_object_type='door' ORDER BY ep.is_primary DESC,ep.priority,ep.id LIMIT 1");
        $q->execute([$this->installationId(),$accessPointId,$this->connectorId()]);$r=$q->fetch();if(!is_array($r))throw new RuntimeException('Este acceso Property todavía no tiene una ruta UniFi operativa.');return $r;
    }

    public function requestRemoteOpen(int $accessPointId,?int $localUserId,?int $personId,?int $propertyId,string $source='property_app'): array
    {
        $path=$this->accessExecutionPath($accessPointId);$agent=$this->preferredAgent();$correlation=self::uuid();$iid=$this->installationId();
        $this->pdo->prepare("INSERT INTO bh_access_commands (installation_id,correlation_uuid,access_point_id,execution_path_id,actor_local_user_id,actor_person_id,property_id,credential_type,source,decision,status,details_json) VALUES (?,?,?,?,?,?,?,'mobile',?,'allowed','queued',?)")
            ->execute([$iid,$correlation,$accessPointId,(int)$path['id'],$localUserId,$personId,$propertyId,$source,self::json(['provider'=>'unifi','door_id'=>$path['external_id']])]);$accessCommandId=(int)$this->pdo->lastInsertId();
        try{
            $actor=$this->actorName($localUserId,$personId);
            $queued=(new EdgeNodeService($this->pdo))->queueUniFiCommand((int)$agent['id'],'unifi.access.unlock',['door_id'=>(string)$path['external_id'],'actor_name'=>$actor,'context'=>['access_command_id'=>$accessCommandId,'correlation_uuid'=>$correlation,'access_point_id'=>$accessPointId]],$localUserId);
            $this->pdo->prepare('UPDATE bh_access_commands SET details_json=? WHERE id=?')->execute([self::json(['provider'=>'unifi','door_id'=>$path['external_id'],'edge_command_uuid'=>$queued['command_uuid']??null]),$accessCommandId]);
            return ['ok'=>true,'status'=>'queued','correlation_uuid'=>$correlation,'access_command_id'=>$accessCommandId,'edge_command_uuid'=>$queued['command_uuid']??null,'access_name'=>$path['access_name']];
        }catch(Throwable $e){$this->pdo->prepare("UPDATE bh_access_commands SET status='failed',error_text=? WHERE id=?")->execute([$e->getMessage(),$accessCommandId]);throw $e;}
    }

    private function actorName(?int $localUserId,?int $personId): string
    {
        try{
            if($personId){$q=$this->pdo->prepare('SELECT display_name FROM bh_people WHERE id=? LIMIT 1');$q->execute([$personId]);$n=trim((string)$q->fetchColumn());if($n!=='')return 'Property Hub · '.$n;}
            if($localUserId){$q=$this->pdo->prepare('SELECT COALESCE(p.display_name,u.username,u.email) FROM bh_local_users u LEFT JOIN bh_people p ON p.id=u.person_id WHERE u.id=? LIMIT 1');$q->execute([$localUserId]);$n=trim((string)$q->fetchColumn());if($n!=='')return 'Property Hub · '.$n;}
        }catch(Throwable $ignore){}
        return 'Property Hub';
    }

    // ------------------------------------------------------------------ visitantes / QR

    /**
     * Puertas UniFi que abre una invitación: las marcadas "por defecto para visitantes"
     * (recepción, puerta principal) + las ubicadas en la unidad anfitriona.
     * @return list<array<string,mixed>>
     */
    public function visitorDoors(int $propertyId): array
    {
        $q=$this->pdo->prepare("SELECT ap.*,m.external_id FROM bh_access_points ap JOIN bh_external_mappings m ON m.local_entity_type='access_point' AND m.local_entity_id=ap.id AND m.connector_instance_id=? AND m.external_object_type='door' WHERE ap.installation_id=? AND ap.status<>'disabled' ORDER BY ap.name");
        $q->execute([$this->connectorId(),$this->installationId()]);$out=[];
        foreach($q->fetchAll()?:[] as $r){$caps=json_decode((string)($r['capabilities_json']??''),true);$default=(is_array($caps)&&!empty($caps['unifi_visitor_default']))||!empty($r['visitor_access']);$own=$propertyId>0&&(int)($r['access_scope_property_id']??0)===$propertyId;if($default||$own)$out[]=['access_point_id'=>(int)$r['id'],'name'=>(string)$r['name'],'external_id'=>(string)$r['external_id'],'reason'=>$own?'unit':'default'];}
        return $out;
    }

    public function queueVisitorProvision(int $invitationId,?int $userId=null): array
    {
        $iid=$this->installationId();$q=$this->pdo->prepare('SELECT i.*,p.display_name host_name,pr.name property_name FROM bh_invitations i LEFT JOIN bh_people p ON p.id=i.host_person_id LEFT JOIN bh_properties pr ON pr.id=i.property_id WHERE i.id=? AND i.installation_id=? LIMIT 1');$q->execute([$invitationId,$iid]);$i=$q->fetch();
        if(!is_array($i))throw new InvalidArgumentException('Invitación Property no encontrada.');
        $doors=$this->visitorDoors((int)$i['property_id']);
        if($doors===[]){$msg='No hay puertas UniFi para esta invitación. Marque la recepción como "puerta de visitantes" o ubique la puerta de la oficina en su unidad.';$this->pdo->prepare("UPDATE bh_invitations SET external_provider='unifi',external_sync_status='warning',external_error=? WHERE id=?")->execute([$msg,$invitationId]);throw new RuntimeException($msg);}
        $name=preg_split('/\s+/u',trim((string)$i['visitor_name']))?:[];$first=(string)array_shift($name);$last=trim(implode(' ',$name));
        $start=strtotime((string)$i['starts_at'])?:time();$end=strtotime((string)$i['ends_at'])?:($start+3600);
        $visitor=['first_name'=>$first!==''?$first:'Visitante','last_name'=>$last,'mobile_phone'=>trim((string)($i['visitor_phone']??'')),'remarks'=>'Property Hub · '.trim((string)($i['host_name']??'')).' · '.trim((string)($i['property_name']??'')).' · '.(string)$i['public_uuid'],'visit_reason'=>'Others','start_time'=>max(time()-60,$start),'end_time'=>$end,'resources'=>array_map(static fn($d)=>['id'=>$d['external_id'],'type'=>'door'],$doors)];
        $queued=$this->queue('unifi.access.visitor.provision',['visitor'=>$visitor,'external_id'=>(string)($i['external_provider']==='unifi'?($i['external_id']??''):''),'context'=>['invitation_id'=>$invitationId,'doors'=>array_column($doors,'access_point_id')]],$userId);
        $this->pdo->prepare("UPDATE bh_invitations SET external_provider='unifi',external_sync_status='pending',external_command_uuid=?,external_error=NULL WHERE id=?")->execute([(string)$queued['command_uuid'],$invitationId]);
        return $queued+['doors'=>$doors];
    }

    public function queueVisitorRevoke(int $invitationId,?int $userId=null): array
    {
        $iid=$this->installationId();$q=$this->pdo->prepare("SELECT id,external_id FROM bh_invitations WHERE id=? AND installation_id=? AND external_provider='unifi' LIMIT 1");$q->execute([$invitationId,$iid]);$i=$q->fetch();
        if(!is_array($i)||trim((string)($i['external_id']??''))==='')throw new RuntimeException('La invitación no tiene un visitante UniFi asociado.');
        return $this->queue('unifi.access.visitor.revoke',['external_id'=>(string)$i['external_id'],'context'=>['invitation_id'=>$invitationId]],$userId);
    }

    public function recentInvitations(int $limit=40): array
    {
        $limit=max(1,min(200,$limit));$q=$this->pdo->prepare("SELECT i.id,i.public_uuid,i.visitor_name,i.starts_at,i.ends_at,i.status,i.external_sync_status,i.external_id,i.external_error,i.external_credential_path,i.external_revoked_at,p.display_name host_name,pr.name property_name FROM bh_invitations i LEFT JOIN bh_people p ON p.id=i.host_person_id LEFT JOIN bh_properties pr ON pr.id=i.property_id WHERE i.installation_id=? AND i.external_provider='unifi' ORDER BY i.id DESC LIMIT {$limit}");
        $q->execute([$this->installationId()]);return $q->fetchAll()?:[];
    }

    /** Ruta absoluta del QR de una invitación si el usuario puede verlo; null si no existe. */
    public function invitationQr(int $invitationId,?int $hostPersonId=null): ?array
    {
        $q=$this->pdo->prepare("SELECT host_person_id,external_credential_path,external_credential_mime FROM bh_invitations WHERE id=? AND installation_id=? AND external_provider='unifi' LIMIT 1");$q->execute([$invitationId,$this->installationId()]);$r=$q->fetch();
        if(!is_array($r))return null;if($hostPersonId!==null&&(int)$r['host_person_id']!==$hostPersonId)return null;
        $rel=trim((string)($r['external_credential_path']??''));if($rel===''||!str_starts_with($rel,self::QR_DIR.'/'))return null;$path=base_path($rel);
        return is_file($path)?['path'=>$path,'mime'=>(string)($r['external_credential_mime']?:'image/png')]:null;
    }

    private function storeVisitorQr(int $invitationId,array $qr): ?array
    {
        $b64=(string)($qr['base64']??'');if($b64==='')return null;$bytes=base64_decode($b64,true);if($bytes===false||strlen($bytes)<32||strlen($bytes)>2*1024*1024)return null;
        $mime=str_starts_with($bytes,"\x89PNG")?'image/png':(str_starts_with($bytes,"\xFF\xD8")?'image/jpeg':'');if($mime==='')return null;
        $q=$this->pdo->prepare('SELECT public_uuid FROM bh_invitations WHERE id=? LIMIT 1');$q->execute([$invitationId]);$uuid=preg_replace('/[^a-f0-9-]/','',strtolower((string)$q->fetchColumn()))?:('inv-'.$invitationId);
        $dir=base_path(self::QR_DIR);if(!is_dir($dir)&&!@mkdir($dir,0775,true)&&!is_dir($dir))throw new RuntimeException('No se pudo crear el directorio de QR de visitantes.');
        $rel=self::QR_DIR.'/'.$uuid.($mime==='image/png'?'.png':'.jpg');if(file_put_contents(base_path($rel),$bytes)===false)throw new RuntimeException('No se pudo guardar el QR del visitante.');
        return ['path'=>$rel,'mime'=>$mime,'sha256'=>hash('sha256',$bytes)];
    }

    // ------------------------------------------------------------------ resultados del Edge

    public function handleCommandCompletion(array $command,bool $ok,mixed $result,string $error): array
    {
        $type=(string)($command['command_type']??'');$payload=json_decode((string)($command['payload_json']??''),true);if(!is_array($payload))$payload=[];
        $ctx=(array)($payload['context']??[]);$res=is_array($result)?$result:[];$extra=[];$iid=$this->installationId();
        if($type==='unifi.access.inventory'&&$ok)$extra['inventory']=$this->persistInventory((array)($res['inventory']??[]));
        if($type==='unifi.access.unlock'){
            $id=(int)($ctx['access_command_id']??0);
            if($id>0){
                $this->pdo->prepare("UPDATE bh_access_commands SET status=?,sent_at=COALESCE(sent_at,NOW()),confirmed_at=?,error_text=? WHERE id=? AND installation_id=?")->execute([$ok?'confirmed':'failed',$ok?date('Y-m-d H:i:s'):null,$ok?null:($error?:'UniFi rechazó la apertura'),$id,$iid]);
                if($ok){$q=$this->pdo->prepare('SELECT * FROM bh_access_commands WHERE id=?');$q->execute([$id]);$c=$q->fetch();
                    if(is_array($c))$this->pdo->prepare("INSERT IGNORE INTO bh_access_events (installation_id,access_point_id,command_id,connector_instance_id,external_event_id,person_id,property_id,event_time,event_type,credential_type,source_system,result,correlation_status,raw_payload_json) VALUES (?,?,?,?,?,?,?,?,'REMOTE_OPEN_CONFIRMED','mobile','unifi','success','property_only',?)")
                        ->execute([$iid,$c['access_point_id'],$id,$this->connectorId(),'property-command-'.(string)$c['correlation_uuid'],$c['actor_person_id'],$c['property_id'],date('Y-m-d H:i:s'),self::json($res)]);}
            }
        }
        if($type==='unifi.access.visitor.provision'){
            $id=(int)($ctx['invitation_id']??0);
            if($id>0){
                $stored=null;if($ok&&is_array($res['qr']??null))$stored=$this->storeVisitorQr($id,(array)$res['qr']);
                $safe=$res;unset($safe['qr']['base64']);if($stored)$safe['qr']['stored']=$stored['path'];
                $this->pdo->prepare("UPDATE bh_invitations SET external_sync_status=?,external_id=COALESCE(?,external_id),external_error=?,external_response_json=?,external_credential_path=COALESCE(?,external_credential_path),external_credential_mime=COALESCE(?,external_credential_mime),external_revoked_at=NULL WHERE id=? AND installation_id=?")
                    ->execute([$ok?($stored?'synced':'warning'):'error',$ok?((string)($res['visitor_id']??'')?:null):null,$ok?($stored?null:'Visitante creado sin imagen QR.'):($error?:'Error UniFi'),self::json($safe),$stored['path']??null,$stored['mime']??null,$id,$iid]);
                // No conservar el QR en base64 dentro de la cola de comandos.
                $this->pdo->prepare('UPDATE bh_edge_commands SET result_json=? WHERE command_uuid=?')->execute([self::json($safe),(string)($command['command_uuid']??'')]);
                $extra['visitor_qr_stored']=(bool)$stored;
            }
        }
        if($type==='unifi.access.visitor.revoke'){
            $id=(int)($ctx['invitation_id']??0);
            if($id>0)$this->pdo->prepare("UPDATE bh_invitations SET external_sync_status=?,external_error=?,external_revoked_at=? WHERE id=? AND installation_id=?")->execute([$ok?'synced':'error',$ok?null:($error?:'Error UniFi'),$ok?date('Y-m-d H:i:s'):null,$id,$iid]);
        }
        if(!empty($ctx['cowork_credential_id'])||!empty($ctx['cowork_booking_id'])||!empty($ctx['cowork_day_pass_id'])||!empty($ctx['cowork_identity_id'])){
            try{$extra['cowork']=(new CoworkAccessService($this->pdo))->handleCommandCompletion($type,$ctx,$ok,$res,$error,(string)($command['command_uuid']??''));}catch(Throwable $e){ErrorReporter::report($e,['operation'=>'cowork_unifi_completion']);$extra['cowork_error']=$e->getMessage();}
        }
        return $extra;
    }

    // ------------------------------------------------------------------ eventos

    /** @param list<array<string,mixed>> $events Eventos normalizados por UniFiAccessClient::normalizeDoorEvent. */
    public function ingestEvents(array $agent,array $events): array
    {
        $this->assertNode();$iid=$this->installationId();$cid=$this->connectorId();if(count($events)>500)throw new InvalidArgumentException('Máximo 500 eventos por envío.');
        $doors=[];$q=$this->pdo->prepare("SELECT external_id,local_entity_id FROM bh_external_mappings WHERE connector_instance_id=? AND local_entity_type='access_point' AND external_object_type='door'");$q->execute([$cid]);foreach($q->fetchAll()?:[] as $r)$doors[(string)$r['external_id']]=(int)$r['local_entity_id'];
        $inv=$this->pdo->prepare("SELECT id,property_id FROM bh_invitations WHERE installation_id=? AND external_provider='unifi' AND external_id=? LIMIT 1");
        $cmd=$this->pdo->prepare("SELECT id FROM bh_access_commands WHERE installation_id=? AND access_point_id=? AND status IN ('queued','sent','confirmed') AND requested_at BETWEEN DATE_SUB(?,INTERVAL 90 SECOND) AND DATE_ADD(?,INTERVAL 30 SECOND) ORDER BY ABS(TIMESTAMPDIFF(SECOND,requested_at,?)) LIMIT 1");
        $ins=$this->pdo->prepare("INSERT IGNORE INTO bh_access_events (installation_id,access_point_id,command_id,connector_instance_id,external_event_id,external_person_ref,person_id,property_id,event_time,event_type,credential_type,source_system,result,correlation_status,raw_payload_json) VALUES (?,?,?,?,?,?,NULL,?,?,?,?,'unifi',?,?,?)");
        $stored=0;$dup=0;
        foreach($events as $e){
            if(!is_array($e))continue;$ext=mb_substr(trim((string)($e['external_event_id']??'')),0,190);$ts=(int)($e['event_time']??0);if($ext===''||$ts<=0)continue;
            $time=date('Y-m-d H:i:s',$ts);$apId=$doors[(string)($e['door_external_id']??'')]??null;$propertyId=null;$commandId=null;$corr='vendor_only';
            $actorId=(string)($e['actor_external_id']??'');if($actorId!==''&&in_array((string)($e['actor_type']??''),['visitor',''],true)){$inv->execute([$iid,$actorId]);$i=$inv->fetch();if(is_array($i))$propertyId=(int)$i['property_id']?:null;}
            if($apId&&($actorId==='property-hub'||str_starts_with((string)($e['actor_name']??''),'Property Hub'))){$cmd->execute([$iid,$apId,$time,$time,$time]);$cId=(int)$cmd->fetchColumn();if($cId>0){$commandId=$cId;$corr='matched_command';}}
            $ins->execute([$iid,$apId,$commandId,$cid,$ext,mb_substr(trim((string)($e['actor_name']??'')),0,190)?:null,$propertyId,$time,mb_substr((string)($e['event_type']??'access.door.unlock'),0,80),self::credentialType((string)($e['credential_type']??'')),in_array((string)($e['result']??''),['success','denied','error'],true)?(string)$e['result']:'unknown',$corr,self::json($e)]);
            if($ins->rowCount()>0)$stored++;else $dup++;
        }
        $this->pdo->prepare("UPDATE bh_connector_instances SET status='online',last_health_at=NOW() WHERE id=?")->execute([$cid]);
        return ['ok'=>true,'received'=>count($events),'stored'=>$stored,'duplicates'=>$dup];
    }

    private static function credentialType(string $provider): ?string
    {
        $p=strtolower(trim($provider));if($p==='')return null;
        return match(true){str_contains($p,'qr')=>'qr',str_contains($p,'nfc')||str_contains($p,'card')=>'card',str_contains($p,'pin')=>'pin',str_contains($p,'face')=>'face',str_contains($p,'touch')||str_contains($p,'wallet')=>'touch_pass',str_contains($p,'mobile')||str_contains($p,'app')=>'mobile',str_contains($p,'remote')||str_contains($p,'api')=>'remote',str_contains($p,'finger')=>'fingerprint',default=>mb_substr($p,0,40)};
    }

    public function recentEvents(int $limit=80): array
    {
        $limit=max(1,min(300,$limit));$q=$this->pdo->prepare("SELECT e.*,ap.name access_name,pr.name property_name FROM bh_access_events e LEFT JOIN bh_access_points ap ON ap.id=e.access_point_id LEFT JOIN bh_properties pr ON pr.id=e.property_id WHERE e.installation_id=? AND e.source_system='unifi' ORDER BY e.event_time DESC,e.id DESC LIMIT {$limit}");
        $q->execute([$this->installationId()]);return $q->fetchAll()?:[];
    }

    // ------------------------------------------------------------------ cámaras Protect ↔ puertas

    /** "Oficina 2 - Entry" → "oficina 2"; quita acentos, sufijos de lado y signos. */
    public static function normalizeName(string $name): string
    {
        $n=mb_strtolower(trim($name));$n=strtr($n,['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
        $n=preg_replace('/\s*[-–·:|]\s*(entry|entrada|exit|salida|in|out|interior|exterior|reader|lector)\s*$/u','',$n)??$n;
        $n=preg_replace('/\s*·\s*unifi(\s*\d+)?$/u','',$n)??$n;$n=preg_replace('/[^a-z0-9]+/u',' ',$n)??$n;return trim($n);
    }

    /** Sugerencias cámara (UniFi Protect) ↔ puerta (UniFi Access) por nombre. */
    public function cameraLinkSuggestions(): array
    {
        $iid=$this->installationId();$cid=$this->connectorId();
        $d=$this->pdo->prepare("SELECT ap.id,ap.name FROM bh_access_points ap JOIN bh_external_mappings m ON m.local_entity_type='access_point' AND m.local_entity_id=ap.id AND m.connector_instance_id=? AND m.external_object_type='door' WHERE ap.installation_id=? AND ap.status<>'disabled'");$d->execute([$cid,$iid]);$doorsByName=[];
        foreach($d->fetchAll()?:[] as $r){$doorsByName[self::normalizeName((string)$r['name'])][]=$r;}
        $c=$this->pdo->query("SELECT c.id,c.name,c.edge_name,c.source_metadata_json FROM bh_cameras c WHERE c.installation_id=".(int)$iid." AND c.source_scope='edge' AND c.source_deleted_at IS NULL AND c.status<>'disabled' AND (c.source_metadata_json LIKE '%Ubiquiti%' OR c.source_metadata_json LIKE '%unifi%') ORDER BY c.name");
        $linked=[];$l=$this->pdo->prepare('SELECT camera_id,access_point_id FROM bh_camera_access_links WHERE installation_id=?');$l->execute([$iid]);foreach($l->fetchAll()?:[] as $r)$linked[(int)$r['camera_id'].':'.(int)$r['access_point_id']]=true;
        $out=[];
        foreach($c->fetchAll()?:[] as $cam){
            $meta=json_decode((string)($cam['source_metadata_json']??''),true);$model=is_array($meta)?(string)($meta['model']??''):'';
            foreach([(string)($cam['edge_name']??''),(string)$cam['name']] as $candidate){$key=self::normalizeName($candidate);if($key===''||!isset($doorsByName[$key]))continue;
                foreach($doorsByName[$key] as $door)$out[(int)$cam['id'].':'.(int)$door['id']]=['camera_id'=>(int)$cam['id'],'camera_name'=>(string)$cam['name'],'camera_model'=>$model,'access_point_id'=>(int)$door['id'],'access_name'=>(string)$door['name'],'linked'=>isset($linked[(int)$cam['id'].':'.(int)$door['id']])];break;}
        }
        return array_values($out);
    }

    public function applyCameraLinks(): array
    {
        $iid=$this->installationId();$created=0;$ins=$this->pdo->prepare('INSERT IGNORE INTO bh_camera_access_links (installation_id,camera_id,access_point_id,viewer_enabled,display_order) VALUES (?,?,?,1,100)');
        foreach($this->cameraLinkSuggestions() as $s){if($s['linked'])continue;$ins->execute([$iid,$s['camera_id'],$s['access_point_id']]);$created+=$ins->rowCount();}
        return ['created'=>$created];
    }

    /** Opciones de ubicación para la adopción (reutiliza el repositorio del Node). */
    public function placementOptions(): array
    {
        $repo=new NodeRepository($this->pdo);return ['areas'=>$repo->areaOptions(),'locations'=>$repo->structuralLocationOptions()];
    }
}
