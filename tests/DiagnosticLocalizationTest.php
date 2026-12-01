<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Tests;

use PHPUnit\Framework\TestCase;
use Wolfcharaa\MessageBus\Diagnostics\DiagnosticMessage;
use Wolfcharaa\MessageBus\Internal\Diagnostics\DiagnosticAdviceCatalog;

final class DiagnosticLocalizationTest extends TestCase
{
    public function testEveryStableDiagnosticHasPairedTranslationAndCanonicalFallback(): void
    {
        $english = $this->catalog('en');
        $russian = $this->catalog('ru');
        $codes = $this->codes();

        self::assertSame($codes, array_keys($english));
        self::assertSame($codes, array_keys($russian));
        foreach ($codes as $code) {
            $message = DiagnosticAdviceCatalog::for($code)->translation($code);

            self::assertSame($code, $message->id);
            self::assertSame($english[$code], $message->fallback);
            self::assertNotSame('', trim($russian[$code]));
        }
        self::assertSame('message_bus', DiagnosticMessage::TRANSLATION_DOMAIN);
    }

    public function testDiagnosticMessageRejectsInvalidTranslationIdentityAndFallback(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DiagnosticMessage('invalid code', 'fallback');
    }

    public function testDiagnosticMessageRejectsEmptyFallback(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DiagnosticMessage('MBR001', '');
    }

    /** @return list<string> */
    private function codes(): array
    {
        $diagnostics = $this->jsonObject(__DIR__ . '/../resources/compatibility/diagnostics.json');
        $cli = $this->jsonObject(__DIR__ . '/../resources/compatibility/cli.json');
        $cliError = $cli['error'] ?? null;
        if (!\is_array($cliError) || array_is_list($cliError)) {
            throw new \LogicException('CLI compatibility error catalog must be an object.');
        }

        $values = [
            ...$this->stringList($diagnostics['codes'] ?? null),
            ...$this->stringList($diagnostics['runtime_codes'] ?? null),
            ...$this->stringList($cliError['codes'] ?? null),
        ];
        $codes = [];
        foreach ($values as $code) {
            self::assertIsString($code);
            $codes[] = $code;
        }

        return $codes;
    }

    /** @return array<string, mixed> */
    private function jsonObject(string $path): array
    {
        $value = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (!\is_array($value) || array_is_list($value)) {
            throw new \LogicException('Compatibility catalog must be a JSON object: ' . $path);
        }

        $object = [];
        foreach ($value as $key => $item) {
            if (!\is_string($key)) {
                throw new \LogicException('Compatibility catalog keys must be strings.');
            }
            $object[$key] = $item;
        }

        return $object;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            throw new \LogicException('Compatibility code catalog must be a list.');
        }

        $result = [];
        foreach ($value as $item) {
            if (!\is_string($item)) {
                throw new \LogicException('Compatibility diagnostic code must be a string.');
            }
            $result[] = $item;
        }

        return $result;
    }

    /** @return array<string, string> */
    private function catalog(string $locale): array
    {
        $catalog = require __DIR__ . '/../resources/translations/message_bus.' . $locale . '.php';
        self::assertIsArray($catalog);
        $messages = [];
        foreach ($catalog as $id => $message) {
            self::assertIsString($id);
            self::assertIsString($message);
            $messages[$id] = $message;
        }

        return $messages;
    }
}
