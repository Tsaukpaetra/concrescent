<?php

use CM3_Lib\Middleware\PermCheckEventPerm;
use CM3_Lib\util\PermEvent;

use Slim\App;
use Slim\Routing\RouteCollectorProxy;

return function (App $app, $container) {
    $generalPerm = $container->get(PermCheckEventPerm::class)->withAllowedPerm(PermEvent::Webhook_Manage());

    // Provider templates (read-only list from disk), no permission required to get the list
    $app->get('/Webhook/Provider', \CM3_Lib\Action\Webhook\Provider\ListProviders::class);

    $app->group('/Webhook', function (RouteCollectorProxy $app) {
        // Instances -- System-wide CRUD
        $app->get('/Instance', \CM3_Lib\Action\Webhook\Instance\Search::class);
        $app->get('/Instance/{id}', \CM3_Lib\Action\Webhook\Instance\Read::class);
        $app->post('/Instance', \CM3_Lib\Action\Webhook\Instance\Create::class);
        $app->put('/Instance/{id}', \CM3_Lib\Action\Webhook\Instance\Update::class);
        $app->delete('/Instance/{id}', \CM3_Lib\Action\Webhook\Instance\Delete::class);

        // Templates -- per-context CRUD (instance_id required for Read/Update/Delete/Render)

        // Load provider-specific disk template for auto-fill (MUST come before parameterized route)
        $app->get('/Template/Disk/{context_code}/{name}', \CM3_Lib\Action\Webhook\Template\GetProviderDiskTemplate::class);

        // List: GET /Template/*/{context_code} — wildcard instance_id, list all for context
        $app->get('/Template/{instance_id}[/{context_code}]', \CM3_Lib\Action\Webhook\Template\Search::class);
        // Create: POST /Template/{instance_id}/{context_code} — instance_id validated by backend
        $app->post('/Template/{instance_id}/{context_code}', \CM3_Lib\Action\Webhook\Template\Create::class);
        // Single template CRUD
        $app->get('/Template/{instance_id}/{context_code}/{name}', \CM3_Lib\Action\Webhook\Template\Read::class);
        $app->put('/Template/{instance_id}/{context_code}/{name}', \CM3_Lib\Action\Webhook\Template\Update::class);
        $app->delete('/Template/{instance_id}/{context_code}/{name}', \CM3_Lib\Action\Webhook\Template\Delete::class);
        $app->patch('/Template/{instance_id}/{context_code}/{name}', \CM3_Lib\Action\Webhook\Template\Render::class);

        // Logs -- read-only with re-send and HAR export
        $app->get('/Log', \CM3_Lib\Action\Webhook\Log\Search::class);
        $app->get('/Log/{id}', \CM3_Lib\Action\Webhook\Log\Read::class);
        $app->post('/Log/{id}/Resend', \CM3_Lib\Action\Webhook\Log\Resend::class);
        $app->get('/Log/{id}/Har', \CM3_Lib\Action\Webhook\Log\ExportHar::class);

    })->add($generalPerm);
};
