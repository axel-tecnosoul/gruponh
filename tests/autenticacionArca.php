<?php
require_once __DIR__ . '/../ClienteAutenticacionARCA.php';
require_once __DIR__ . '/../FacturacionARCA.php';

class ClienteTicketSimulado extends ClienteAutenticacionARCA
{
    public bool $fallar = false;

    public function __construct(string $carpeta, string $cuit, string $identidad = 'certificado-prueba', bool $produccion = false)
    {
        $this->TA_FOLDER = $carpeta . DIRECTORY_SEPARATOR;
        $this->options = ['CUIT' => $cuit, 'cache_id' => $identidad, 'production' => $produccion];
    }

    protected function solicitarTicket(string $servicio): bool
    {
        if ($this->fallar) {
            throw new RuntimeException('coe.alreadyAuthenticated: El CEE ya posee un TA valido');
        }
        $contador = $this->TA_FOLDER . 'pedidos-' . $servicio;
        $cantidad = 0;
        if (is_file($contador)) {
            $cantidad = (int)file_get_contents($contador);
        }
        file_put_contents($contador, (string)($cantidad + 1));
        usleep(150000);
        $xml = '<loginTicketResponse><header><expirationTime>' . date('c', time() + 600)
            . '</expirationTime></header><credentials><token>simulado</token><sign>simulada</sign></credentials></loginTicketResponse>';
        $sufijo = '';
        if ($this->options['production']) {
            $sufijo = '-production';
        }
        file_put_contents($this->TA_FOLDER . 'TA-' . $this->options['cache_id'] . '-' . $servicio . $sufijo . '.xml', $xml);
        return true;
    }
}

if (($argv[1] ?? '') === 'trabajador') {
    (new ClienteTicketSimulado($argv[2], $argv[3]))->GetServiceTA('wsfex');
    exit;
}

function comprobarTicket(bool $correcto, string $mensaje): void
{
    if (!$correcto) {
        throw new RuntimeException($mensaje);
    }
}

$carpeta = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gruponh-prueba-ticket-' . bin2hex(random_bytes(5));
mkdir($carpeta, 0700);
try {
    $primero = new ClienteTicketSimulado($carpeta, 'empresa-1');
    $segundo = new ClienteTicketSimulado($carpeta, 'empresa-2');
    $primero->GetServiceTA('wsfe');
    $segundo->GetServiceTA('wsfe');
    comprobarTicket((int)file_get_contents($carpeta . '/pedidos-wsfe') === 1, 'No compartió el ticket vigente entre empresas del mismo certificado.');
    $procesos = [];
    for ($i = 0; $i < 3; $i++) {
        $procesos[] = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__, 'trabajador', $carpeta, 'empresa-' . $i], [], $pipes);
    }
    foreach ($procesos as $proceso) {
        comprobarTicket(is_resource($proceso) && proc_close($proceso) === 0, 'Falló una consulta concurrente simulada.');
    }
    comprobarTicket((int)file_get_contents($carpeta . '/pedidos-wsfex') === 1, 'Las consultas simultáneas solicitaron tickets duplicados.');
    (new ClienteTicketSimulado($carpeta, 'empresa-1', 'otro-certificado'))->GetServiceTA('wsfe');
    (new ClienteTicketSimulado($carpeta, 'empresa-1', 'certificado-prueba', true))->GetServiceTA('wsfe');
    comprobarTicket((int)file_get_contents($carpeta . '/pedidos-wsfe') === 3, 'Se compartieron tickets entre certificados o ambientes distintos.');
    $archivo = $carpeta . '/TA-certificado-prueba-wsfe.xml';
    $xml = new SimpleXMLElement(file_get_contents($archivo));
    $xml->header->expirationTime = date('c', time() - 60);
    $xml->asXML($archivo);
    $primero->fallar = true;
    $rechazado = false;
    try {
        $primero->GetServiceTA('wsfe');
    } catch (RuntimeException $error) {
        $rechazado = true;
        $mensaje = FacturacionARCA::mensajeErrorAccesoArca($error);
        comprobarTicket(str_contains($mensaje, 'temporalmente') && str_contains($mensaje, 'verificar') && str_contains($mensaje, 'soporte'), 'Faltan instrucciones para continuar.');
    }
    comprobarTicket($rechazado, 'Se aceptó un ticket vencido como autorización válida.');
    $primero->fallar = false;
    $primero->GetServiceTA('wsfe');
    comprobarTicket((int)file_get_contents($carpeta . '/pedidos-wsfe') === 4, 'No se liberó el bloqueo tras un error o no se renovó el ticket.');
    echo "OK: tickets compartidos, aislamiento, concurrencia, expiración y mensajes. Sin SQL ni conexiones a ARCA.\n";
} finally {
    foreach (glob($carpeta . '/*') as $archivoPrueba) {
        unlink($archivoPrueba);
    }
    rmdir($carpeta);
}
