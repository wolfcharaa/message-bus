<?php

declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Wolfcharaa\MessageBus\Delivery\FailureCategory;
use Wolfcharaa\MessageBus\Delivery\FailureClassifier;
use Wolfcharaa\MessageBus\Delivery\FailureClassifiers;
use Wolfcharaa\MessageBus\Exception\OutcomeUnknownDeliveryFailure;
use Wolfcharaa\MessageBus\Worker\DefaultFailureClassifier;

final class ExampleValidationFailure extends \RuntimeException {}

final class ExampleClassifierFailure extends \RuntimeException {}

final readonly class ExampleFailureClassifier implements FailureClassifier
{
    public function classify(\Throwable $failure): ?FailureCategory
    {
        return match (true) {
            $failure instanceof ExampleValidationFailure => FailureCategory::Terminal,
            $failure instanceof ExampleClassifierFailure => throw new \LogicException('classifier failed'),
            default => null,
        };
    }
}

$classifiers = new FailureClassifiers(new ExampleFailureClassifier());
$remoteFailure = new \RuntimeException('process-local remote timeout');
$outcomeUnknown = new OutcomeUnknownDeliveryFailure($remoteFailure);
$outcomes = [
    $classifiers->classify(new ExampleValidationFailure()),
    $classifiers->classify(new \RuntimeException('unknown')),
    $classifiers->classify(new ExampleClassifierFailure()),
    (new DefaultFailureClassifier())->classify($outcomeUnknown)
        ?? throw new \LogicException('Built-in outcome-unknown classification is missing.'),
];

if ($outcomeUnknown->getPrevious() !== $remoteFailure) {
    throw new \LogicException('Outcome-unknown wrapper lost its original cause.');
}

echo implode(',', array_map(
    static fn(FailureCategory $category): string => $category->value,
    $outcomes,
)), PHP_EOL;
