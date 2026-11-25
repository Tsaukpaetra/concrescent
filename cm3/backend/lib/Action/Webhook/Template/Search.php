<?php

namespace CM3_Lib\Action\Webhook\Template;

use CM3_Lib\database\SearchTerm;
use CM3_Lib\database\Join;
use CM3_Lib\database\SelectColumn;
use CM3_Lib\database\View;
use CM3_Lib\models\webhook\template as WebhookTemplate;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\util\badgeinfo;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Search webhook templates for a context, optionally filtered by instance.
 */
final class Search
{
    public function __construct(
        private Responder $responder,
        private WebhookTemplate $template,
        private WebhookInstance $instance,
        private badgeinfo $badgeinfo
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $qp = $request->getQueryParams();
        $instanceIdParam = $params['instance_id'];
        $context = $params['context_code'];
        $eventId = $request->getAttribute('event_id');

        // if (empty($context)) {
        //     return $this->responder
        //         ->withJson($response, ['error' => 'Missing context route parameter'])
        //         ->withStatus(400);
        // }

        // Build search terms
        $terms = [];
        if (!empty($context)) {
            $terms[] = new SearchTerm('context_code', $context);
        }

        if ($instanceIdParam === '*') {
            // Wildcard: all templates across every active instance for this event.
            // Fetch active instance IDs first so we can use scalar values in the IN term.
            $instRows = $this->instance->Search(
                ['id'],
                [new SearchTerm('event_id', (int) $eventId), new SearchTerm('active', 1)],
                limit: 100
            );
            $instanceIds = array_map(fn($r) => (int) $r['id'], $instRows);
            if (!empty($instanceIds)) {
                $terms[] = new SearchTerm('instance_id', $instanceIds, 'IN');
            } else {
                // No active instances — empty array so Search renders `IN ()` = no rows.
                $terms[] = new SearchTerm('instance_id', [], 'IN');
            }
        } else {
            // Specific instance from path
            $terms[] = new SearchTerm('instance_id', (int) $instanceIdParam);
        }

        $pg = $this->badgeinfo->parseQueryParamsPagination($qp, 'instance_id');
        $totalRows = 0;

        // Join instance table to bring in name and provider_key via SQL.
        $searchView = new View([
            'instance_id',
            'context_code',
            'name',
            'active',
            'description',
            new SelectColumn('instance_name', Alias: 'instance_name', EncapsulationFunction: 'IFNULL(i.`name`,"")', JoinedTableAlias: 'i'),
            new SelectColumn('provider_key', Alias: 'provider_key', JoinedTableAlias: 'i'),
        ], [
            new Join(
                $this->instance,
                [
                    'id' => new SearchTerm('instance_id', null)
                ],
                'LEFT',
                alias: 'i'
            )
        ]);

        $results = $this->template->Search(
            $searchView,
            $terms,
            $pg['order'],
            limit: $pg['limit'],
            offset: $pg['offset'],
            resultTotal: $totalRows
        );

        $response = $response->withHeader('X-Total-Rows', (string) $totalRows);

        return $this->responder->withJson($response, $results);
    }
}
