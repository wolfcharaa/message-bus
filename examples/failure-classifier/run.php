<?php

declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Wolfcharaa\MessageBus\Delivery\FailureCategory;
use Wolfcharaa\MessageBus\Delivery\FailureClassifier;
use Wolfcharaa\MessageBus\Delivery\FailureClassifiers;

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
$outcomes = [
    $classifiers->classify(new ExampleValidationFailure()),
    $classifiers->classify(new \RuntimeException('unknown')),
    $classifiers->classify(new ExampleClassifierFailure()),
];

echo implode(',', array_map(
    static fn(FailureCategory $category): string => $category->value,
    $outcomes,
)), PHP_EOL;
