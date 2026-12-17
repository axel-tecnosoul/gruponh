<?php
define('CONFIGURACION_ENTORNO', [
    'APP_ENV' => 'development',
    'FACTURACION_ARCA_HABILITADA' => '1',
    'ARCA_HOMOLOGACION' => '1',
    'ARCA_CUIT_HOMOLOGACION' => '20351290340',
    'ARCA_CERT_HOMOLOGACION' => 'certificado-simulado.crt',
    'VALOR_CERO_SIMULADO' => '0',
]);
require_once __DIR__ . '/../FacturacionARCA.php';

// Simula la modificación del entorno del proceso mientras sigue activa la petición.
putenv('FACTURACION_ARCA_HABILITADA=0');
putenv('ARCA_HOMOLOGACION=0');
putenv('APP_ENV=production');
putenv('ARCA_CERT_HOMOLOGACION=otra-ruta.crt');
putenv('VARIABLE_EXTERNA_SIMULADA=valor-externo');

if (!FacturacionARCA::habilitada()
    || obtenerVariableEntorno('ARCA_HOMOLOGACION') !== '1'
    || obtenerVariableEntorno('ARCA_CERT_HOMOLOGACION') !== 'certificado-simulado.crt'
    || obtenerVariableEntorno('VALOR_CERO_SIMULADO') !== '0'
    || obtenerVariableEntorno('VARIABLE_EXTERNA_SIMULADA') !== 'valor-externo') {
    throw new RuntimeException('La configuración local cambió al modificarse el entorno del proceso.');
}
$modo = new ReflectionMethod(FacturacionARCA::class, 'homologacion');
$cuit = new ReflectionMethod(FacturacionARCA::class, 'cuitDesarrolloForzado');
if ($modo->invoke(null) !== 1 || $cuit->invoke(null) !== '20351290340') {
    throw new RuntimeException('El ambiente o el CUIT de pruebas cambiaron durante la petición.');
}
echo "OK: configuracion local estable, ambiente, CUIT, certificado y variables externas. Sin SQL ni conexiones a ARCA.\n";
