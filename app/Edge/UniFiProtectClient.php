<?php
declare(strict_types=1);

/**
 * Cliente local de la UniFi Protect Integration API (Protect → Settings → Control Plane →
 * Integrations → API Key). Base típica: https://<consola>/proxy/protect/integration.
 * Corre sólo en el Edge; la API key nunca sale de la LAN.
 */
final class UniFiProtectClient
{
    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private bool $verifyTls=false,
        private int $timeout=15
    ){
        $this->baseUrl=self::normalizeBaseUrl($baseUrl);
        if($this->baseUrl==='')throw new InvalidArgumentException('Indique la URL de UniFi Protect (por ejemplo https://192.168.1.1).');
        if(trim($this->apiKey)==='')throw new InvalidArgumentException('Indique la API Key de UniFi Protect.');
    }

    /** Acepta IP/host o URL. Completa /proxy/protect/integration si falta. */
    public static function normalizeBaseUrl(string $url): string
    {
        $url=trim($url);if($url==='')return '';
        if(!preg_match('#^https?://#i',$url))$url='https://'.$url;
        $url=rtrim(preg_replace('/[?#].*$/','',$url)??$url,'/');
        $url=preg_replace('#/v1$#','',$url)??$url;
        if(!str_contains($url,'/proxy/protect/integration'))$url.='/proxy/protect/integration';
        return $url;
    }

    public function baseUrl(): string{return $this->baseUrl;}

    /** @return array{body:string,status:int,content_type:string} */
    private function send(string $method,string $path,?array $body=null,bool $binary=false): array
    {
        if(!extension_loaded('curl'))throw new RuntimeException('La extensión cURL no está disponible.');
        $url=$this->baseUrl.'/'.ltrim($path,'/');$headers=['X-API-KEY: '.$this->apiKey,'Accept: '.($binary?'image/jpeg,image/*,*/*':'application/json')];
        $ch=curl_init($url);if($ch===false)throw new RuntimeException('No fue posible iniciar cURL.');
        $opts=[CURLOPT_CUSTOMREQUEST=>strtoupper($method),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>$this->timeout,CURLOPT_CONNECTTIMEOUT=>min(6,$this->timeout),CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>$this->verifyTls,CURLOPT_SSL_VERIFYHOST=>$this->verifyTls?2:0];
        if($body!==null){$headers[]='Content-Type: application/json';$opts[CURLOPT_POSTFIELDS]=json_encode($body,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
        $opts[CURLOPT_HTTPHEADER]=$headers;curl_setopt_array($ch,$opts);
        $resp=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$ctype=(string)(curl_getinfo($ch,CURLINFO_CONTENT_TYPE)?:'');$err=curl_error($ch);curl_close($ch);
        if($resp===false)throw new RuntimeException('UniFi Protect no respondió en '.$this->baseUrl.': '.$err);
        if($status===401||$status===403)throw new RuntimeException('UniFi Protect rechazó la API Key (HTTP '.$status.').');
        return ['body'=>(string)$resp,'status'=>$status,'content_type'=>strtolower($ctype)];
    }

    private function json(string $method,string $path,?array $body=null): mixed
    {
        $r=$this->send($method,$path,$body);
        if($r['status']<200||$r['status']>=300)throw new RuntimeException('UniFi Protect respondió HTTP '.$r['status'].' en '.$path.'.');
        $d=json_decode($r['body'],true);if($d===null&&trim($r['body'])!=='')throw new RuntimeException('UniFi Protect no devolvió JSON válido en '.$path.'.');
        return $d;
    }

    /** @return array<string,mixed> */
    public function metaInfo(): array{$d=$this->json('GET','v1/meta/info');return is_array($d)?$d:[];}

    /** @return list<array<string,mixed>> */
    public function cameras(): array
    {
        $d=$this->json('GET','v1/cameras');if(!is_array($d))return [];
        if(isset($d['data'])&&is_array($d['data']))$d=$d['data'];
        return array_values(array_filter($d,static fn($c)=>is_array($c)&&trim((string)($c['id']??''))!==''));
    }

    /** Devuelve la URL RTSPS de mayor calidad; la crea si Protect aún no la publica. */
    public function rtspsStreamUrl(string $cameraId,string $quality='high'): string
    {
        $cameraId=rawurlencode(trim($cameraId));$pick=static function(mixed $d) use ($quality): string{if(!is_array($d))return '';foreach([$quality,'high','medium','low'] as $q){$u=trim((string)($d[$q]??''));if($u!=='')return $u;}return '';};
        try{$url=$pick($this->json('GET','v1/cameras/'.$cameraId.'/rtsps-stream'));if($url!=='')return $url;}catch(Throwable $e){}
        return $pick($this->json('POST','v1/cameras/'.$cameraId.'/rtsps-stream',['qualities'=>[$quality]]));
    }

    /** @return array{bytes:string,mime:string} */
    public function snapshot(string $cameraId,bool $highQuality=false): array
    {
        $r=$this->send('GET','v1/cameras/'.rawurlencode(trim($cameraId)).'/snapshot'.($highQuality?'?highQuality=true':''),null,true);
        if($r['status']<200||$r['status']>=300)throw new RuntimeException('UniFi Protect no entregó el snapshot (HTTP '.$r['status'].').');
        $bytes=$r['body'];$mime=str_starts_with($bytes,"\xFF\xD8")?'image/jpeg':(str_starts_with($bytes,"\x89PNG")?'image/png':'');
        if($mime===''||strlen($bytes)>10*1024*1024)throw new RuntimeException('El snapshot de Protect no es una imagen válida.');
        return ['bytes'=>$bytes,'mime'=>$mime];
    }

    /** Un lector UniFi Access con cámara (G3 Pro, G6 Entry, Intercom) aparece en Protect como cámara. */
    public static function isAccessReader(array $camera): bool
    {
        $s=strtoupper(implode(' ',array_map(static fn($v)=>is_scalar($v)?(string)$v:'',[$camera['modelKey']??'',$camera['type']??'',$camera['marketName']??'',$camera['model']??''])));
        return (bool)preg_match('/UA[- ]?G[0-9]|READER|INTERCOM|ENTRY|UA-?PRO|DOORBELL/',$s);
    }

    public static function isOnline(array $camera): bool
    {
        $state=strtoupper(trim((string)($camera['state']??'')));return $state===''?!empty($camera['isConnected']):$state==='CONNECTED';
    }
}
