<?php

final class FacturaCreditoARCA
{
    private const NS_SOAP = 'http://schemas.xmlsoap.org/soap/envelope/';
    private const NS_SERVICIO = 'http://ar.gob.afip.wsfecred/FECredService/';

    public static function solicitud(string $token, string $firma, string $emisor, string $receptor, string $fecha): string
    {
        $xml = new DOMDocument('1.0', 'UTF-8');
        $envelope = $xml->createElementNS(self::NS_SOAP, 'soapenv:Envelope');
        $xml->appendChild($envelope);
        $envelope->appendChild($xml->createElementNS(self::NS_SOAP, 'soapenv:Header'));
        $body = $envelope->appendChild($xml->createElementNS(self::NS_SOAP, 'soapenv:Body'));
        $solicitud = $body->appendChild($xml->createElementNS(self::NS_SERVICIO, 'ser:consultarMontoObligadoRecepcionRequest'));
        $auth = $solicitud->appendChild($xml->createElement('authRequest'));
        foreach (['token' => $token, 'sign' => $firma, 'cuitRepresentada' => $emisor] as $nombre => $valor) {
            $elemento = $auth->appendChild($xml->createElement($nombre));
            $elemento->appendChild($xml->createTextNode($valor));
        }
        foreach (['cuitConsultada' => $receptor, 'fechaEmision' => $fecha] as $nombre => $valor) {
            $elemento = $solicitud->appendChild($xml->createElement($nombre));
            $elemento->appendChild($xml->createTextNode($valor));
        }
        return $xml->saveXML();
    }

    public static function interpretar(string $respuesta): array
    {
        $xml = new DOMDocument();
        $errorAnterior = libxml_use_internal_errors(true);
        try {
            if (!$xml->loadXML($respuesta, LIBXML_NONET)) {
                throw new RuntimeException('WSFECRED devolvió una respuesta inválida.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($errorAnterior);
        }
        $xpath = new DOMXPath($xml);
        $xpath->registerNamespace('soap', self::NS_SOAP);
        $xpath->registerNamespace('fce', self::NS_SERVICIO);
        $fault = $xpath->query('/soap:Envelope/soap:Body/soap:Fault/faultstring');
        if ($fault->length > 0) {
            throw new RuntimeException('WSFECRED: ' . trim($fault->item(0)->textContent));
        }
        $nodos = $xpath->query('/soap:Envelope/soap:Body/fce:consultarMontoObligadoRecepcionResponse/consultarMontoObligadoRecepcionReturn');
        if ($nodos->length !== 1) {
            throw new RuntimeException('WSFECRED no devolvió el resultado esperado.');
        }
        $resultado = $nodos->item(0);
        $errores = [];
        $observaciones = [];
        foreach (['arrayErrores', 'arrayErroresFormato', 'arrayObservacion'] as $grupo) {
            foreach ($xpath->query('./' . $grupo . '/*', $resultado) as $registro) {
                $codigo = trim($xpath->evaluate('string(./codigo)', $registro));
                $descripcion = trim($xpath->evaluate('string(./descripcion)', $registro));
                $mensaje = trim($codigo . ' ' . $descripcion);
                if ($mensaje === '') {
                    $mensaje = 'WSFECRED informó un resultado sin detalle.';
                }
                if ($grupo === 'arrayObservacion') {
                    $observaciones[] = $mensaje;
                } else {
                    $errores[] = $mensaje;
                }
            }
        }
        if ($errores) {
            throw new RuntimeException('WSFECRED: ' . implode(' | ', $errores));
        }
        $obligado = strtoupper(trim($xpath->evaluate('string(./obligado)', $resultado)));
        if (!in_array($obligado, ['S', 'N'], true)) {
            throw new RuntimeException('WSFECRED no informó si el receptor está obligado.');
        }
        $monto = trim($xpath->evaluate('string(./montoDesde)', $resultado));
        if ($obligado === 'S' && (!preg_match('/^\d+(\.\d{1,2})?$/D', $monto) || (float)$monto < 0)) {
            throw new RuntimeException('WSFECRED no informó un monto válido para el receptor.');
        }
        return ['obligado' => $obligado === 'S', 'monto_desde' => $monto, 'observaciones' => $observaciones];
    }

    public static function consultar(object $cliente, string $emisor, string $receptor, string $fecha, bool $homologacion): array
    {
        $ticket = $cliente->GetServiceTA('wsfecred');
        if (empty($ticket->token) || empty($ticket->sign)) {
            throw new RuntimeException('WSFECRED no cuenta con una autorización vigente.');
        }
        $url = 'https://serviciosjava.afip.gob.ar/wsfecred/FECredService';
        if ($homologacion) {
            $url = 'https://fwshomo.afip.gob.ar/wsfecred/FECredService';
        }
        $soap = new SoapClient(null, [
            'location' => $url,
            'uri' => self::NS_SERVICIO,
            'soap_version' => SOAP_1_1,
            'exceptions' => true,
            'connection_timeout' => 15,
            'stream_context' => stream_context_create(['http' => ['timeout' => 20]]),
        ]);
        $solicitud = self::solicitud((string)$ticket->token, (string)$ticket->sign, $emisor, $receptor, $fecha);
        $respuesta = $soap->__doRequest($solicitud, $url, '', SOAP_1_1);
        if (!is_string($respuesta) || $respuesta === '') {
            throw new RuntimeException('WSFECRED no respondió a la consulta.');
        }
        return self::interpretar($respuesta);
    }
}
