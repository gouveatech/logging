<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Core;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\Logging\Core\LoggingServiceProvider;
use GouveaTech\Logging\Handler\InMemoryHandler;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogManager;
use GouveaTech\Logging\Logger;
use GouveaTech\Logging\Multitenant\TenantLogger;
use GouveaTech\Logging\Tests\Support\ThrowingHandler;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CoreIntegrationTest extends TestCase
{
    public function testTheProviderRegistersTheManagerAndTheDefaultPsrLogger(): void
    {
        $memory = new InMemoryHandler();
        $manager = new LogManager(['app' => new Logger('app', [$memory]), 'audit' => new Logger('audit')], 'app');
        $container = new Container();
        $provider = new LoggingServiceProvider($manager);

        $provider->register($container, new ConfigRepository([]));

        $this->assertSame('gouveatech.logging', $provider->id());
        $this->assertSame([], $provider->dependencies());
        $this->assertSame($manager, $container->get(LogManager::class));
        $logger = $container->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);
        $logger->info('through the container');
        $this->assertSame('through the container', $memory->records()[0]->message);
    }

    public function testTheApplicationLifecycleClosesTheHandlersOnShutdown(): void
    {
        $closing = new ThrowingHandler();
        $manager = new LogManager(['app' => new Logger('app', [$closing], reporter: new \GouveaTech\Logging\Failure\CollectingFailureReporter())], 'app');
        $application = new Application(new ConfigRepository([]));
        $application->registerProvider(new LoggingServiceProvider($manager));
        $application->boot();

        $logger = $application->container()->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $logger);
        $logger->error('x');
        $application->shutdown();

        $this->assertSame(1, $closing->attempts);
    }

    public function testPerWorkUnitLoggersStayIsolated(): void
    {
        $memory = new InMemoryHandler();
        $manager = new LogManager(['app' => new Logger('app', [$memory])], 'app');
        $application = new Application(new ConfigRepository([]));
        $application->registerProvider(new LoggingServiceProvider($manager));
        $application->boot();

        foreach (['one', 'two'] as $tenant) {
            $application->run(WorkUnitType::HTTP_REQUEST, static function () use ($application, $tenant): void {
                $logger = $application->container()->get(LoggerInterface::class);
                \assert($logger instanceof Logger);
                $logger->withTenant($tenant)->info('work ' . $tenant);
            });
        }
        $outside = $application->container()->get(LoggerInterface::class);
        $this->assertInstanceOf(LoggerInterface::class, $outside);
        $outside->info('outside');

        $tenants = array_map(static fn ($r) => $r->extra['tenant_id'] ?? null, $memory->records());
        $this->assertSame(['one', 'two', null], $tenants);
        $application->shutdown();
    }

    public function testTenantContextsBindALoggerToTheResolvedTenant(): void
    {
        $memory = new InMemoryHandler();
        $base = new Logger('app', [$memory]);

        TenantLogger::forContext($base, new TenantContext(new Tenant(TenantId::fromText('acme-1'))))->info('text id');
        TenantLogger::forContext($base, new TenantContext(new Tenant(TenantId::fromInteger(42))))->info('int id');

        $this->assertSame('text:acme-1', $memory->records()[0]->extra['tenant_id']);
        $this->assertSame('integer:42', $memory->records()[1]->extra['tenant_id']);
        $this->assertSame(Level::Info, $memory->records()[0]->level);
    }
}
