<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Core;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Logging\LogManager;
use Psr\Log\LoggerInterface;

/**
 * Optional Core bridge: registers the prebuilt, immutable {@see LogManager} as `LogManager::class` and
 * `Psr\Log\LoggerInterface` (its default channel). Per-request context is added with `$logger->with*()` copies,
 * never by mutating the registered instances. The manager's handlers are closed when the application shuts down.
 */
final class LoggingServiceProvider implements ServiceProvider
{
    public function __construct(private readonly LogManager $manager)
    {
    }

    public function id(): string
    {
        return 'gouveatech.logging';
    }

    public function dependencies(): array
    {
        return [];
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        $container->instance(LogManager::class, $this->manager);
        $container->instance(LoggerInterface::class, $this->manager->channel());
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
        $this->manager->close();
    }
}
