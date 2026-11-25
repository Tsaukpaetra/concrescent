<?php

namespace CM3_Lib\Action\Webhook\Template;

use CM3_Lib\database\SearchTerm;
use CM3_Lib\models\webhook\template as WebhookTemplate;
use CM3_Lib\models\webhook\instance as WebhookInstance;
use CM3_Lib\util\CurrentUserInfo;
use CM3_Lib\util\WebhookDelivery;
use CM3_Lib\Responder\Responder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Render a simulated webhook delivery — no database writes.
 *
 * Returns a pseudo log-entry (matching the real DB schema) so the log
 * viewer can display it verbatim. Nothing is committed to the database.
 */
final class Render
{
    public function __construct(
        private Responder $responder,
        private WebhookTemplate $template,
        private WebhookInstance $instance,
        private CurrentUserInfo $currentuserinfo,
        private WebhookDelivery $delivery
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $params): ResponseInterface
    {
        $context = $request->getAttribute('context_code');
        $name = $params['name'];
        $instanceId = (int) $params['instance_id'];
        $samplePayload = (array) $request->getParsedBody();

        // ── 1. Authorisation ─────────────────────────────────────────────────
        $existingInstance = $this->instance->GetByID($instanceId, ['event_id']);
        if (!$existingInstance || $existingInstance['event_id'] != $this->currentuserinfo->GetEventId()) {
            return $this->responder
                ->withJson($response, ['error' => 'Instance not found'])
                ->withStatus(404);
        }

        // ── 2. Full instance row ─────────────────────────────────────────────
        $instance = $this->instance->GetByID($instanceId, [
            'id', 'event_id', 'name', 'provider_key', 'endpoint', 'method',
            'headers', 'max_retries', 'retry_backoff_ms',
        ]);

        // ── 3. Template row (DB template may not exist — instance data is authoritative) ──
        $templateRows = $this->template->Search(
            ['payload_template'],
            [
                new SearchTerm('instance_id', $instanceId),
                new SearchTerm('context_code', $context),
                new SearchTerm('name', $name),
            ],
            limit: 1
        );
        $templateRow = $templateRows[0] ?? [];

        // ── 4. Run full delivery pipeline (no DB) ────────────────────────────
        $instance['_context'] = $context;
        $instance['_template'] = $name;
        $pseudoLog = $this->delivery->simulateDelivery($instance, $templateRow, $samplePayload);

        return $this->responder->withJson($response, $pseudoLog);
    }
}
