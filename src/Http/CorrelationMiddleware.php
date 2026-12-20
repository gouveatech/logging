<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Http;

use GouveaTech\Logging\Correlation\CorrelationId;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Optional PSR-15 middleware (needs psr/http-server-middleware). It reads the configured header, accepts the
 * value only if it has the {@see CorrelationId} shape, otherwise generates one, exposes it as the request
 * attribute {@see self::ATTRIBUTE} and echoes it on the response.
 *
 * The middleware keeps no state between requests. Create the per-request logger in your handler:
 * `$logger->withCorrelationId($request->getAttribute(CorrelationMiddleware::ATTRIBUTE))`.
 */
final class CorrelationMiddleware implements MiddlewareInterface
{
    public const ATTRIBUTE = 'gouveatech.correlation_id';

    public function __construct(private readonly string $header = 'X-Request-Id')
    {
        if (preg_match('/^[A-Za-z0-9\-]{1,64}$/D', $header) !== 1) {
            throw new InvalidArgumentException('The correlation header name must be a plain HTTP token.');
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = CorrelationId::fromUntrusted($request->getHeaderLine($this->header));

        return $handler
            ->handle($request->withAttribute(self::ATTRIBUTE, $id))
            ->withHeader($this->header, $id->value);
    }
}
