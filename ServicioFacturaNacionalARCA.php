<?php

require_once __DIR__ . '/vendor/afip/Class/ElectronicBilling.php';

final class ServicioFacturaNacionalARCA extends ElectronicBilling
{
    public $soap_client;

    public function ExecuteRequest($operation, $params = [])
    {
        if ($operation !== 'FECAESolicitar') {
            $resultado = parent::ExecuteRequest($operation, $params);
            if ($operation === 'FECompConsultar' && !isset($resultado->ResultGet)) {
                throw new RuntimeException('La consulta de ARCA devolvió una respuesta incompleta.');
            }
            return $resultado;
        }
        // El SDK convierte los rechazos y los errores de servicio en la misma excepción.
        $ta = $this->afip->GetServiceTA('wsfe');
        $params['Auth'] = ['Token' => $ta->token, 'Sign' => $ta->sign, 'Cuit' => $this->afip->CUIT];
        $respuesta = AfipWebService::ExecuteRequest($operation, $params);
        if (!isset($respuesta->FECAESolicitarResult)) {
            throw new RuntimeException('ARCA no confirmó el resultado del envío.');
        }
        return $respuesta->FECAESolicitarResult;
    }
}
