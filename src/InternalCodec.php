<?php

declare(strict_types=1);

namespace Wolfcharaa\MessageBus\Internal\Codec;

/** @internal */
final class CodecDepthExceeded extends \OverflowException
{
    /** @param class-string $messageClass */
    public function __construct(
        public readonly string $codec,
        public readonly string $messageClass,
        public readonly int $maximumDepth,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            'Codec "' . $this->codec . '" rejected payload for ' . $this->messageClass
                . ' above maximum nesting depth ' . $this->maximumDepth . '.',
            0,
            $previous,
        );
    }
}
