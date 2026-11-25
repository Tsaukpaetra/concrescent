<?php

namespace CM3_Lib\Action\Webhook\Provider;

use CM3_Lib\util\WebhookDelivery;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * List available webhook provider templates from disk.
 */
final class ListProviders
{
    public function __construct(
        private Responder $responder,
        private WebhookDelivery $delivery
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $providers = $this->delivery->listProviders();

        return $this->responder->withJson($response, $providers);
    }
}
