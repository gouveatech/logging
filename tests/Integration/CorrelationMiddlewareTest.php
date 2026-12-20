<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Integration;

use GouveaTech\Logging\Correlation\CorrelationId;
use GouveaTech\Logging\Handler\InMemoryHandler;
use GouveaTech\Logging\Http\CorrelationMiddleware;
use GouveaTech\Logging\Logger;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CorrelationMiddlewareTest extends TestCase
{
    private function dispatch(CorrelationMiddleware $middleware, ServerRequestInterface $request, ?InMemoryHandler $memory = null): ResponseInterface
    {
        $memory ??= new InMemoryHandler();
        $base = new Logger('http', [$memory]);

        return $middleware->process($request, new class ($base) implements RequestHandlerInterface {
            public function __construct(private readonly Logger $base)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $id = $request->getAttribute(CorrelationMiddleware::ATTRIBUTE);
                \assert($id instanceof CorrelationId);
                $this->base->withCorrelationId($id)->info('handled');

                return new Response(200);
            }
        });
    }

    public function testAValidIncomingIdIsPropagatedToTheLogsAndTheResponse(): void
    {
        $memory = new InMemoryHandler();
        $response = $this->dispatch(new CorrelationMiddleware(), (new ServerRequest('GET', '/'))->withHeader('X-Request-Id', 'client-req-0001'), $memory);

        $this->assertSame('client-req-0001', $response->getHeaderLine('X-Request-Id'));
        $this->assertSame('client-req-0001', $memory->records()[0]->extra['correlation_id']);
    }

    public function testMissingOrHostileIdsAreReplacedWithAFreshOne(): void
    {
        foreach ([null, 'x', str_repeat('a', 200), 'has space in it'] as $incoming) {
            $request = new ServerRequest('GET', '/');
            if ($incoming !== null) {
                $request = $request->withHeader('X-Request-Id', $incoming);
            }
            $memory = new InMemoryHandler();
            $response = $this->dispatch(new CorrelationMiddleware(), $request, $memory);

            $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $response->getHeaderLine('X-Request-Id')));
            $this->assertSame($response->getHeaderLine('X-Request-Id'), $memory->records()[0]->extra['correlation_id']);
        }
    }

    public function testEachRequestGetsItsOwnIdWithNoStateKeptBetweenRequests(): void
    {
        $middleware = new CorrelationMiddleware();
        $first = $this->dispatch($middleware, new ServerRequest('GET', '/'))->getHeaderLine('X-Request-Id');
        $second = $this->dispatch($middleware, new ServerRequest('GET', '/'))->getHeaderLine('X-Request-Id');

        $this->assertNotSame($first, $second);
    }

    public function testACustomHeaderNameIsSupportedAndValidated(): void
    {
        $response = $this->dispatch(new CorrelationMiddleware('X-Correlation-Id'), (new ServerRequest('GET', '/'))->withHeader('X-Correlation-Id', 'abc-123-456'));
        $this->assertSame('abc-123-456', $response->getHeaderLine('X-Correlation-Id'));

        $this->expectException(InvalidArgumentException::class);
        new CorrelationMiddleware("X-Bad\r\nHeader");
    }
}
