<?php

declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Wolfcharaa\MessageBus\Attribute\Handler;
use Wolfcharaa\MessageBus\Contract\Query;
use Wolfcharaa\MessageBus\DefaultMessageBus;
use Wolfcharaa\MessageBus\HandlerServices;
use Wolfcharaa\MessageBus\Registry\ExplicitClassSource;
use Wolfcharaa\MessageBus\Registry\RegistryCompiler;
use Wolfcharaa\MessageBus\Routing\DeliveryRoutes;

/** @implements Query<string> */
final readonly class OrchestrationGreeting implements Query
{
    public function __construct(public string $name) {}
}

final class OrchestrationGreetingHandler
{
    #[Handler]
    public function __invoke(OrchestrationGreeting $query): string
    {
        return 'Hello ' . $query->name;
    }
}

$handler = new OrchestrationGreetingHandler();
$registry = (new RegistryCompiler())->compile(new ExplicitClassSource([
    OrchestrationGreeting::class,
    OrchestrationGreetingHandler::class,
]))->requireRegistry();
$bus = new DefaultMessageBus(
    $registry,
    new HandlerServices([OrchestrationGreetingHandler::class => $handler]),
    new DeliveryRoutes([]),
);

echo $bus->dispatch(new OrchestrationGreeting('Ada')), PHP_EOL;
