---
doc_id: guides.codecs-and-upcasters
contract_revision: 4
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
  `PayloadObjectGraphMismatch` before decoder code runs. A configured byte
  boundary throws `PayloadSizeExceeded`; built-in JSON/PHP-native depth
  boundaries throw `PayloadDepthExceeded`. A worker records every one as
  terminal incompatible `MBD101`; the handler is not invoked. These exceptions
  identify the persisted message name, version, codec and violated boundary
  without including payload bytes. A depth failure keeps the original
  `JsonException` or native parser `ErrorException` in its previous-exception
  chain; native parser warnings do not escape into the host error handler.

- Register a distinct decoder for every retained name/version. For example,
  [`examples/codec-upcast/run.php`](../../../examples/codec-upcast/run.php)
  registers an `UpcastingJsonMessageCodec` for version 1 and decodes an
  `EncodedPayload` through `MessageCodecs`. The upcaster list is
  application-ordered: the library does not infer or validate `from`/`to`
  versions. Before changing that list or removing an upcaster, prove that no
  retained record requires it.

## Complete custom codec path

Use a custom codec only when JSON and passive PHP-native do not fit. One object
implements encode/decode for one version and exposes the persisted ID plus a
stable fingerprint for its own structural contract:

```php
use Wolfcharaa\MessageBus\Attribute\MessageName;
use Wolfcharaa\MessageBus\Attribute\Payload;
use Wolfcharaa\MessageBus\Codec\MessageCodecs;
use Wolfcharaa\MessageBus\Codec\MessageCodec;
use Wolfcharaa\MessageBus\Codec\PayloadLimits;
use Wolfcharaa\MessageBus\Contract\Command;
use Wolfcharaa\MessageBus\Contract\Message;

#[MessageName('customer.import')]
#[Payload(version: 1, codec: 'customer-json')]
final readonly class ImportCustomer implements Command
{
    public function __construct(public string $customerId) {}
}

/** @implements MessageCodec<ImportCustomer> */
final readonly class ImportCustomerCodec implements MessageCodec
{
    public function codecId(): string { return 'customer-json'; }

    public function compatibilityFingerprint(): string
    {
        return hash('sha256', 'import-customer/v1:{customerId:string}');
    }

    public function encode(Message $message): string
    {
        if (!$message instanceof ImportCustomer) {
            throw new \InvalidArgumentException('Unexpected message type.');
        }

        return json_encode(['customerId' => $message->customerId], JSON_THROW_ON_ERROR);
    }

    public function decode(string $payload): Message
    {
        $data = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_string($data['customerId'] ?? null)) {
            throw new \UnexpectedValueException('Invalid ImportCustomer payload.');
        }

        return new ImportCustomer($data['customerId']);
    }
}
```

Registration contains the encoder by class and decoder by exact name/version:

```php
$codec = new ImportCustomerCodec();
$codecs = new MessageCodecs(
    [ImportCustomer::class => $codec],
    ['customer.import' => [1 => $codec]],
    new PayloadLimits(maximumBytes: 262_144, maximumJsonDepth: 32),
);
```

Verify a roundtrip and two negative cases: a different persisted codec ID or
fingerprint must fail before the custom codec's `decode()` method runs.
`PayloadLimits` checks bytes for every codec; a custom implementation owns its
parser-specific depth and count limits.

- The built-in PHP-native graph is an allowlist and compatibility boundary for
  trusted internal persistence, not a safe public-input format. Its schema-2
  fingerprint includes class metadata, property declaring class, visibility,
  readonly state, nullable type, default and concrete implementations. Classes
  using `Serializable`, `__serialize`, `__unserialize`, `__sleep`, `__wakeup`
  or `__destruct` are rejected; use JSON or an application-owned custom codec.

- Schema-2 native fingerprints intentionally differ from beta.5. The supported
  package path is to stop producers, drain pending/running rows before the
  upgrade, then republish required work through the application contract.
  Terminal beta.5 rows remain readable history but are not replay sources under
  beta.6+. The library does not offer a blind fingerprint rewrite because it
  cannot prove that bytes match the new graph. If unfinished native rows must
  survive, the application must decode them under the old version and republish
  them with a reconciliation report before switching decoders.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
