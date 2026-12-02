<?php
declare(strict_types=1);

/**
 * Enruta una apertura remota hacia el fabricante que ejecuta la ruta primaria del acceso.
 * Antes de 0.14.66 todas las aperturas iban a ZKBio; ahora una misma instalación puede
 * tener puertas ZKBio y puertas UniFi Access, y la Property App no necesita saberlo.
 */
final class AccessOpenRouter
{
    /** Conectores con ejecutor de apertura remota contextual. */
    public const SUPPORTED_CONNECTORS=['zkteco','zkteco_biosecurity','unifi'];

    public function __construct(private PDO $pdo){}

    private function installationId(): int
    {
        $q=$this->pdo->prepare('SELECT id FROM bh_installations WHERE public_uuid=? LIMIT 1');$q->execute([(string)config('deployment.installation_uuid')]);$id=(int)$q->fetchColumn();
        if($id<1)throw new RuntimeException('Instalación Node no encontrada.');return $id;
    }

    public static function isSupported(string $connectorCode): bool
    {
        $code=strtolower(trim($connectorCode));return in_array($code,self::SUPPORTED_CONNECTORS,true)||DesiredConnectorPolicy::canonical($code)==='unifi'||DesiredConnectorPolicy::canonical($code)==='zkteco';
    }

    public function connectorCode(int $accessPointId): string
    {
        $q=$this->pdo->prepare("SELECT cd.code FROM bh_access_execution_paths ep JOIN bh_connector_instances ci ON ci.id=ep.connector_instance_id JOIN bh_connector_definitions cd ON cd.id=ci.connector_definition_id WHERE ep.installation_id=? AND ep.access_point_id=? AND ep.enabled=1 ORDER BY ep.is_primary DESC,ep.priority,ep.id LIMIT 1");
        $q->execute([$this->installationId(),$accessPointId]);$code=(string)($q->fetchColumn()?:'');
        if($code==='')throw new RuntimeException('Este acceso Property todavía no tiene una ruta de apertura operativa.');
        return DesiredConnectorPolicy::canonical($code);
    }

    public function requestRemoteOpen(int $accessPointId,?int $localUserId,?int $personId,?int $propertyId,string $source='property_app'): array
    {
        return match($this->connectorCode($accessPointId)){
            'unifi'=>(new UniFiAccessOperationalService($this->pdo))->requestRemoteOpen($accessPointId,$localUserId,$personId,$propertyId,$source),
            'zkteco'=>(new ZkBioOperationalService($this->pdo))->requestRemoteOpen($accessPointId,$localUserId,$personId,$propertyId,$source),
            default=>throw new RuntimeException('La ruta de apertura de este acceso no tiene un ejecutor remoto compatible.'),
        };
    }

    /** Estado de una apertura; es independiente del fabricante (bh_access_commands). */
    public function commandStatus(string $correlation,?int $localUserId=null,?int $personId=null): array
    {
        $q=$this->pdo->prepare("SELECT c.*,ap.name access_name FROM bh_access_commands c JOIN bh_access_points ap ON ap.id=c.access_point_id WHERE c.installation_id=? AND c.correlation_uuid=? LIMIT 1");
        $q->execute([$this->installationId(),$correlation]);$r=$q->fetch();if(!is_array($r))throw new RuntimeException('Solicitud de apertura no encontrada.');
        if($localUserId!==null&&(int)($r['actor_local_user_id']??0)!==$localUserId)throw new RuntimeException('La solicitud no pertenece a esta sesión.');
        if($personId!==null&&(int)($r['actor_person_id']??0)!==$personId)throw new RuntimeException('La solicitud no pertenece a esta persona.');
        return ['correlation_uuid'=>$correlation,'status'=>$r['status'],'access_name'=>$r['access_name'],'error'=>$r['error_text'],'requested_at'=>$r['requested_at'],'confirmed_at'=>$r['confirmed_at']];
    }
}
