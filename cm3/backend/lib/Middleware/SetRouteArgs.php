<?php

namespace CM3_Lib\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteCollectorProxy;
use Slim\Routing\RouteContext;

class SetRouteArgs implements MiddlewareInterface
{
    private array $args;

    public function __construct(array $args)
    {
        $this->args = $args;
    }

    /**
     * Wraps a Slim route group closure and automatically injects static route arguments.
     */
    public static function wrap(array $args, callable $groupDefinition): \Closure
    {
        return function (RouteCollectorProxy $app) use ($args, $groupDefinition) {
            $app->group('', $groupDefinition)
                ->add(new self($args));
        };
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = RouteContext::fromRequest($request)->getRoute();

        if ($route !== null) {
            foreach ($this->args as $key => $value) {
                $route->setArgument($key, (string)$value);
            }
        }

        return $handler->handle($request);
    }
}
