<?php
declare(strict_types=1);

/**
 * Actualiza Property Hub Central desde su repositorio GitHub (reemplaza la subida por FTP).
 *
 * Cadena completa:  GitHub (main / Release) → Central (este actualizador) → Reparación y
 * migraciones → el Central publica el Core firmado → Nodes y Edge se actualizan desde el
 * Central como siempre. Los Node y Edge nunca hablan con GitHub.
 */
final class CentralGitHubUpdater
{
    public const MODES=['release','branch'];
    /** Rutas del repositorio que nunca se copian al servidor. */
    private const SKIP_PREFIXES=['.github/','.git/','storage/','resources/releases/'];
    private const SKIP_FILES=['.gitignore','.gitattributes','.env','.env.example','.editorconfig'];

    public function __construct(private PDO $pdo){}

    private function assertCentral(): void{if(!InstallationMode::isCentral())throw new RuntimeException('La actualización desde GitHub corresponde a Property Hub Central.');}

    private function installationId(): int
    {
        $q=$this->pdo->prepare('SELECT id FROM bh_installations WHERE public_uuid=? LIMIT 1');$q->execute([(string)config('deployment.installation_uuid')]);$id=(int)$q->fetchColumn();
        if($id>0)return $id;$id=(int)$this->pdo->query('SELECT id FROM bh_installations ORDER BY id LIMIT 1')->fetchColumn();if($id<1)throw new RuntimeException('Instalación Central no encontrada.');return $id;
    }

    /** @return array<string,mixed> */
    public function config(): array
    {
        $this->assertCentral();$q=$this->pdo->prepare('SELECT * FROM bh_central_github_sources WHERE installation_id=? LIMIT 1');$q->execute([$this->installationId()]);$r=$q->fetch();
        if(!is_array($r))return ['configured'=>false,'repository'=>'','mode'=>'branch','branch'=>'main','include_prerelease'=>false,'has_token'=>false,'token_masked'=>''];
        $secret=EdgeSecretStore::decrypt((string)($r['token_encrypted']??''));$token=trim((string)($secret['token']??''));
        return $r+['configured'=>$token!==''&&trim((string)$r['repository'])!=='','has_token'=>$token!=='','token_masked'=>$token===''?'':'••••••••'.substr($token,-4),'include_prerelease'=>!empty($r['include_prerelease'])];
    }

    public function save(array $data,?int $userId=null): void
    {
        $this->assertCentral();$cfg=$this->config();
        $repo=GitHubSourceClient::normalizeRepository((string)($data['repository']??''));
        $mode=in_array((string)($data['mode']??''),self::MODES,true)?(string)$data['mode']:'branch';
        $branch=trim((string)($data['branch']??'main'))?:'main';if(!preg_match('#^[A-Za-z0-9._/-]{1,120}$#',$branch)||str_contains($branch,'..'))throw new InvalidArgumentException('Nombre de rama no válido.');
        $token=trim((string)($data['token']??''));
        if($token===''){$old=EdgeSecretStore::decrypt((string)($cfg['token_encrypted']??''));$token=trim((string)($old['token']??''));}
        if($token==='')throw new InvalidArgumentException('Pegue el token de GitHub (solo lectura del repositorio).');
        if(preg_match('/\s/',$token)||strlen($token)>255)throw new InvalidArgumentException('El token de GitHub no tiene un formato válido.');
        $enc=EdgeSecretStore::encrypt(['token'=>$token]);$pre=!empty($data['include_prerelease'])?1:0;
        $this->pdo->prepare('INSERT INTO bh_central_github_sources (installation_id,repository,mode,branch,include_prerelease,token_encrypted,updated_by) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE repository=VALUES(repository),mode=VALUES(mode),branch=VALUES(branch),include_prerelease=VALUES(include_prerelease),token_encrypted=VALUES(token_encrypted),updated_by=VALUES(updated_by),last_error=NULL')
            ->execute([$this->installationId(),$repo,$mode,$branch,$pre,$enc,$userId]);
    }

    private function client(?array $cfg=null): GitHubSourceClient
    {
        $cfg??=$this->config();if(empty($cfg['configured']))throw new RuntimeException('Configure primero el repositorio y el token de GitHub.');
        $secret=EdgeSecretStore::decrypt((string)($cfg['token_encrypted']??''));return new GitHubSourceClient((string)$cfg['repository'],(string)($secret['token']??''));
    }

