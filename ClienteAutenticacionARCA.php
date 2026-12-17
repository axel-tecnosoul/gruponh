<?php
require_once __DIR__ . '/vendor/afip/Afip.php';

// Reutiliza tickets por certificado y serializa la renovación sin modificar el SDK.
class ClienteAutenticacionARCA extends Afip
{
    protected function solicitarTicket(string $servicio): bool
    {
        $archivo = $this->ServiceTAPath($servicio);
        $solicitud = $archivo . '.request';
        $firmado = $archivo . '.signed';
        try {
            $xml = new SimpleXMLElement('<loginTicketRequest version="1.0"><header/></loginTicketRequest>');
            $xml->header->addChild('uniqueId', (string)time());
            $xml->header->addChild('generationTime', date('c', time() - 600));
            $xml->header->addChild('expirationTime', date('c', time() + 600));
            $xml->addChild('service', $servicio);
            if (!$xml->asXML($solicitud)) {
                throw new RuntimeException('No se pudo guardar la solicitud de autenticación ARCA.');
            }
            if (!openssl_pkcs7_sign($solicitud, $firmado, 'file://' . $this->CERT,
                ['file://' . $this->PRIVATEKEY, $this->PASSPHRASE], [], !PKCS7_DETACHED)) {
                throw new RuntimeException('No se pudo firmar la solicitud ARCA. Solicite revisar el certificado y su clave.');
            }
            $contenido = file_get_contents($firmado);
            if ($contenido === false) {
                throw new RuntimeException('No se pudo leer la solicitud ARCA firmada.');
            }
            $partes = preg_split('/\r?\n\r?\n/', $contenido, 2);
            if (count($partes) !== 2 || trim($partes[1]) === '') {
                throw new RuntimeException('La solicitud ARCA firmada no tiene el formato esperado.');
            }
            $cliente = new SoapClient($this->WSAA_WSDL, [
                'soap_version' => SOAP_1_2,
                'location' => $this->WSAA_URL,
                'exceptions' => true,
                'connection_timeout' => 30,
            ]);
            $respuesta = $cliente->loginCms(['in0' => $partes[1]]);
            if (!isset($respuesta->loginCmsReturn) || !is_string($respuesta->loginCmsReturn)) {
                throw new RuntimeException('ARCA no devolvió el ticket de acceso esperado.');
            }
            if (file_put_contents($archivo, $respuesta->loginCmsReturn, LOCK_EX) === false) {
                throw new RuntimeException('No se pudo guardar la autorización ARCA. Solicite revisar los permisos de la carpeta de tickets.');
            }
            return true;
        } finally {
            foreach ([$solicitud, $firmado] as $temporal) {
                if (is_file($temporal) && !unlink($temporal)) {
                    throw new RuntimeException('No se pudo limpiar la solicitud temporal de autenticación ARCA.');
                }
            }
        }
    }

	public function GetServiceTA($service, $continue = TRUE)
	{
		if (!is_string($service) || !preg_match('/^[a-zA-Z0-9_]+$/D', $service)) {
			throw new RuntimeException('El servicio de autenticación ARCA no es válido.');
		}
		$archivo = $this->ServiceTAPath($service);
		$bloqueo = fopen($archivo . '.lock', 'c');
		if ($bloqueo === false) {
			throw new RuntimeException('No se pudo abrir el bloqueo de autorizaciones ARCA. Solicite revisar los permisos de la carpeta de tickets.');
		}
		try {
			if (!flock($bloqueo, LOCK_EX)) {
				throw new RuntimeException('No se pudo bloquear la autenticación ARCA. Guarde temporalmente y vuelva a intentar.');
			}
			// La lectura se repite dentro del bloqueo para reutilizar lo generado por otra petición.
			$ticket = $this->ReadServiceTA($service, 60);
			if ($ticket !== null) {
				return $ticket;
			}
			try {
				if (!$this->solicitarTicket($service)) {
					throw new RuntimeException('No se pudo generar la autorización ARCA. Solicite revisar el certificado, la clave y los permisos de la carpeta de tickets.');
				}
			} catch (Throwable $error) {
				// Si ARCA rechaza la renovación, solo se reutiliza un ticket que siga vigente.
				$ticket = $this->ReadServiceTA($service, 0);
				if ($ticket !== null) {
					return $ticket;
				}
				throw $error;
			}
			$ticket = $this->ReadServiceTA($service, 0);
			if ($ticket === null) {
				throw new RuntimeException('ARCA no devolvió una autorización vigente. Guarde temporalmente y solicite revisar la autenticación.');
			}
			return $ticket;
		} finally {
			flock($bloqueo, LOCK_UN);
			fclose($bloqueo);
		}
	}

	private function ServiceTAPath($service)
	{
		$identidad = $this->options['cache_id'] ?? $this->options['CUIT'];
		$sufijo = '';
		if ($this->options['production'] === TRUE) {
			$sufijo = '-production';
		}
		return $this->TA_FOLDER . 'TA-' . $identidad . '-' . $service . $sufijo . '.xml';
	}

	private function ReadServiceTA($service, $margen)
	{
		$archivo = $this->ServiceTAPath($service);
		if (!is_file($archivo)) {
			return null;
		}
		$contenido = file_get_contents($archivo);
		if ($contenido === false || trim($contenido) === '') {
			throw new RuntimeException('No se pudo leer el ticket ARCA guardado. Solicite revisar la carpeta de autorizaciones.');
		}
		$ticket = new SimpleXMLElement($contenido);
		if (!isset($ticket->header->expirationTime, $ticket->credentials->token, $ticket->credentials->sign)) {
			throw new RuntimeException('El ticket ARCA guardado está incompleto. Solicite revisar la carpeta de autorizaciones.');
		}
		if (new DateTimeImmutable((string)$ticket->header->expirationTime) <= new DateTimeImmutable('+' . (int)$margen . ' seconds')) {
			return null;
		}
		if ((string)$ticket->credentials->token === '' || (string)$ticket->credentials->sign === '') {
			return null;
		}
		return new TokenAuthorization($ticket->credentials->token, $ticket->credentials->sign);
	}

}
