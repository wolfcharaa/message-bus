<?php

declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Wolfcharaa\MessageBus\Codec\EncodedPayload;
use Wolfcharaa\MessageBus\Codec\MessageCodecs;
use Wolfcharaa\MessageBus\Codec\MessageUpcaster;
use Wolfcharaa\MessageBus\Codec\UpcastingJsonMessageCodec;
use Wolfcharaa\MessageBus\Contract\Command;

final readonly class HistoricalEmailChanged implements Command
{
    public function __construct(public string $email) {}
}

final readonly class RenameHistoricalEmail implements MessageUpcaster
{
    public function upcast(array $payload): array
    {
        return ['email' => (string) $payload['address']];
    }
}

$historical = new UpcastingJsonMessageCodec(HistoricalEmailChanged::class, [
    new RenameHistoricalEmail(),
]);
$codecs = new MessageCodecs([], [
    'example.email-changed' => [1 => $historical],
]);
$message = $codecs->decode(new EncodedPayload(
    'example.email-changed',
    1,
    'json',
    '{"address":"ada@example.test"}',
));

echo $message->email, PHP_EOL;
