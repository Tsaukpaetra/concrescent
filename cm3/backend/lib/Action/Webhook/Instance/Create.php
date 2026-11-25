<?php

namespace CM3_Lib\Action\Webhook\Instance;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Create a new webhook instance.
 */
final class Create
{
    public function __construct(
        private Responder $responder,
        private WebhookInstance $instance,
        private CurrentUserInfo $currentuserinfo
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $data = (array) $request->getParsedBody();

        // Required fields
        if (empty($data['name']) || empty($data['provider_key'])) {
            return $this->responder
                ->withJson($response, ['error' => 'name, and provider_key are required'])
                ->withStatus(400);
        }

        // Defaults
        $data['event_id'] = $this->currentuserinfo->GetEventId();
        $data['method'] = $data['method'] ?? 'POST';
        $data['max_retries'] = $data['max_retries'] ?? 3;
        $data['retry_backoff_ms'] = $data['retry_backoff_ms'] ?? 1000;
        $data['queue'] = $data['queue'] ?? true;
        $data['active'] = $data['active'] ?? true;
        $data['headers'] = $data['headers'] ?? null;
        $data['event_filter'] = $data['event_filter'] ?? null;
        $data['endpoint'] = $data['endpoint'] ?? null;

        // Server-side URL validation
        if (!empty($data['endpoint'])) {
            $parsed = parse_url($data['endpoint']);
            if ($parsed === false || empty($parsed['scheme']) || empty($parsed['host'])) {
                return $this->responder
                    ->withJson($response, ['error' => 'Endpoint must be a valid URL with a scheme and host (e.g. https://example.com/webhook)'])
                    ->withStatus(400);
            }
            // Reject dangerous schemes
            if (!in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
                return $this->responder
                    ->withJson($response, ['error' => 'Endpoint scheme must be http or https'])
                    ->withStatus(400);
            }
        }

        $newId = $this->instance->Create($data);

        if (!$newId) {
            return $this->responder
                ->withJson($response, ['error' => 'Failed to create instance'])
                ->withStatus(500);
        }

        $result = $this->instance->GetByID($newId, '*');

        return $this->responder
            ->withJson($response, $result);
    }
}
