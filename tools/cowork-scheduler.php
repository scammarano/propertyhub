<?php
declare(strict_types=1);
/**
 * Programador del módulo Cowork (ejecutar cada 5 minutos con cron en el Property Node):
 *   crontab: cada 5 minutos -> php /ruta/tools/cowork-scheduler.php
 * - Una vez al día: revisa los accesos UniFi de los miembros (altas de contratos que
 *   empiezan y bajas de contratos vencidos) y acredita las horas de sala del mes.
 */
require dirname(__DIR__).'/app/bootstrap.php';
if (!InstallationMode::isNode() || !NodeEdition::isCowork()) { echo "Omitido: no es un Property Node Cowork.\n"; exit(0); }
$pdo = Connection::pdo();
$lock = fopen(base_path('storage/cowork-scheduler.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "Ya hay una ejecución en curso.\n"; exit(0); }
$stateFile = base_path('storage/cowork-scheduler.json');
$state = is_file($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$report = ['at' => date(DATE_ATOM)];
try {
    if (($state['daily'] ?? '') !== date('Y-m-d')) {
        $cowork = new CoworkService($pdo);
        $report['room_hours_granted'] = $cowork->grantMonthlyAllowances(date('Y-m'));
        $report['access'] = (new CoworkAccessService($pdo))->syncAll();
        $state['daily'] = date('Y-m-d');
    }
    if (class_exists('CoworkMessagingService')) $report['messages'] = (new CoworkMessagingService($pdo))->runScheduler();
} catch (Throwable $e) {
    $report['error'] = $e->getMessage();
    ErrorReporter::report($e, ['operation' => 'cowork_scheduler']);
}
file_put_contents($stateFile, json_encode($state));
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
