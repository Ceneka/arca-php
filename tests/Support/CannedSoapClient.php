<?php

namespace Ceneka\Arca\Tests\Support;

use SoapClient;

/**
 * A SoapClient that answers with a canned body instead of calling ARCA. It
 * builds the envelope for the SOAP version the client negotiated, so the real
 * WSDLs, serialization and parsing are exercised.
 */
final class CannedSoapClient extends SoapClient
{
    public string $lastRequest = '';

    public ?string $lastResponse = null;

    private string $body = '';

    public function answer(string $body): void
    {
        $this->body = $body;
    }

    public function fault(string $code, string $message): void
    {
        $this->body = "<soap:Fault><faultcode>{$code}</faultcode><faultstring>{$message}</faultstring></soap:Fault>";
    }

    public function __doRequest(string $request, string $location, string $action, int $version, bool $oneWay = false, ?string $uriParserClass = null): string
    {
        $this->lastRequest = $request;
        $envelope = $version === SOAP_1_2
            ? 'http://www.w3.org/2003/05/soap-envelope'
            : 'http://schemas.xmlsoap.org/soap/envelope/';

        return $this->lastResponse = '<?xml version="1.0" encoding="utf-8"?>'
            .'<soap:Envelope xmlns:soap="'.$envelope.'" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">'
            .'<soap:Body>'.$this->body.'</soap:Body></soap:Envelope>';
    }
}