    /**
     * Consulta GitHub y compara con la versión instalada. No modifica el servidor.
     * @return array<string,mixed>
     */
    public function check(): array
    {
        $cfg=$this->config();$c=$this->client($cfg);$installed=(string)config('app.version','0.0.0');
        try{
            $info=$c->repositoryInfo();
            if(($cfg['mode']??'branch')==='release'){$rel=$c->latestRelease(!empty($cfg['include_prerelease']));if($rel===null)throw new RuntimeException('El repositorio no tiene Releases publicadas. Publique una Release o use el modo rama.');$ref=$rel['ref'];$label='Release '.$rel['name'];}
            else{$ref=(string)($cfg['branch']?:$info['default_branch']);$label='Rama '.$ref;}
            $sha=$c->commitSha($ref);
            $version=json_decode($c->fileContents('VERSION.json',$sha),true);$remote=is_array($version)?trim((string)($version['version']??'')):'';
            if($remote==='')throw new RuntimeException('VERSION.json no declara una versión en '.$ref.'.');
            $package=json_decode($c->fileContents('update-package.json',$sha),true);$roles=is_array($package)?array_map('strval',(array)($package['target_roles']??[])):[];
            $result=['ok'=>true,'repository'=>$info['full_name'],'private'=>$info['private'],'ref'=>$ref,'label'=>$label,'sha'=>$sha,'remote_version'=>$remote,'installed_version'=>$installed,
                'stage'=>is_array($version)?(string)($version['stage']??''):'','update_available'=>version_compare($remote,$installed,'>'),'targets_central'=>in_array('central',$roles,true)||in_array(InstallationMode::CENTRAL,$roles,true),'checked_at'=>date(DATE_ATOM)];
            $this->pdo->prepare('UPDATE bh_central_github_sources SET last_checked_at=NOW(),last_remote_ref=?,last_remote_sha=?,last_remote_version=?,last_error=NULL WHERE installation_id=?')->execute([$ref,$sha,$remote,$this->installationId()]);
            return $result;
        }catch(Throwable $e){$this->pdo->prepare('UPDATE bh_central_github_sources SET last_checked_at=NOW(),last_error=? WHERE installation_id=?')->execute([mb_substr($e->getMessage(),0,500),$this->installationId()]);throw $e;}
    }

    /**
     * Descarga el commit exacto revisado, lo extrae filtrado en staging y lo aplica con el
     * motor de actualización (punto de reversión + PRE_UPDATE). Las migraciones quedan para
     * la siguiente petición en Reparación y migraciones.
     * @return array<string,mixed>
     */
    public function install(string $expectedSha,?int $userId=null): array
    {
        $this->assertCentral();@set_time_limit(0);@ignore_user_abort(true);
        if(!class_exists('ZipArchive'))throw new RuntimeException('La extensión PHP ZIP es obligatoria.');
        $check=$this->check();
        if(!$check['update_available'])throw new RuntimeException('GitHub tiene la versión '.$check['remote_version'].' y el Central ya está en '.$check['installed_version'].'. No hay nada que instalar.');
        if(!$check['targets_central'])throw new RuntimeException('El update-package.json de GitHub no declara al Central como destino.');
        if($expectedSha!==''&&!hash_equals($expectedSha,(string)$check['sha']))throw new RuntimeException('El repositorio cambió desde la última consulta. Vuelva a buscar la versión antes de instalar.');
        $sha=(string)$check['sha'];$short=substr($sha,0,10);
        $dl=base_path('storage/updates/downloads');$stagingRoot=base_path('storage/updates/staging/github-'.$short.'-'.bin2hex(random_bytes(3)));
        foreach([$dl,dirname($stagingRoot)] as $d)if(!is_dir($d)&&!@mkdir($d,0775,true)&&!is_dir($d))throw new RuntimeException('No se pudo crear '.$d.'.');
        $zipPath=$dl.'/github-'.$short.'.zip';
        try{
            $download=$this->client()->downloadZipball($sha,$zipPath);
            $files=$this->extractFiltered($zipPath,$stagingRoot);
            $release=['release_code'=>'github-'.$check['remote_version'].'-'.substr($sha,0,7),'component_code'=>'property-hub-core','display_name'=>'2CAM Property Hub Core','version'=>(string)$check['remote_version'],
                'package_hash_sha256'=>(string)$download['sha256'],'signature'=>'github:'.$check['repository'].'@'.$sha,'source_ref'=>(string)$check['ref'],'source_sha'=>$sha];
            $result=(new UpdateManager($this->pdo))->applyCentralSourcePayload($stagingRoot,$release,$userId);
            $this->pdo->prepare('UPDATE bh_central_github_sources SET last_installed_at=NOW(),last_installed_sha=?,last_installed_version=?,last_error=NULL WHERE installation_id=?')->execute([$sha,$check['remote_version'],$this->installationId()]);
            return $result+['source'=>$check,'download'=>$download,'extracted_files'=>$files];
        }catch(Throwable $e){
            $this->pdo->prepare('UPDATE bh_central_github_sources SET last_error=? WHERE installation_id=?')->execute([mb_substr($e->getMessage(),0,500),$this->installationId()]);throw $e;
        }finally{self::removeTree($stagingRoot);@unlink($zipPath);}
    }

