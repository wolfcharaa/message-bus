---
doc_id: concepts.metadata-and-codecs
contract_revision: 5
---

# Metadata and codecs

Message metadata is separate from payload: the library owns identity, causality, and timestamps; the application owns only declared portable fields.

- The metadata schema rejects unknown, nested, and non-portable values.

- A durable payload stores canonical message name, version, codec ID, and exact bytes.

- Applications register one decoder for each retained version. An
  `UpcastingJsonMessageCodec` applies its list in the supplied order; it does
  not carry `from`/`to` metadata or prove chain continuity.

- Persisted codec ID and compatibility fingerprint are checked before decoder
  invocation. `php-native` requires an exact schema-2 source-derived passive
  graph fingerprint.

- `MessageCodecs::fromRegistry($registry)` creates the standard `json` and
  `php-native` encoder/decoder pairs for every compiled durable message. Pass
  concrete property-path mappings as its second argument only when a native
  graph contains an interface or abstract type.

- A custom codec ID or historical upcast chain remains application-owned:
  implement `MessageCodec::codecId()` and `compatibilityFingerprint()`, then
  construct `MessageCodecs` explicitly. The automatic factory fails before
  runtime and names the message class, wire name, version, and unsupported
  codec instead of silently selecting a fallback.

- `PayloadLimits` supplies opt-in maximum encoded bytes for encode/decode,
  JSON depth, and native `unserialize` depth. The byte limit runs before a
  custom decoder; parser-specific count/depth inside that codec remains
  application-owned. Zero byte/native limits preserve compatibility: no
  application byte limit and PHP's default `unserialize` depth. Choose a
  production limit from observed payload distribution. Built-in depth failures
  are reported as `PayloadDepthExceeded` with message/version/codec/limit and
  retain the low-level parser error as their cause.

The [codec guide](../guides/codecs-and-upcasters.md) contains complete custom
registration and negative verification.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
