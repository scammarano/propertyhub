<?php
declare(strict_types=1);

/**
 * Cliente local de la API oficial de UniFi Access (Access → Settings → API Token).
 *
 * Corre exclusivamente en el Property Edge Agent: el token y la consola LAN nunca
 * salen del Edge. La API responde con el sobre {"code":"SUCCESS","msg":"...","data":...}.
 * Las respuestas se normalizan de forma defensiva porque la forma de algunos listados
 * cambia entre versiones de Access (por ejemplo, /devices devuelve listas anidadas).
 */
final class UniFiAccessClient
{
    public const API_PREFIX='/api/v1/developer';

    public function __construct(
        private string $baseUrl,
        private string $token,
        private bool $verifyTls=false,
        private int $timeout=15
    ){
        $this->baseUrl=self::normalizeBaseUrl($baseUrl);
        if($this->baseUrl==='')throw new InvalidArgumentException('Indique la URL de UniFi Access (por ejemplo https://192.168.1.1:12445).');
        if(trim($this->token)==='')throw new InvalidArgumentException('Indique el API Token de UniFi Access.');
    }

    /** Acepta IP, host, host:puerto o URL completa. Por defecto https y puerto 12445. */
    public static function normalizeBaseUrl(string $url): string
    {
        $url=trim($url);if($url==='')return '';
        if(!preg_match('#^https?://#i',$url))$url='https://'.$url;
        $parts=parse_url($url);if(!is_array($parts)||empty($parts['host']))throw new InvalidArgumentException('URL de UniFi Access no válida.');
        $scheme=strtolower((string)($parts['scheme']??'https'));$host=(string)$parts['host'];$port=(int)($parts['port']??12445);
        if(str_contains($host,':')&&!str_starts_with($host,'['))$host='['.$host.']';
        return $scheme.'://'.$host.':'.$port;
    }

    public function baseUrl(): string{return $this->baseUrl;}

    /** @return array{data:mixed,http_status:int,latency_ms:int,raw:array<string,mixed>} */
    public function request(string $method,string $path,array $query=[],?array $body=null): array
    {
        $raw=$this->send($method,$path,$query,$body,false);
        $decoded=json_decode($raw['body'],true);
        if(!is_array($decoded))throw new RuntimeException('UniFi Access no devolvió JSON válido (HTTP '.$raw['status'].').');
        $code=strtoupper((string)($decoded['code']??'SUCCESS'));
        if($raw['status']<200||$raw['status']>=300||($code!=='SUCCESS'&&$code!=='0')){
            $msg=trim((string)($decoded['msg']??$decoded['message']??''));
            throw new RuntimeException('UniFi Access rechazó '.strtoupper($method).' '.$path.' (HTTP '.$raw['status'].', '.$code.')'.($msg!==''?': '.$msg:'').'.');
        }
        return ['data'=>$decoded['data']??null,'http_status'=>$raw['status'],'latency_ms'=>$raw['latency_ms'],'raw'=>$decoded];
    }

