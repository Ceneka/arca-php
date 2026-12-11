# arca-php

A framework-agnostic PHP client for **ARCA** (formerly AFIP), the Argentine
tax authority: it handles the WSAA login, the WSFEv1 voucher web service and
the taxpayer lookup (padrón), so any PHP application can issue electronic
vouchers (Factura, Nota de Débito, Nota de Crédito, letters A, B and C) and
read taxpayer data without pulling in a framework.

- WSAA access tickets, cached and renewed under a lock.
- WSFEv1: health check, last authorized number, CAE requests, voucher queries
  and points of sale.
- Padrón: constancia de inscripción (`ws_sr_constancia_inscripcion`) completed
  with `ws_sr_padron_a13` when it lacks name or address, plus the IVA condition
  needed by `CondicionIVAReceptorId`.
- Certificate onboarding helpers: key generation, CSR, certificate validation.
- RG 4892 QR payload.
- Every SOAP exchange can be recorded, with `Token`/`Sign`/CMS redacted.
- Fakes for your own test suite.

The client does **not** build the FECAEDetRequest from your domain model, does
not store documents and does not generate PDFs: those stay in your application.
It is the transport and the ARCA rules around it.

## Requirements

- PHP 8.2 or newer.
- `ext-soap`, `ext-openssl` and `ext-simplexml`.
- A certificate and private key issued by ARCA for the CUIT that will issue
  the vouchers, with the WSAA services delegated (WSFEv1 and, for the taxpayer
  lookup, `ws_sr_constancia_inscripcion` and `ws_sr_padron_a13`).

## Installation

```bash
composer require ceneka/arca-php
```

## Quick start

### 1. Onboard the certificate

