<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Http\Controllers;

use Ezee\IntegrationRuntime\Client;
use Ezee\IntegrationRuntime\Exception\WebhookVerificationException;
use Ezee\IntegrationRuntime\Jobs;
use Ezee\IntegrationRuntime\Laravel\Events\AccountingDocumentStatusChanged;
use Ezee\IntegrationRuntime\Laravel\Events\AccountingMappingReady;
use Ezee\IntegrationRuntime\Laravel\Events\ConnectionHealthChanged;
use Ezee\IntegrationRuntime\Laravel\Events\ConnectionReconnectRequired;
use Ezee\IntegrationRuntime\Laravel\Events\ConnectionStatusChanged;
use Ezee\IntegrationRuntime\Laravel\Events\MeetingArtifactsReady;
use Ezee\IntegrationRuntime\Laravel\Events\ContextIndexReady;
use Ezee\IntegrationRuntime\Laravel\Events\ContextRecordChanged;
use Ezee\IntegrationRuntime\Laravel\Events\ContextRecordCreated;
use Ezee\IntegrationRuntime\Laravel\Events\EmailMessageChanged;
use Ezee\IntegrationRuntime\Laravel\Events\EmailSyncInterrupted;
use Ezee\IntegrationRuntime\Laravel\Events\Factory;
use Ezee\IntegrationRuntime\Laravel\Events\ShippingShipmentChanged;
use Ezee\IntegrationRuntime\Laravel\Events\ShippingTrackingUpdated;
use Ezee\IntegrationRuntime\Laravel\Events\WebhookReceived;
use Ezee\IntegrationRuntime\Laravel\Events\WebhookTestReceived;
use Ezee\IntegrationRuntime\WebhookEvent;
use Ezee\IntegrationRuntime\WebhookVerifier;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Log\LoggerInterface;

/**
 * Receives `sync_job.*`, `accounting.document.status_changed`,
 * `accounting.mapping.ready`, `connection.*`, `meeting.artifacts_ready` and
 * `webhook.test` deliveries: verify first, dedupe on delivery_id,
 * fire events, answer 2xx fast. Heavy listener work belongs on a queue.
 */
final class WebhookController
{
    private const CONNECTION_EVENTS = ['connection.connected', 'connection.reconnect_required', 'connection.disconnected'];

    private const EMAIL_MESSAGE_EVENTS = ['email.message.received', 'email.message.updated', 'email.message.removed'];

    public function __invoke(
        Request $request,
        WebhookVerifier $verifier,
        Client $client,
        Dispatcher $events,
        CacheFactory $cache,
        Config $config,
        LoggerInterface $log,
    ): Response {
        // The signature covers the raw request target and raw body bytes.
        // getRequestUri() is REQUEST_URI as received, not a decoded copy.
        try {
            $event = $verifier->verify(
                $request->getMethod(),
                $request->getRequestUri(),
                $request->headers->all(),
                $request->getContent(),
            );
        } catch (WebhookVerificationException $e) {
            $log->warning('integration_runtime.webhook_rejected', ['reason' => $e->reason]);

            return new Response('', 401);
        }

        $store = $cache->store(self::stringOrNull($config->get('integration-runtime.webhooks.cache_store')));
        $ttl = (int) $config->get('integration-runtime.webhooks.dedupe_ttl_seconds', 604800);
        $claimTtl = (int) $config->get('integration-runtime.webhooks.claim_ttl_seconds', 120);
        $done = 'integration-runtime:webhook:' . $event->deliveryId;
        $claim = 'integration-runtime:webhook-claim:' . $event->deliveryId;

        // Acknowledge only work that finished. A delivery still being handled
        // (or whose worker died mid-way) holds a short claim and gets a 429,
        // which the runtime retries; the claim expires if the worker is gone.
        if ($store->has($done)) {
            return new Response('', 200);
        }
        if (! $store->add($claim, 1, $claimTtl)) {
            return new Response('', 429);
        }

        try {
            $events->dispatch(new WebhookReceived($event));
            if ($event->eventType === WebhookEvent::ACCOUNTING_DOCUMENT_STATUS_CHANGED) {
                $events->dispatch(new AccountingDocumentStatusChanged($event->tenantId, $event->connectionId(), $event->sequence(), $event->document, $event));
            }
            // Literal event types, not SDK constants: they also work with an
            // SDK older than 1.5.0, which accepts these as unknown types.
            if (in_array($event->eventType, self::CONNECTION_EVENTS, true)) {
                $events->dispatch(ConnectionStatusChanged::fromWebhook($event));
                if ($event->eventType === 'connection.reconnect_required') {
                    $events->dispatch(ConnectionReconnectRequired::fromWebhook($event));
                }
            }
            // A literal too: older SDKs accept it as an unknown type.
            if ($event->eventType === 'meeting.artifacts_ready') {
                $events->dispatch(MeetingArtifactsReady::fromWebhook($event));
            }
            if ($event->eventType === 'accounting.mapping.ready') {
                $events->dispatch(AccountingMappingReady::fromWebhook($event));
            }
            if ($event->eventType === 'connection.health_changed') {
                $events->dispatch(ConnectionHealthChanged::fromWebhook($event));
            }
            if ($event->eventType === 'context.index.ready') {
                $events->dispatch(ContextIndexReady::fromWebhook($event));
            }
            if ($event->eventType === 'context.record.changed') {
                $events->dispatch(ContextRecordChanged::fromWebhook($event));
            }
            if ($event->eventType === 'context.record.created') {
                $events->dispatch(ContextRecordCreated::fromWebhook($event));
            }
            if (in_array($event->eventType, self::EMAIL_MESSAGE_EVENTS, true)) {
                $events->dispatch(EmailMessageChanged::fromWebhook($event));
            }
            if ($event->eventType === 'email.sync.reset' || $event->eventType === 'email.sync.lost') {
                $events->dispatch(EmailSyncInterrupted::fromWebhook($event));
            }
            if (str_starts_with($event->eventType, 'shipping.shipment.')) {
                $events->dispatch(ShippingShipmentChanged::fromWebhook($event));
            }
            if ($event->eventType === 'shipping.tracking.updated') {
                $events->dispatch(ShippingTrackingUpdated::fromWebhook($event));
            }
            if ($event->eventType === 'webhook.test') {
                $data = $event->payload['data'] ?? null;
                $test = is_array($data) && is_array($data['test'] ?? null) ? $data['test'] : [];
                $key = $test['endpoint_key'] ?? null;
                $events->dispatch(new WebhookTestReceived($event->tenantId, is_string($key) ? $key : null, $event));
            }
            $jobId = $event->jobId();
            $status = $event->job['status'] ?? null;
            if ($jobId !== null && is_string($status)) {
                // Fire from the job as it is now, not the delivery's frozen
                // snapshot: the snapshot has no `result` (where the QuickBooks
                // ID is published), and a delayed delivery can be older than
                // the job (dead_lettered, then manually_resolved).
                // No 429 sleep here: it would outlive the claim. A throw makes
                // the runtime redeliver later.
                $current = (new Jobs($client->withoutRetry()))->find($event->tenantId, $jobId);
                $finished = Factory::forStatus($event->tenantId, $jobId, $current->status, 'webhook', $current->raw);
                if ($finished !== null) {
                    $events->dispatch($finished);
                }
            }
        } catch (\Throwable $e) {
            // Let the runtime retry this delivery rather than lose it.
            $store->forget($claim);
            throw $e;
        }

        $store->put($done, 1, $ttl);
        $store->forget($claim);

        return new Response('', 200);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
