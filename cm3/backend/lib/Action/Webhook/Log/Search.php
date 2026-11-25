<?php

namespace CM3_Lib\Action\Webhook\Log;

use CM3_Lib\database\SearchTerm;
use CM3_Lib\database\Join;
use CM3_Lib\database\SelectColumn;
use CM3_Lib\database\View;
use CM3_Lib\models\webhook\log as WebhookLog;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\util\badgeinfo;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Search webhook delivery logs.
 */
final class Search
{
    public function __construct(
        private Responder $responder,
        private WebhookLog $log,
        private WebhookInstance $instance,
        private badgeinfo $badgeinfo,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, $params): ResponseInterface
    {
        $qp = $request->getQueryParams();
        $eventId = $request->getAttribute('event_id');

        $whereParts = [];
        if (!empty($eventId)) {
            $whereParts[] = new SearchTerm('event_id', (int) $eventId);
        }
        $context_code = $params['context_code'] ?? $qp['context_code'] ?? null;
        if ($context_code) {
            $whereParts[] = new SearchTerm('context_code', $context_code);
        }
        $instance_id = $params['instance_id'] ?? $qp['instance_id'] ?? null;
        if ($instance_id) {
            $whereParts[] = new SearchTerm('instance_id', (int) $instance_id);
        }
        $template_name = $params['name'] ?? $qp['template_name'] ?? null;
        if ($template_name) {
            $whereParts[] = new SearchTerm('template_name', $template_name);
        }
        if (isset($qp['success']) && $qp['success'] !== '') {
            if ($qp['success'] === 'pending') {
                // Pending items have success=IS NULL, pending=1 — filter via pending column.
                $whereParts[] = new SearchTerm('pending', 1);
            } else {
                $whereParts[] = new SearchTerm('success', $qp['success'] === '1' ? 1 : 0);
            }
        }
        if (isset($qp['pending']) && $qp['pending'] !== '') {
            $whereParts[] = new SearchTerm('pending', $qp['pending'] === '1' ? 1 : 0);
        }

        // Date range filter — accepts either {dateRange: ["2026-11-15","2026-11-15"]}
        // or ?dateRangeStart=2026-11-15&dateRangeEnd=2026-11-15.
        if (!empty($qp['dateRange']) && is_array($qp['dateRange'])) {
            [$start, $end] = $qp['dateRange'];
            if (trim($start)) $whereParts[] = new SearchTerm('date_created', trim($start) . ' 00:00:00', '>=');
            if (trim($end)) $whereParts[] = new SearchTerm('date_created', trim($end) . ' 23:59:59', '<=');
        } elseif (!empty($qp['dateRangeStart']) || !empty($qp['dateRangeEnd'])) {
            if (trim($qp['dateRangeStart'])) $whereParts[] = new SearchTerm('date_created', trim($qp['dateRangeStart']) . ' 00:00:00', '>=');
            if (trim($qp['dateRangeEnd'])) $whereParts[] = new SearchTerm('date_created', trim($qp['dateRangeEnd']) . ' 23:59:59', '<=');
        }

        // Join Webhook_Instance to get instance_name directly in SQL.
        $searchView = new View([
            'id', 'event_id', 'instance_id', 'context_code', 'template_name', 'event_type',
            'response_status', 'response_body',
            'attempt', 'max_attempts', 'pending', 'success', 'error',
            'queued_time', 'retry_after', 'date_created', 'date_modified',
            new SelectColumn('name', Alias: 'instance_name', JoinedTableAlias: 'w'),
        ], [
            new Join(
                $this->instance,
                [
                    'id' => new SearchTerm('instance_id', null),
                ],
                'LEFT',
                alias: 'w'
            ),
        ]);

        $pg = $this->badgeinfo->parseQueryParamsPagination($qp, 'id', true);
        $totalRows = 0;

        $results = $this->log->Search(
            $searchView,
            $whereParts,
            $pg['order'],
            $pg['limit'],
            $pg['offset'],
            $totalRows
        );

        $response = $response->withHeader('X-Total-Rows', (string) $totalRows);

        // Normalize date_created to queued_time when available.
        foreach ($results as &$row) {
            $row['date_created'] = $row['queued_time'] ?? $row['date_created'];
        }

        return $this->responder->withJson($response, $results);
    }
}
