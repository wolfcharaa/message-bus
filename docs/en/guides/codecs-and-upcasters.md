---
doc_id: guides.codecs-and-upcasters
contract_revision: 2
---

# Codecs and upcasters

A codec owns the exact bytes and compatibility identity of one persisted
payload version. `MessageCodecs` is the durable boundary: it selects a decoder
by message name and version, then verifies the stored codec ID and compatibility
fingerprint before passing bytes to that decoder.

- Use `MessageCodecs::fromRegistry()` for current JSON and bounded PHP-native
  messages. Every `MessageCodec` exposes `codecId()` and
  `compatibilityFingerprint()`; a custom implementation must return the same
  codec ID declared by `#[Payload]`. Its fingerprint must be `null` when no
  additional graph is persisted, or a lowercase SHA-256 digest otherwise.

- A mismatch throws `PayloadCodecMismatch` or
  `PayloadObjectGraphMismatch` before decoder code runs. A worker records this
  as terminal incompatible `MBD101`; the handler is not invoked. The exception
  identifies message name, stored version, codec and expected/actual
  fingerprint without including payload bytes.

- Register a distinct decoder for every retained name/version. For example,
  `examples/support.php` registers an `UpcastingJsonMessageCodec` for version 1
  and decodes an `EncodedPayload` through `MessageCodecs`. The upcaster list is
  application-ordered: the library does not infer or validate `from`/`to`
  versions. Before changing that list or removing an upcaster, prove that no
  retained record requires it.

- The built-in PHP-native graph is an allowlist and compatibility boundary for
  trusted internal persistence, not a safe public-input format. Its schema-2
  fingerprint includes class metadata, property declaring class, visibility,
  readonly state, nullable type, default and concrete implementations. Classes
  using `Serializable`, `__serialize`, `__unserialize`, `__sleep`, `__wakeup`
  or `__destruct` are rejected; use JSON or an application-owned custom codec.

- Schema-2 native fingerprints intentionally differ from beta.5 fingerprints.
  Drain or explicitly migrate retained beta.5 PHP-native rows before enabling
  the new decoder. Missing or legacy fingerprints fail closed; there is no
  silent compatibility fallback.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
