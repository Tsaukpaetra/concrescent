<?php

namespace CM3_Lib\Action\Webhook\Template;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\models\webhook\template as WebhookTemplate;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Create a new webhook template on a specific instance.
 */
final class Create
{
    public function __construct(
        private Responder $responder,
        private WebhookTemplate $template,
        private WebhookInstance $instance,
        private CurrentUserInfo $currentuserinfo
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $data = (array) $request->getParsedBody();
        $instanceIdParam = $params['instance_id'];
        $context = $params['context_code'];

        // Reject wildcard instance_id
        if ($instanceIdParam === '*') {
            return $this->responder
                ->withJson($response, ['error' => 'Instance ID cannot be the wildcard "*"'])
                ->withStatus(400);
        }

        // Required fields
        if (empty($data['instance_id']) || empty($data['context_code']) || empty($data['name'])) {
            return $this->responder
                ->withJson($response, ['error' => 'instance_id, context_code, and name are required'])
                ->withStatus(400);
        }

        // Validate instance exists
        $existing = $this->instance->GetByID(
            $data['instance_id'],
            ['event_id']
        );
        if (!$existing || $existing['event_id'] != $this->currentuserinfo->GetEventId()) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        }

        $data['active'] = $data['active'] ?? false;
        $data['payload_template'] = $data['payload_template'] ?? null;
        $data['description'] = $data['description'] ?? null;

        // Check for duplicate (instance_id, context_code, name)
        if ($this->template->Exists([
            'instance_id' => (int) $data['instance_id'],
            'context_code' => $data['context_code'],
            'name' => $data['name'],
        ])) {
            return $this->responder
                ->withJson($response, ['error' => 'Template already exists on this instance. Explicitly PUT it if you want to update.'])
                ->withStatus(409);
        }

        $this->template->Create($data);

        return $this->responder->withJson($response, $data);
    }
}