    /** @return array{body:string,status:int,content_type:string,latency_ms:int} */
    private function send(string $method,string $path,array $query,?array $body,bool $binary): array
    {
        if(!extension_loaded('curl'))throw new RuntimeException('La extensión cURL no está disponible.');
        $method=strtoupper($method);if(!in_array($method,['GET','POST','PUT','DELETE'],true))throw new InvalidArgumentException('Método no permitido para UniFi Access.');
        $path='/'.ltrim($path,'/');if(!str_starts_with($path,self::API_PREFIX))$path=self::API_PREFIX.$path;
        $url=$this->baseUrl.$path.($query!==[]?'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986):'');
        $headers=['Authorization: Bearer '.$this->token,'Accept: '.($binary?'image/png,image/*,*/*':'application/json')];
        $ch=curl_init($url);if($ch===false)throw new RuntimeException('No fue posible iniciar cURL.');
        $opts=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>$this->timeout,CURLOPT_CONNECTTIMEOUT=>min(6,$this->timeout),CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>$this->verifyTls,CURLOPT_SSL_VERIFYHOST=>$this->verifyTls?2:0];
        if($body!==null){$headers[]='Content-Type: application/json';$opts[CURLOPT_POSTFIELDS]=json_encode($body,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
        elseif(in_array($method,['POST','PUT'],true)){$headers[]='Content-Type: application/json';$opts[CURLOPT_POSTFIELDS]='{}';}
        $opts[CURLOPT_HTTPHEADER]=$headers;curl_setopt_array($ch,$opts);
        $started=microtime(true);$resp=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$ctype=(string)(curl_getinfo($ch,CURLINFO_CONTENT_TYPE)?:'');$err=curl_error($ch);curl_close($ch);
        if($resp===false)throw new RuntimeException('UniFi Access no respondió en '.$this->baseUrl.': '.$err);
        if($status===401||$status===403)throw new RuntimeException('UniFi Access rechazó el API Token (HTTP '.$status.'). Revise el token y sus permisos.');
        return ['body'=>(string)$resp,'status'=>$status,'content_type'=>strtolower($ctype),'latency_ms'=>(int)round((microtime(true)-$started)*1000)];
    }

    /** @return list<array<string,mixed>> */
    public function doors(): array{return self::rows($this->request('GET','/doors')['data']);}

    /** @return list<array<string,mixed>> Hubs, lectores e intercomunicadores; /devices devuelve listas anidadas. */
    public function devices(): array{return self::rows($this->request('GET','/devices')['data']);}

    public function unlockDoor(string $doorId,string $actorId,string $actorName,array $extra=[]): array
    {
        $doorId=trim($doorId);if($doorId==='')throw new InvalidArgumentException('Falta el ID de la puerta UniFi.');
        $body=['actor_id'=>$actorId,'actor_name'=>$actorName];if($extra!==[])$body['extra']=$extra;
        return $this->request('PUT','/doors/'.rawurlencode($doorId).'/unlock',[],$body);
    }

    public function createVisitor(array $visitor): array{return $this->request('POST','/visitors',[],$visitor);}
    public function updateVisitor(string $id,array $visitor): array{return $this->request('PUT','/visitors/'.rawurlencode($id),[],$visitor);}
    public function fetchVisitor(string $id): array{return $this->request('GET','/visitors/'.rawurlencode($id));}
    public function deleteVisitor(string $id): array{return $this->request('DELETE','/visitors/'.rawurlencode($id),['is_force'=>'true']);}

    /** Asigna un QR al visitante. Requiere UniFi Access 3.3.10 o posterior. */
    // ---- Usuarios permanentes, horarios y políticas (miembros Cowork) ----
    public function createUser(array $user): array{return $this->request('POST','/users',[],$user);}
    public function updateUser(string $id,array $user): array{return $this->request('PUT','/users/'.rawurlencode($id),[],$user);}
    public function fetchUser(string $id): array{return $this->request('GET','/users/'.rawurlencode($id));}
    public function assignUserPolicies(string $id,array $policyIds): array{return $this->request('PUT','/users/'.rawurlencode($id).'/access_policies',[],['access_policy_ids'=>array_values($policyIds)]);}
    public function assignUserPin(string $id,string $pin): array{return $this->request('PUT','/users/'.rawurlencode($id).'/pin_codes',[],['pin_code'=>$pin]);}
    public function createSchedule(array $schedule): array{return $this->request('POST','/access_policies/schedules',[],$schedule);}
    public function updateSchedule(string $id,array $schedule): array{return $this->request('PUT','/access_policies/schedules/'.rawurlencode($id),[],$schedule);}
    public function deleteSchedule(string $id): array{return $this->request('DELETE','/access_policies/schedules/'.rawurlencode($id));}
    public function createPolicy(array $policy): array{return $this->request('POST','/access_policies',[],$policy);}
    public function updatePolicy(string $id,array $policy): array{return $this->request('PUT','/access_policies/'.rawurlencode($id),[],$policy);}
    public function deletePolicy(string $id): array{return $this->request('DELETE','/access_policies/'.rawurlencode($id));}

    public function assignVisitorQr(string $visitorId): array{return $this->request('PUT','/visitors/'.rawurlencode($visitorId).'/qr_codes');}

    /** @return array{bytes:string,mime:string} Imagen PNG del QR del visitante. */
    public function downloadVisitorQr(string $visitorId): array
    {
        $r=$this->send('GET','/credentials/qr_codes/download/'.rawurlencode($visitorId),[],null,true);
        if($r['status']<200||$r['status']>=300)throw new RuntimeException('UniFi Access no entregó el QR del visitante (HTTP '.$r['status'].').');
        $bytes=$r['body'];$mime=trim(explode(';',$r['content_type'])[0]??'');
        if(str_starts_with($bytes,"\x89PNG"))$mime='image/png';elseif(str_starts_with($bytes,"\xFF\xD8"))$mime='image/jpeg';
        if(!in_array($mime,['image/png','image/jpeg'],true)||strlen($bytes)<32||strlen($bytes)>2*1024*1024)throw new RuntimeException('La descarga del QR no devolvió una imagen válida.');
        return ['bytes'=>$bytes,'mime'=>$mime];
    }

    /**
     * Bitácora de aperturas (topic door_openings) entre dos instantes Unix.
     * @return array{hits:list<array<string,mixed>>,total:int}
     */
    public function doorOpenings(int $since,int $until,int $page=1,int $pageSize=100): array
    {
        $r=$this->request('POST','/system/logs',['page_num'=>max(1,$page),'page_size'=>max(1,min(500,$pageSize))],['topic'=>'door_openings','since'=>$since,'until'=>$until]);
        $data=$r['data'];$hits=is_array($data)?($data['hits']??$data):[];
        return ['hits'=>array_values(array_filter(is_array($hits)?$hits:[],'is_array')),'total'=>is_array($data)?(int)($data['total']??count(is_array($hits)?$hits:[])):0];
    }

    /** Aplana listas, listas anidadas y sobres {list|items|data:[...]} en filas asociativas. */
    public static function rows(mixed $data): array
    {
        if(!is_array($data))return [];
        foreach(['list','items','data','hits'] as $k)if(isset($data[$k])&&is_array($data[$k])&&!self::isAssoc($data))return self::rows($data[$k]);
        if(self::isAssoc($data)){foreach(['list','items','data'] as $k)if(isset($data[$k])&&is_array($data[$k]))return self::rows($data[$k]);return isset($data['id'])?[$data]:[];}
        $out=[];foreach($data as $item){if(!is_array($item))continue;if(self::isAssoc($item)){if(isset($item['id'])||isset($item['unique_id'])||isset($item['name']))$out[]=$item;}else foreach(self::rows($item) as $nested)$out[]=$nested;}
        return $out;
    }

    private static function isAssoc(array $a): bool{if($a===[])return false;return array_keys($a)!==range(0,count($a)-1);}

    /** Clasifica un equipo de /devices en hub, reader u other según su tipo/modelo. */
    public static function deviceRole(array $device): string
    {
        $t=strtoupper(trim((string)($device['type']??$device['device_type']??$device['model']??'')).' '.strtoupper((string)($device['name']??'')));
        if(preg_match('/\b(UAH|EAH|HUB)|UA-HUB|UA-EAH|HUB[- ]?DOOR/',$t))return 'hub';
        if(preg_match('/G[1-6][- ]?(PRO|READER|FLEX|ENTRY)?|READER|UA-LITE|UA-PRO|INTERCOM|VIEWER|UA-G/',$t))return 'reader';
        return 'other';
    }

    /**
     * Normaliza un hit de /system/logs a un evento Property Hub.
     * @return array<string,mixed>|null
     */
    public static function normalizeDoorEvent(array $hit): ?array
    {
        $src=is_array($hit['_source']??null)?$hit['_source']:$hit;
        $event=(array)($src['event']??[]);$actor=(array)($src['actor']??[]);$auth=(array)($src['authentication']??[]);
        $targets=array_values(array_filter((array)($src['target']??[]),'is_array'));$door=null;$device=null;
        foreach($targets as $t){$type=strtolower((string)($t['type']??''));if($door===null&&in_array($type,['door','uah_door'],true))$door=$t;elseif($device===null&&in_array($type,['ubic_reader','reader','device','uah','ua_device'],true))$device=$t;}
        if($door===null)return null;
        $ts=$hit['@timestamp']??$src['@timestamp']??null;$time=is_numeric($ts)?(int)$ts:(is_string($ts)?(int)strtotime($ts):0);
        if($time<=0&&isset($event['published']))$time=(int)floor(((int)$event['published'])/1000);
        if($time<=0)return null;
        $result=strtoupper((string)($event['result']??''));
        $id=trim((string)($hit['_id']??$event['log_key']??''));
        if($id==='')$id=hash('sha256',json_encode([$time,$door['id']??'',$actor['id']??'',$event['type']??'',$result],JSON_UNESCAPED_SLASHES));
        return [
            'external_event_id'=>'unifi-'.$id,
            'event_time'=>$time,
            'event_type'=>trim((string)($event['type']??'access.door.unlock'))?:'access.door.unlock',
            'result'=>match($result){'ACCESS','SUCCESS','GRANTED'=>'success','BLOCKED','DENIED','REJECTED'=>'denied','ERROR','FAILED'=>'error',default=>'unknown'},
            'credential_type'=>strtolower(trim((string)($auth['credential_provider']??$auth['type']??''))),
            'door_external_id'=>trim((string)($door['id']??'')),
            'door_name'=>trim((string)($door['display_name']??$door['name']??'')),
            'device_external_id'=>trim((string)($device['id']??'')),
            'device_name'=>trim((string)($device['display_name']??$device['name']??'')),
            'actor_external_id'=>trim((string)($actor['id']??'')),
            'actor_type'=>strtolower(trim((string)($actor['type']??''))),
            'actor_name'=>trim((string)($actor['display_name']??$actor['name']??'')),
            'message'=>trim((string)($event['display_message']??$event['message']??'')),
        ];
    }
}
