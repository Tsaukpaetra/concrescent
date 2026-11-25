<?php

namespace CM3_Lib\Action\Webhook\Instance;

use CM3_Lib\database\SearchTerm;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\util\badgeinfo;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Search webhook instances.
 */
final class Search
{
    public function __construct(
        private Responder $responder,
        private WebhookInstance $instance,
        private badgeinfo $badgeinfo
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $qp = $request->getQueryParams();
        $eventId = $request->getAttribute('event_id');

        $terms = [];
        if (!empty($eventId)) {
            $terms[] = new SearchTerm('event_id', (int) $eventId);
        }

        $pg = $this->badgeinfo->parseQueryParamsPagination($qp);
        $totalRows = 0;

        $results = $this->instance->Search(
            ['id', 'event_id', 'name', 'provider_key', 'endpoint', 'method', 'max_retries', 'retry_backoff_ms', 'active', 'date_created'],
            $terms,
            $pg['order'],
            limit: $pg['limit'],
            offset: $pg['offset'],
            resultTotal: $totalRows
        );

        $response = $response->withHeader('X-Total-Rows', (string) $totalRows);

        return $this->responder
            ->withJson($response, $results);
    }
}
