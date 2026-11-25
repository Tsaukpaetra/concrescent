<?php

namespace CM3_Lib\Action\Webhook\Template;

use CM3_Lib\Responder\Responder;
use CM3_Lib\util\WebhookDelivery;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Load a provider-specific disk template (Webhook/{provider}/{context}-{name}.json).
 *
 * Used by the frontend auto-fill when creating a new template.
 */
final class GetProviderDiskTemplate
{
    public function __construct(
        private Responder $responder,
        private WebhookDelivery $delivery
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $providerKey = $request->getQueryParams()['provider_key'] ?? null;
        $context = $request->getAttribute('context_code');
        $name = $request->getAttribute('name');

        if (empty($providerKey) || empty($context) || empty($name)) {
            return $this->responder
                ->withJson($response, ['error' => 'Missing provider_key, context, or name'])
                ->withStatus(400);
        }

        // Validate provider_key against known providers (prevents path traversal)
        $providers = $this->delivery->listProviders();
        $validKeys = array_column($providers, 'key');
        if (!in_array($providerKey, $validKeys, true)) {
            return $this->responder
                ->withJson($response, ['error' => 'Invalid provider_key'])
                ->withStatus(400);
        }

        // Validate context and name to prevent directory traversal
        if (preg_match('/[\\\\\/]/', $context) || preg_match('/[\\\\\/]/', $name)) {
            return $this->responder
                ->withJson($response, ['error' => 'Invalid context or name'])
                ->withStatus(400);
        }

        $diskTemplate = $this->delivery->loadProviderDiskTemplate($providerKey, $context, $name);
        if ($diskTemplate === null) {
            return $this->responder
                ->withJson($response, ['error' => 'Provider disk template not found'])
                ->withStatus(404);
        }

        return $this->responder->withJson($response, $diskTemplate);
    }
}