    /** Extrae el zipball de GitHub quitando la carpeta raíz y las rutas que no se despliegan. */
    private function extractFiltered(string $zipPath,string $dest): int
    {
        $zip=new ZipArchive();if($zip->open($zipPath)!==true)throw new RuntimeException('El ZIP de GitHub no es válido.');
        if(!is_dir($dest)&&!@mkdir($dest,0775,true))throw new RuntimeException('No se pudo crear el staging.');
        $count=0;$total=0;
        try{
            if($zip->numFiles>30000)throw new RuntimeException('El ZIP de GitHub contiene demasiados archivos.');
            for($i=0;$i<$zip->numFiles;$i++){
                $stat=$zip->statIndex($i);if(!is_array($stat))continue;$name=str_replace('\\','/',(string)$stat['name']);
                if($name===''||str_ends_with($name,'/'))continue;
                $parts=explode('/',$name);if(count($parts)<2)continue;array_shift($parts);$rel=implode('/',$parts);
                if($rel===''||str_starts_with($rel,'/')||preg_match('#(^|/)\.\.(/|$)#',$rel)||str_contains($rel,"\0"))throw new RuntimeException('El ZIP de GitHub contiene una ruta insegura: '.$name);
                if(self::skipped($rel))continue;
                // Los enlaces simbólicos no se despliegan (atributo externo Unix 0120000).
                $mode=0;$attr=0;if($zip->getExternalAttributesIndex($i,$mode,$attr)&&$mode===ZipArchive::OPSYS_UNIX&&((($attr>>16)&0170000)===0120000))continue;
                $total+=(int)$stat['size'];if($total>400*1024*1024)throw new RuntimeException('El código descargado excede el tamaño permitido.');
                $target=$dest.'/'.$rel;$dir=dirname($target);if(!is_dir($dir)&&!@mkdir($dir,0775,true)&&!is_dir($dir))throw new RuntimeException('No se pudo crear '.$dir.'.');
                $in=$zip->getStream((string)$stat['name']);if($in===false)throw new RuntimeException('No se pudo leer '.$rel.' del ZIP.');
                $out=@fopen($target,'wb');if($out===false){fclose($in);throw new RuntimeException('No se pudo escribir '.$rel.'.');}
                stream_copy_to_stream($in,$out);fclose($in);fclose($out);$count++;
            }
        }finally{$zip->close();}
        if(!is_file($dest.'/update-package.json')||!is_file($dest.'/VERSION.json'))throw new RuntimeException('El código de GitHub no contiene update-package.json y VERSION.json en la raíz.');
        return $count;
    }

    private static function skipped(string $rel): bool
    {
        $l=strtolower($rel);if(in_array($l,self::SKIP_FILES,true))return true;
        foreach(self::SKIP_PREFIXES as $p)if(str_starts_with($l,$p))return true;
        return str_starts_with(basename($l),'.env');
    }

    private static function removeTree(string $dir): void
    {
        if(!is_dir($dir))return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($it as $f){$f->isDir()?@rmdir($f->getPathname()):@unlink($f->getPathname());}@rmdir($dir);
    }
}
