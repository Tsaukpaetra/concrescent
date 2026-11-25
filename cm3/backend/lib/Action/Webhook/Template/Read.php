<?php

namespace CM3_Lib\Action\Webhook\Template;

use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\database\SearchTerm;
use CM3_Lib\database\Join;
use CM3_Lib\database\SelectColumn;
use CM3_Lib\database\View;
use CM3_Lib\models\webhook\template as WebhookTemplate;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Read a single webhook template by name.
 */
final class Read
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
        $context = $request->getAttribute('context_code');
        $name = $params['name'];
        $instanceId = (int) $params['instance_id'];

        //Check that user has access to this instance
        $instance = $this->instance->GetByID($instanceId, ['event_id']);
        if (!$instance || $instance['event_id'] != $this->currentuserinfo->GetEventId()) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        }

        $searchView = new View([
            'instance_id', 'context_code', 'name', 'active', 'description', 'payload_template',
            new SelectColumn('instance_name', Alias: 'instance_name', EncapsulationFunction: 'IFNULL(i.`name`,"")', JoinedTableAlias: 'i'),
            new SelectColumn('provider_key', Alias: 'provider_key', JoinedTableAlias: 'i'),
        ], [
            new Join(
                $this->instance,
                ['id' => new SearchTerm('instance_id', null)],
                'LEFT',
                alias: 'i'
            )
        ]);

        $template = $this->template->Search(
            $searchView,
            [
                new SearchTerm('instance_id', $instanceId),
                new SearchTerm('context_code', $context),
                new SearchTerm('name', $name),
            ],
            limit: 1
        );

        if (empty($template)) {
            return $this->responder
                ->withJson($response, ['error' => 'Template not found'])
                ->withStatus(404);
        }

        return $this->responder->withJson($response, $template[0]);
    }
}
