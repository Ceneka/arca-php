# Changelog

All notable changes to `ceneka/arca-php` are documented here. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this
package adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.1] - 2026-12-22

### Fixed

- `consult` no longer reads an empty or incomplete `ResultGet` as a different
  voucher, which made callers release a number ARCA may have authorized and
  issue the voucher twice. It throws `ArcaTransportException`; only error 602
  means "not found".
- `requestCae` throws `ArcaTransportException` (outcome unknown) for an answer
  without a result, or authorized without a CAE, instead of returning it as a
  rejection.
- `lastAuthorized` throws when the answer has no number, instead of returning 0.
- WSAA logins carry the metadata of the call that needed them, so recorders can
  tell which identity they belong to.

## [0.1.0] - 2026-12-11

### Added

- ARCA environments (testing and production) with the official WSAA, WSFEv1
  and padrón endpoints.
- `ArcaClient`: `dummy`, `lastAuthorized`, `requestCae`, `consult`,
  `pointsOfSale` and `taxpayer`, with one automatic retry when WSAA rejects the
  access ticket (error 600).
- WSAA: login ticket request (TRA) building and CMS signing, access ticket
  parsing, ticket reuse and renewal under a lock.
- Ticket stores and locks: in-memory and file-backed (flock) implementations,
  plus the `TicketStore` and `Lock` contracts for shared storage.
- WSFEv1 gateway and padrón gateway over SOAP, with the ECDHE cipher
  restriction production needs and peer verification kept on.
- Taxpayer lookup: constancia completed with `ws_sr_padron_a13`, IVA condition
  mapping and optional PSR-16 caching.
- Call recording with `CallRecorder`, `CallRecord`, redaction of Token, Sign
  and CMS, and in-memory/null implementations.
- ARCA enums: `Letter`, `VoucherType` (CbteTipo), `DocumentType` (DocTipo),
  `ReceptorVatCondition`, `VatRate` and `Concept`.
- Certificate onboarding: RSA key generation, CSR, pair validation and
  certificate parsing.
- RG 4892 QR payload and URL.
- Testing fakes: `FakeWsaa`, `FakeWsfe`, `FakePadron` and `TestCertificate`.
- Integration test suite against ARCA homologación, excluded by default.
