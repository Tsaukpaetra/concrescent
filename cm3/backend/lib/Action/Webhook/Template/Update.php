<?php

namespace CM3_Lib\Action\Webhook\Template;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\models\webhook\template as WebhookTemplate;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Update a webhook template.
 */
final class Update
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
        $instanceId = (int) $params['instance_id'];
        $context = $params['context_code'] ?? $request->getAttribute('context_code');
        $name = $params['name'];
        $data = (array) $request->getParsedBody();

        //Check that user has access to this instance
        $instance = $this->instance->GetByID($instanceId, ['event_id']);
        if (!$instance || $instance['event_id'] != $this->currentuserinfo->GetEventId()) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        }

        //Ensure no sneaky business
        $data['instance_id'] = $instanceId;
        $data['context_code'] = $context;
        $data['name'] = $name;

        // Find the template record first
        $existing = $this->template->GetByID([
            'instance_id' => $instanceId,
            'context_code' => $context,
            'name' => $name,
        ]);

        if (!$existing) {
            return $this->responder
                ->withJson($response, ['error' => 'Template not found'])
                ->withStatus(404);
        }


        $this->template->Update($data);

        return $this->responder->withJson($response, array_merge($existing, $data));
    }
}
