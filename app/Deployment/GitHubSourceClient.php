<?php
declare(strict_types=1);

/**
 * Cliente mínimo de la API REST de GitHub para que Property Hub Central lea su propio
 * código fuente (repositorio privado) con un token de solo lectura.
 *
 * Token recomendado: fine-grained, acceso a un solo repositorio, permiso "Contents: Read".
 */
final class GitHubSourceClient
{
    private string $apiBase;

    public function __construct(private string $repository,private string $token,?string $apiBase=null,private int $timeout=30)
    {
        $this->repository=self::normalizeRepository($repository);
        if(trim($this->token)==='')throw new InvalidArgumentException('Indique el token de GitHub.');
        $base=trim((string)($apiBase??env('PROPERTY_GITHUB_API_BASE','https://api.github.com')));
        if(!preg_match('#^https?://[^\s]+$#i',$base))throw new InvalidArgumentException('URL de API de GitHub no válida.');
        $this->apiBase=rtrim($base,'/');
    }

    /** Acepta owner/repo, URL https://github.com/owner/repo(.git) o git@github.com:owner/repo.git */
    public static function normalizeRepository(string $value): string
    {
        $v=trim($value);$v=preg_replace('#^(https?://)?(www\.)?github\.com[/:]#i','',$v)??$v;$v=preg_replace('#^git@github\.com:#i','',$v)??$v;$v=preg_replace('#\.git$#i','',$v)??$v;$v=trim($v,'/');
        if(!preg_match('#^[A-Za-z0-9_.-]{1,100}/[A-Za-z0-9_.-]{1,100}$#',$v))throw new InvalidArgumentException('Repositorio GitHub no válido. Use el formato propietario/repositorio.');
        return $v;
    }

    public function repository(): string{return $this->repository;}

    /** @return array{status:int,body:string,headers:array<string,string>} */
    private function send(string $path,string $accept='application/vnd.github+json',?string $saveTo=null,int $maxBytes=0): array
    {
        if(!extension_loaded('curl'))throw new RuntimeException('La extensión cURL es necesaria para consultar GitHub.');
        $url=$this->apiBase.'/'.ltrim($path,'/');$headers=[];$fh=null;
        $ch=curl_init($url);if($ch===false)throw new RuntimeException('No fue posible iniciar cURL.');
        $opts=[CURLOPT_RETURNTRANSFER=>$saveTo===null,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>5,CURLOPT_TIMEOUT=>$saveTo===null?$this->timeout:600,CURLOPT_CONNECTTIMEOUT=>15,
            // El token solo viaja al host de la API; en la redirección a codeload GitHub entrega una URL firmada temporal.
            CURLOPT_UNRESTRICTED_AUTH=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Accept: '.$accept,'Authorization: Bearer '.$this->token,'X-GitHub-Api-Version: 2022-11-28','User-Agent: PropertyHub-Central-Updater'],
            CURLOPT_HEADERFUNCTION=>static function($c,string $line) use (&$headers): int{$p=strpos($line,':');if($p!==false)$headers[strtolower(trim(substr($line,0,$p)))]=trim(substr($line,$p+1));return strlen($line);}];
        if($saveTo!==null){$fh=@fopen($saveTo,'wb');if($fh===false)throw new RuntimeException('No se pudo crear el archivo de descarga.');$opts[CURLOPT_FILE]=$fh;
            if($maxBytes>0){$opts[CURLOPT_NOPROGRESS]=false;$opts[CURLOPT_XFERINFOFUNCTION]=static fn($c,$dlTotal,$dl)=>$dl>$maxBytes?1:0;}}
        curl_setopt_array($ch,$opts);$body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$err=curl_error($ch);curl_close($ch);if($fh)fclose($fh);
        if($body===false){if($saveTo)@unlink($saveTo);throw new RuntimeException('GitHub no respondió: '.$err);}
        if($status===401)throw new RuntimeException('GitHub rechazó el token (401). Revise que no haya vencido.');
        if($status===403&&($headers['x-ratelimit-remaining']??'')==='0')throw new RuntimeException('Se agotó el límite de consultas a GitHub; intente más tarde.');
        if($status===404)throw new RuntimeException('GitHub no encontró '.$path.'. Verifique el repositorio y que el token tenga acceso a él (Contents: Read).');
        return ['status'=>$status,'body'=>$saveTo===null?(string)$body:'','headers'=>$headers];
    }

    private function json(string $path): array
    {
        $r=$this->send($path);if($r['status']<200||$r['status']>=300)throw new RuntimeException('GitHub respondió HTTP '.$r['status'].' en '.$path.'.');
        $d=json_decode($r['body'],true);if(!is_array($d))throw new RuntimeException('GitHub no devolvió JSON válido.');return $d;
    }

    /** @return array<string,mixed> */
    public function repositoryInfo(): array{$d=$this->json('repos/'.$this->repository);return ['full_name'=>(string)($d['full_name']??$this->repository),'private'=>!empty($d['private']),'default_branch'=>(string)($d['default_branch']??'main')];}

    /** Última versión publicada como GitHub Release (no borrador). @return array{ref:string,name:string,published_at:string,prerelease:bool}|null */
    public function latestRelease(bool $includePrerelease=false): ?array
    {
        foreach($this->json('repos/'.$this->repository.'/releases?per_page=20') as $r){
            if(!is_array($r)||!empty($r['draft']))continue;if(!$includePrerelease&&!empty($r['prerelease']))continue;$tag=trim((string)($r['tag_name']??''));if($tag==='')continue;
            return ['ref'=>$tag,'name'=>(string)($r['name']??$tag),'published_at'=>(string)($r['published_at']??''),'prerelease'=>!empty($r['prerelease'])];
        }
        return null;
    }

    /** SHA del commit al que apunta una rama o etiqueta. */
    public function commitSha(string $ref): string
    {
        $d=$this->json('repos/'.$this->repository.'/commits/'.rawurlencode($ref));$sha=(string)($d['sha']??'');
        if(!preg_match('/^[0-9a-f]{40}$/',$sha))throw new RuntimeException('GitHub no devolvió el commit de '.$ref.'.');return $sha;
    }

    /** Contenido crudo de un archivo en una referencia. */
    public function fileContents(string $path,string $ref): string
    {
        $r=$this->send('repos/'.$this->repository.'/contents/'.str_replace('%2F','/',rawurlencode(ltrim($path,'/'))).'?ref='.rawurlencode($ref),'application/vnd.github.raw');
        if($r['status']<200||$r['status']>=300)throw new RuntimeException('No se pudo leer '.$path.' en '.$ref.' (HTTP '.$r['status'].').');return $r['body'];
    }

    /** Descarga el código de una referencia (commit SHA recomendado) como ZIP. */
    public function downloadZipball(string $ref,string $destination,int $maxBytes=250*1024*1024): array
    {
        $r=$this->send('repos/'.$this->repository.'/zipball/'.rawurlencode($ref),'application/vnd.github+json',$destination,$maxBytes);
        if($r['status']<200||$r['status']>=300){@unlink($destination);throw new RuntimeException('GitHub no entregó el ZIP de '.$ref.' (HTTP '.$r['status'].').');}
        $size=(int)(filesize($destination)?:0);if($size<1024){@unlink($destination);throw new RuntimeException('El ZIP descargado de GitHub está vacío o incompleto.');}
        return ['bytes'=>$size,'sha256'=>(string)hash_file('sha256',$destination)];
    }
}