The private key is generated on your host and never leaves it. Send only the
CSR to ARCA (through the ARCA portal, "Administración de Certificados
Digitales"); when ARCA returns the signed certificate, store it next to the
key.

```php
use Ceneka\Arca\Certificates;

$privateKey = Certificates::generatePrivateKey(); // RSA 2048, PEM
$csr = Certificates::certificateRequest(
    privateKey: $privateKey,
    cuit: '30712345671',
    organizationName: 'ACME S.A.',
    alias: 'acme-homo',
);

file_put_contents('/secure/acme.csr', $csr);
// Upload acme.csr to ARCA and keep the signed certificate it returns.
```

Then check the pair before using it (readable PEMs, key and certificate match,
the CUIT is the expected one and it is not expired):

```php
use Ceneka\Arca\Certificates;
use Ceneka\Arca\Exceptions\InvalidCertificateException;

try {
    $info = Certificates::validate($certificate, $privateKey, '30712345671');
} catch (InvalidCertificateException $e) {
    // $e->field is "certificate", "private_key" or "csr".
    throw $e;
}

$info->cuit;        // "30712345671"
$info->expiresAt;   // DateTimeImmutable
$info->subjectName();
```

Store the key and certificate encrypted at rest (for example with your
framework's encrypted casts); they authorize voucher issuance.

### 2. Build the client

One `ArcaClient` works for one identity: a CUIT, its certificate and key, in
one environment.

```php
use Ceneka\Arca\ArcaClient;
use Ceneka\Arca\ArcaOptions;
use Ceneka\Arca\Environment;
use Ceneka\Arca\Identity;
use Ceneka\Arca\Tickets\FileLock;
use Ceneka\Arca\Tickets\FileTicketStore;

$identity = new Identity(
    cuit: '30712345671',
    certificate: $certificate,
    privateKey: $privateKey,
    environment: Environment::Testing, // Environment::Production when ready
);

$arca = ArcaClient::create(
    $identity,
    options: new ArcaOptions(),
    ticketStore: new FileTicketStore(__DIR__.'/var/arca/tickets'),
    lock: new FileLock(__DIR__.'/var/arca/locks'),
    cache: $psr16Cache,   // optional, caches found taxpayers
    logger: $psr3Logger,  // optional PSR-3 logger
);
```

`Environment` carries the official endpoints (`afip.gov.ar` hosts, testing and
production). `ArcaOptions` can override endpoints, WSDL paths, timeouts, the
TLS cipher list and the ticket refresh margin.

### 3. Health check, numbering and vouchers

```php
$servers = $arca->dummy(); // AppServer, DbServer, AuthServer; no certificate needed

$last = $arca->lastAuthorized(3, 11); // point of sale 3, CbteTipo 11 (Factura C)
$number = $last + 1;

$result = $arca->requestCae(3, 11, [
    'Concepto' => 1,
    'DocTipo' => 99,
    'DocNro' => 0,
    'CbteDesde' => $number,
    'CbteHasta' => $number,
    'CbteFch' => '20261211', // Ymd
    'ImpTotal' => 150000.00,
    'ImpTotConc' => 0.00,
    'ImpNeto' => 150000.00,
    'ImpOpEx' => 0.00,
    'ImpTrib' => 0.00,
    'ImpIVA' => 0.00,
    'MonId' => 'PES',
    'MonCotiz' => 1.00,
    'CondicionIVAReceptorId' => 5, // Consumidor Final
]);

if ($result->isAuthorized()) {
    $result->cae;           // "76470123456789"
    $result->caeExpiresOn;  // "2026-12-21"
} else {
    $result->observations;  // per-voucher observations
    $result->errors;        // request-level errors
    $result->isRetryable(); // whether ARCA did not process the request
}
```

That is a **class C** voucher: class C has no VAT breakdown, so the whole
amount goes in `ImpNeto`. Class A/B put exempt amounts in `ImpOpEx` and the
taxed base in `ImpNeto` plus `Iva`. The SDK does not map your amounts; build
the detail according to the letter.

`requestCae` and the query methods accept an optional metadata array that
travels to the call recorder (for example `['issuer_id' => 7, 'document_id' => 42]`).

### 4. Query a voucher (reconciliation)

```php
$voucher = $arca->consult(3, 11, $number); // null when ARCA has no record (error 602)

if ($voucher !== null) {
    $voucher->cae;
    $voucher->date;   // Y-m-d
    $voucher->total;  // "150000.00"
    $voucher->result; // "A" when authorized
}
```

### 5. Look up a taxpayer

```php
$taxpayer = $arca->taxpayer('20123456786');

if ($taxpayer !== null) {
    $taxpayer->name;
    $taxpayer->address;
    $taxpayer->personType;      // "FISICA" or "JURIDICA"
    $taxpayer->vatCondition;    // ?ReceptorVatCondition, ready for CondicionIVAReceptorId
    $taxpayer->monotributoCategory;
    $taxpayer->constanciaErrors; // why a constancia could not be issued in full
}
```

The constancia is the source. When it lacks name or address, the client asks
`ws_sr_padron_a13` and completes it. If that second read fails, the constancia
answer is returned as is (and the result is not cached, so the next call tries
again). Found taxpayers are cached per identity and CUIT; a missing one is not.
Nothing about another certificate's taxpayer is shared: the cache key includes
the identity key.

### 6. QR code (RG 4892)

```php
use Ceneka\Arca\Enums\DocumentType;
use Ceneka\Arca\Qr\QrPayload;

$qr = new QrPayload(
    issuedOn: new DateTimeImmutable('2026-12-11'),
    issuerCuit: '30712345671',
    pointOfSale: 3,
    voucherType: 11,
    number: $number,
    total: $voucher?->total ?? '150000.00',
    cae: (string) $result->cae,
    documentType: DocumentType::Cuit, // null or ConsumidorFinal leaves the receptor out
    documentNumber: '20123456786',
);

$payload = $qr->toArray(); // ordered as the RG defines
$url = $qr->url();         // https://www.arca.gob.ar/fe/qr/?p=<base64 json>
```

The SDK returns the payload and URL, not an image: render the QR with any
library (chillerlan/php-qrcode, endroid/qr-code…).

## Rules that matter

### A transport failure in `requestCae` is not a rejection

If `requestCae` throws `ArcaTransportException`, **ARCA may have authorized the
voucher**. Never send the same `FECAESolicitar` again blindly: it could
duplicate a voucher. Only `FECompConsultar` decides.

```php
try {
    $result = $arca->requestCae($pointOfSale, 11, $detail);
} catch (ArcaTransportException $e) {
    $voucher = $arca->consult($pointOfSale, 11, $number);

    if ($voucher === null) {
        // ARCA has no record of the number: it was not authorized.
        // Send it again later, with a reconciliation/queue strategy.
    } else {
        // It was authorized (or rejected): use $voucher->cae / $voucher->result.
    }
}
```

The only automatic retry in the client is the WSAA ticket: when ARCA rejects
the ticket (error 600), the call was not processed, so the ticket is dropped
and the same request is sent once more. WSFEv1 is not retried again.

Keep the "one request in flight per sequence" rule in your application too:
before issuing on an issuer + point of sale + voucher type, make sure no
request for that sequence is unresolved.

### `CondicionIVAReceptorId` is mandatory

Since 2026-12-01 every voucher must carry `CondicionIVAReceptorId`
(RG 5616/2024). The enum `Ceneka\Arca\Enums\ReceptorVatCondition` has the
codes and the allowed letters; `Taxpayer::$vatCondition` gives you the value
from the padrón when it is known.

```php
$condition = $taxpayer?->vatCondition ?? ReceptorVatCondition::ConsumidorFinal;
```

### Use the `afip.gov.ar` hosts and keep TLS verification

The production and testing hosts are still on `afip.gov.ar`: the
`arca.gob.ar` names resolve but present the certificates of the old hosts, so
peer verification fails. The package pins those endpoints and keeps
`verify_peer`/`verify_peer_name` on.

Production WSFEv1 negotiates a 1024-bit DHE key that OpenSSL 3 rejects
("dh key too small"). The client restricts the handshake to ECDHE suites
instead of lowering the security level:

```
ECDHE-RSA-AES256-GCM-SHA384:ECDHE-RSA-AES128-GCM-SHA256
```

Override it with `ArcaOptions::$sslCiphers` only if ARCA changes its TLS setup.

### Authorized vouchers are immutable

Corrections are credit notes, never edits. The SDK gives you the operations;
document lifecycle belongs to your application.

## Tickets and locks in multi-process deployments

A WSAA ticket lasts about twelve hours, and WSAA refuses to issue a new one
while a valid ticket exists. The ticket must be shared by every process that
issues vouchers:

- `InMemoryTicketStore` + `NullLock` are for a single process (CLI scripts,
  tests).
- `FileTicketStore` + `FileLock` work across processes on **one** machine
  (PHP-FPM, queue workers, cron). The store keeps one file per identity and
  service, mode `0600`, in a directory created `0700`. The file contains the
  token and the sign: treat it like the private key.
- In a multi-host deployment, implement `TicketStore` and `Lock` on shared
  storage (database, Redis with a distributed lock, etc.).

`TicketManager` re-checks the store inside the lock, so a process that waited
does not log in again; and when WSAA answers "already authenticated" while the
stored ticket is still valid, it reuses it.

`Identity::$key` is the identity of the ticket: it defaults to
`"{environment}:{cuit}"` and can be set to the id your application uses (for
example the issuer id in your database).

## Recording calls

Pass a `CallRecorder` to keep every SOAP exchange as evidence. The request and
response in the `CallRecord` are already redacted by `Soap\Redactor` (Token,
Sign and the WSAA CMS), so a recorder can persist them without leaking
credentials. A recorder failure never breaks an ARCA call: the gateway catches
it and logs a warning when a PSR-3 logger is available.

```php
use Ceneka\Arca\Contracts\CallRecorder;
use Ceneka\Arca\Recording\CallRecord;
use Ceneka\Arca\CallContext;

final class DatabaseCallRecorder implements CallRecorder
{
    public function record(CallContext $context, CallRecord $record): void
    {
        // $context->metadata has what your application passed to each method.
        // $record->service, ->operation, ->outcome, ->request, ->response,
        // ->error, ->durationMs
    }
}
```

`NullCallRecorder` (default) keeps nothing; `InMemoryCallRecorder` keeps the
records in memory and is handy in tests.

## Testing

The package ships fakes, in `Ceneka\Arca\Testing`:

```php
use Ceneka\Arca\Testing\FakePadron;
use Ceneka\Arca\Testing\FakeWsaa;
use Ceneka\Arca\Testing\FakeWsfe;

$wsfe = new FakeWsfe();
$wsfe->issueElsewhere(3, 11);                  // a voucher issued from ARCA's portal
$wsfe->script('timeout');                      // next request fails in transit
$wsfe->script('authorize_then_timeout');       // authorizes, then the answer is lost
$wsfe->script(['reject', 10018, 'Message']);   // voucher rejection with an observation
$wsfe->script(['error', 600, 'Token expirado']); // request-level error
$wsfe->scriptQuery('expired_token');           // next query gets error 600
$wsfe->requests;                               // what was sent

$wsaa = new FakeWsaa();
$wsaa->script('already_authenticated');
$wsaa->logins;

$padron = new FakePadron();
$padron->put($taxpayer);
$padron->putPersona($persona);
$padron->script('not_found');
$padron->scriptA13('timeout');

$pair = \Ceneka\Arca\Testing\TestCertificate::for('30712345671'); // key + certificate
```

Build a client with them by injecting the gateways:

```php
use Ceneka\Arca\ArcaClient;
use Ceneka\Arca\Tickets\InMemoryTicketStore;
use Ceneka\Arca\Tickets\NullLock;
use Ceneka\Arca\Tickets\TicketManager;

$client = new ArcaClient(
    $identity,
    $wsfe,
    $padron,
    new TicketManager($wsaa, new InMemoryTicketStore(), new NullLock(), new ArcaOptions()),
);
```

## Integration tests against homologación

The test suite that talks to ARCA is in the `integration` group and is excluded
by default. The WSFEv1 health check runs with just network access; everything
else needs a certificate delegated to the services:

```bash
ARCA_TEST_CUIT=30712345671 \
ARCA_TEST_CERT="$(base64 -w0 certificate.pem)" \
ARCA_TEST_KEY="$(base64 -w0 private-key.pem)" \
ARCA_TEST_POINT_OF_SALE=1 \
vendor/bin/phpunit --group integration
```

`ARCA_TEST_CERT` and `ARCA_TEST_KEY` accept the PEM content or its base64 (the
`\n` escapes of a one-line secret are understood too). The tests reuse tickets
in the system temporary directory, so repeated runs do not hammer WSAA. To
issue (and immediately query) a real class C voucher in homologación, also set
`ARCA_TEST_ISSUE=1`.

## Development

```bash
composer install
vendor/bin/phpunit                 # unit tests, no network
vendor/bin/phpstan analyse
vendor/bin/php-cs-fixer fix --dry-run --diff
```

## License

MIT © 2026 Ceneka. See [LICENSE](LICENSE).
