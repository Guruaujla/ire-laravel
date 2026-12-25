<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Tests;

use Ezee\IntegrationRuntime\Context;
use Ezee\IntegrationRuntime\Laravel\Events\AccountingDocumentStatusChanged;
use Ezee\IntegrationRuntime\Laravel\Events\AccountingMappingReady;
use Ezee\IntegrationRuntime\Laravel\Events\ConnectionHealthChanged;
use Ezee\IntegrationRuntime\Laravel\Events\ConnectionReconnectRequired;
use Ezee\IntegrationRuntime\Laravel\Events\ConnectionStatusChanged;
use Ezee\IntegrationRuntime\Laravel\Events\ContextIndexReady;
use Ezee\IntegrationRuntime\Laravel\Events\ContextRecordChanged;
use Ezee\IntegrationRuntime\Laravel\Events\ContextRecordCreated;
use Ezee\IntegrationRuntime\Laravel\Events\EmailMessageChanged;
use Ezee\IntegrationRuntime\Laravel\Events\EmailSyncInterrupted;
use Ezee\IntegrationRuntime\Laravel\Events\MeetingArtifactsReady;
use Ezee\IntegrationRuntime\Laravel\Events\SyncJobCompleted;
use Ezee\IntegrationRuntime\Laravel\Events\SyncJobDeadLettered;
use Ezee\IntegrationRuntime\Laravel\Events\SyncJobFailed;
use Ezee\IntegrationRuntime\Laravel\Events\SyncJobResolved;
use Ezee\IntegrationRuntime\Laravel\Events\ShippingShipmentChanged;
use Ezee\IntegrationRuntime\Laravel\Events\ShippingTrackingUpdated;
use Ezee\IntegrationRuntime\Laravel\Events\WebhookReceived;
use Ezee\IntegrationRuntime\Laravel\Events\WebhookTestReceived;
use Ezee\IntegrationRuntime\Laravel\Facades\IntegrationRuntime;
use Ezee\IntegrationRuntime\Signer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

final class WebhookTest extends TestCase
{
    private static function body(string $deliveryId = 'dlv_1', string $status = 'completed'): string
    {
        return json_encode([
            'schema_version' => 1,
            'delivery_id' => $deliveryId,
            'event_id' => 'job_1:sync_job.' . $status,
            'event_type' => $status === 'completed' ? 'sync_job.completed' : 'sync_job.dead_lettered',
            'occurred_at' => '2026-10-26T09:00:00.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => ['sync_job' => [
                'id' => 'job_1', 'status' => $status, 'operation_key' => 'quickbooks.invoice.create',
                'object_type' => 'invoice', 'connection_id' => 'c1', 'provider_key' => 'quickbooks',
                'external_object_id' => null, 'attempt_count' => 1,
                'last_error_code' => $status === 'completed' ? null : 'invoice_payload_conflict',
                'created_at' => '2026-10-26T08:59:58.000Z', 'completed_at' => '2026-10-26T09:00:00.000Z',
            ]],
        ], JSON_THROW_ON_ERROR);
    }

    /** The job read the receiver makes for a completion: the ID is in result.external_id. */
    private function jobReads(int $count, string $status = 'completed'): void
    {
        $read = self::runtimeJson(200, [
            'id' => 'job_1', 'status' => $status, 'operation_key' => 'quickbooks.invoice.create',
            'external_object_id' => null,
            'last_error_code' => $status === 'completed' ? null : 'invoice_payload_conflict',
            'result' => $status === 'completed' ? ['external_id' => '1042'] : null,
        ]);
        $this->fakeRuntime(...array_fill(0, $count, $read));
    }

    /** Sign the way src/outbound/sign.ts does (the PHP SDK's verifier is pinned to it). */
    private function deliver(string $body, string $target = '/integration-runtime/webhooks', ?string $secret = null): TestResponse
    {
        $timestamp = (string) time();
        $nonce = Signer::generateNonce();
        $signature = Signer::base64UrlEncode(hash_hmac(
            'sha256',
            Signer::computeCanonicalPayload('POST', $target, $timestamp, $nonce, $body),
            Signer::decodeSecret($secret ?? self::WEBHOOK_SECRET),
            true,
        ));

        return $this->call('POST', $target, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_IR_TIMESTAMP' => $timestamp,
            'HTTP_X_IR_NONCE' => $nonce,
            'HTTP_X_IR_SIGNATURE' => $signature,
            'HTTP_X_IR_KEY_ID' => 'whk_test',
        ], $body);
    }

    public function test_verified_delivery_fires_events_once(): void
    {
        $this->jobReads(1);
        Event::fake();
        $this->deliver(self::body())->assertOk();
        $this->deliver(self::body())->assertOk(); // redelivery, same delivery_id

        Event::assertDispatchedTimes(WebhookReceived::class, 1);
        Event::assertDispatchedTimes(SyncJobCompleted::class, 1);
        Event::assertDispatched(SyncJobCompleted::class, fn(SyncJobCompleted $e) => $e->tenantId === 'tnt_1'
            && $e->jobId === 'job_1'
            && $e->externalObjectId === '1042'
            && $e->operationKey === 'quickbooks.invoice.create'
            && $e->source === 'webhook');
    }

    public function test_neutral_document_status_fires_its_event_without_a_job_read(): void
    {
        $this->fakeRuntime(); // any runtime call would fail the test
        Event::fake();
        $body = json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_doc',
            'event_id' => 'evt_1:accounting.document.status_changed',
            'event_type' => 'accounting.document.status_changed',
            'occurred_at' => '2026-10-28T10:00:00.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'callback_epoch' => 1,
            'data' => ['connection_id' => 'c1', 'sequence' => 4, 'document' => [
                'provider_key' => 'quickbooks', 'document_type' => 'invoice', 'erp_id' => 'INV-1',
                'provider_id' => '101', 'revision' => '3', 'status' => 'paid', 'balance' => '0.00',
            ]],
        ], JSON_THROW_ON_ERROR);
        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk(); // redelivery, same delivery_id

        Event::assertDispatchedTimes(AccountingDocumentStatusChanged::class, 1);
        Event::assertDispatched(AccountingDocumentStatusChanged::class, fn(AccountingDocumentStatusChanged $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'c1'
            && $e->sequence === 4
            && $e->document['erp_id'] === 'INV-1'
            && $e->document['status'] === 'paid');
        Event::assertNotDispatched(SyncJobCompleted::class);
    }

    /** @param array<string, mixed> $connection */
    private static function connectionBody(string $deliveryId, string $type, array $connection): string
    {
        return json_encode([
            'schema_version' => 1,
            'delivery_id' => $deliveryId,
            'event_id' => 'connection:0190d3c4-8e21-7f3a-9b64-2c1f5a8e4d07',
            'event_type' => $type,
            'occurred_at' => '2026-11-09T12:00:00.005Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => ['connection' => $connection],
        ], JSON_THROW_ON_ERROR);
    }

    public function test_reconnect_required_fires_both_connection_events_without_a_read(): void
    {
        $this->fakeRuntime(); // any runtime call would fail the test
        Event::fake();
        $body = self::connectionBody('dlv_conn_1', 'connection.reconnect_required', [
            'id' => 'conn_1', 'provider_key' => 'quickbooks', 'status' => 'reconnect_required',
            'previous_status' => 'connected', 'reason' => 'invalid_grant',
        ]);
        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk(); // redelivery, same delivery_id

        Event::assertDispatchedTimes(ConnectionStatusChanged::class, 1);
        Event::assertDispatchedTimes(ConnectionReconnectRequired::class, 1);
        Event::assertDispatched(ConnectionReconnectRequired::class, fn(ConnectionReconnectRequired $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->providerKey === 'quickbooks'
            && $e->status === 'reconnect_required'
            && $e->previousStatus === 'connected'
            && $e->reason === 'invalid_grant');
        Event::assertNotDispatched(SyncJobCompleted::class);
    }

    public function test_connected_and_disconnected_fire_only_the_status_event(): void
    {
        $this->fakeRuntime();
        Event::fake();
        $this->deliver(self::connectionBody('dlv_conn_2', 'connection.connected', [
            'id' => 'conn_2', 'provider_key' => 'xero', 'status' => 'connected', 'previous_status' => null, 'reason' => null,
        ]))->assertOk();
        $this->deliver(self::connectionBody('dlv_conn_3', 'connection.disconnected', [
            'id' => 'conn_2', 'provider_key' => 'xero', 'status' => 'disconnected', 'previous_status' => 'connected', 'reason' => 'disconnect',
        ]))->assertOk();

        Event::assertDispatchedTimes(ConnectionStatusChanged::class, 2);
        Event::assertDispatched(ConnectionStatusChanged::class, fn(ConnectionStatusChanged $e) => $e->status === 'connected' && $e->previousStatus === null);
        Event::assertDispatched(ConnectionStatusChanged::class, fn(ConnectionStatusChanged $e) => $e->status === 'disconnected' && $e->reason === 'disconnect');
        Event::assertNotDispatched(ConnectionReconnectRequired::class);
    }

    public function test_meeting_artifacts_ready_fires_its_event_without_a_read(): void
    {
        $this->fakeRuntime(); // any runtime call would fail the test
        Event::fake();
        $recording = [
            'artifact_id' => 'conferenceRecords/a/recordings/r', 'state' => 'ready',
            'started_at' => '2026-11-21T15:01:10Z', 'ended_at' => '2026-11-21T15:31:38Z',
            'view_url' => 'https://drive.google.com/file/d/1AbC/view', 'provider_file_id' => '1AbC',
        ];
        $body = json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_meet_1',
            'event_id' => 'mtg_1:artifacts:final',
            'event_type' => 'meeting.artifacts_ready',
            'occurred_at' => '2026-11-21T15:45:02.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => ['meeting' => [
                'meeting_ref' => 'mtg_1', 'external_ref' => 'APPT-7', 'connection_id' => 'conn_1',
                'provider_key' => 'google-meet', 'stage' => 'final', 'status' => 'available',
                'reason' => null, 'final' => true, 'recordings' => [$recording], 'transcripts' => [],
                'checked_at' => '2026-11-21T15:45:02.000Z',
            ]],
        ], JSON_THROW_ON_ERROR);
        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk(); // redelivery, same delivery_id

        Event::assertDispatchedTimes(MeetingArtifactsReady::class, 1);
        Event::assertDispatched(MeetingArtifactsReady::class, fn(MeetingArtifactsReady $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->meetingRef === 'mtg_1'
            && $e->externalRef === 'APPT-7'
            && $e->providerKey === 'google-meet'
            && $e->stage === 'final'
            && $e->status === 'available'
            && $e->reason === null
            && $e->final === true
            && $e->recordings === [$recording]
            && $e->transcripts === []
            && $e->event->meetingRef() === 'mtg_1'
            && $e->event->meetingArtifactsStage() === 'final'
            && $e->event->connectionId() === 'conn_1');
        Event::assertNotDispatched(ConnectionStatusChanged::class);
        Event::assertNotDispatched(SyncJobCompleted::class);
    }

    public function test_a_mapping_ready_delivery_fires_accounting_mapping_ready_once(): void
    {
        $this->fakeRuntime();
        Event::fake();
        $body = json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_ready',
            'event_id' => 'conn_1:accounting.mapping.ready:abc',
            'event_type' => 'accounting.mapping.ready',
            'occurred_at' => '2026-12-04T09:00:00.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => [
                'connection_id' => 'conn_1',
                'provider_key' => 'quickbooks',
                'provider_account_id' => '9341458526548316',
                'ready_at' => '2026-12-04T08:59:30.000Z',
                'mappings' => [['kind' => 'customer', 'erp_code' => 'C-123', 'waiting_writes' => 4]],
                'more' => false,
            ],
        ], JSON_THROW_ON_ERROR);
        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk(); // redelivery, same delivery_id

        Event::assertDispatchedTimes(AccountingMappingReady::class, 1);
        Event::assertDispatched(AccountingMappingReady::class, fn(AccountingMappingReady $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->providerKey === 'quickbooks'
            && $e->providerAccountId === '9341458526548316'
            && $e->mappings === [['kind' => 'customer', 'erp_code' => 'C-123', 'waiting_writes' => 4]]
            && $e->more === false);
        Event::assertNotDispatched(SyncJobCompleted::class);
    }

    public function test_a_health_delivery_fires_connection_health_changed_once(): void
    {
        $this->fakeRuntime();
        Event::fake();
        $body = json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_health',
            'event_id' => 'connection_health:0190d3e1-5a20-7a00-8b11-1c2d3e4f5a6b',
            'event_type' => 'connection.health_changed',
            'occurred_at' => '2026-12-21T12:00:00.005Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => ['connection' => [
                'id' => 'conn_1',
                'provider_key' => 'fusionpbx',
                'health' => 'failing',
                'last_error_code' => 'telephony.provider_unavailable',
            ]],
        ], JSON_THROW_ON_ERROR);
        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk(); // redelivery, same delivery_id
        Event::assertDispatchedTimes(ConnectionHealthChanged::class, 1);
        Event::assertDispatched(ConnectionHealthChanged::class, fn(ConnectionHealthChanged $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->providerKey === 'fusionpbx'
            && $e->health === 'failing'
            && $e->isFailing()
            && $e->lastErrorCode === 'telephony.provider_unavailable'
            && $e->occurredAt === '2026-12-21T12:00:00.005Z');
        Event::assertNotDispatched(ConnectionStatusChanged::class);
        Event::assertNotDispatched(SyncJobCompleted::class);
    }

    public function test_context_index_ready_fires_its_event_once(): void
    {
        $this->fakeRuntime(); // any runtime call would fail the test
        Event::fake();
        $body = json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_context',
            'event_id' => 'conn_1:context.index.ready:accounting:1766300000000',
            'event_type' => 'context.index.ready',
            'occurred_at' => '2026-12-21T10:15:03.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => [
                'connection_id' => 'conn_1',
                'provider_key' => 'quickbooks',
                'provider_account_id' => '9341458526548316',
                'category' => 'accounting',
                'record_count' => 1250,
                'built_at' => '2026-12-21T10:15:02.118Z',
            ],
        ], JSON_THROW_ON_ERROR);
        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk(); // redelivery, same delivery_id

        Event::assertDispatchedTimes(WebhookReceived::class, 1);
        Event::assertDispatchedTimes(ContextIndexReady::class, 1);
        Event::assertDispatched(ContextIndexReady::class, fn(ContextIndexReady $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->providerKey === 'quickbooks'
            && $e->providerAccountId === '9341458526548316'
            && $e->category === 'accounting'
            && $e->recordCount === 1250
            && $e->builtAt === '2026-12-21T10:15:02.118Z'
            && $e->event->deliveryId === 'dlv_context');
        foreach ([
            AccountingDocumentStatusChanged::class, AccountingMappingReady::class,
            ConnectionHealthChanged::class, ConnectionReconnectRequired::class, ConnectionStatusChanged::class,
            MeetingArtifactsReady::class, SyncJobCompleted::class, SyncJobDeadLettered::class,
            SyncJobFailed::class, SyncJobResolved::class, WebhookTestReceived::class,
        ] as $other) {
            Event::assertNotDispatched($other);
        }
    }

    public function test_context_record_changed_fires_its_event_once(): void
    {
        $this->fakeRuntime(); // any runtime call would fail the test
        Event::fake();
        $body = json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_context',
            'event_id' => 'conn_1:context.record.changed:customer:58:1766300000001',
            'event_type' => 'context.record.changed',
            'occurred_at' => '2026-12-21T10:15:03.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => [
                'connection_id' => 'conn_1',
                'provider_key' => 'quickbooks',
                'provider_account_id' => '9341458526548316',
                'category' => 'accounting',
                'record_type' => 'customer',
                'provider_ref' => '58',
                'sequence' => 1766300000001,
                'change' => 'merged',
                'merged_into' => '61',
            ],
        ], JSON_THROW_ON_ERROR);
        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk(); // redelivery, same delivery_id

        Event::assertDispatchedTimes(WebhookReceived::class, 1);
        Event::assertDispatchedTimes(ContextRecordChanged::class, 1);
        Event::assertDispatched(ContextRecordChanged::class, fn(ContextRecordChanged $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->providerKey === 'quickbooks'
            && $e->providerAccountId === '9341458526548316'
            && $e->category === 'accounting'
            && $e->recordType === 'customer'
            && $e->providerRef === '58'
            && $e->sequence === 1766300000001
            && $e->change === 'merged'
            && $e->mergedInto === '61'
            && $e->watchEnded()
            && $e->event->deliveryId === 'dlv_context');
        foreach ([
            AccountingDocumentStatusChanged::class, AccountingMappingReady::class,
            ContextIndexReady::class, ConnectionHealthChanged::class, ConnectionReconnectRequired::class, ConnectionStatusChanged::class,
            MeetingArtifactsReady::class, SyncJobCompleted::class, SyncJobDeadLettered::class,
            SyncJobFailed::class, SyncJobResolved::class, WebhookTestReceived::class,
        ] as $other) {
            Event::assertNotDispatched($other);
        }
    }

    public function test_context_record_created_fires_its_event_once(): void
    {
        $this->fakeRuntime(); // any runtime call would fail the test
        Event::fake();
        $body = json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_context',
            'event_id' => 'conn_1:context.record.created:9341458526548316:customer:901',
            'event_type' => 'context.record.created',
            'occurred_at' => '2026-12-21T10:15:03.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => [
                'connection_id' => 'conn_1',
                'provider_key' => 'quickbooks',
                'provider_account_id' => '9341458526548316',
                'category' => 'accounting',
                'record_type' => 'customer',
                'provider_ref' => '901',
            ],
        ], JSON_THROW_ON_ERROR);
        $this->deliver($body)->assertOk();
        $this->deliver($body)->assertOk(); // redelivery, same delivery_id

        Event::assertDispatchedTimes(WebhookReceived::class, 1);
        Event::assertDispatchedTimes(ContextRecordCreated::class, 1);
        Event::assertDispatched(ContextRecordCreated::class, fn(ContextRecordCreated $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->providerKey === 'quickbooks'
            && $e->providerAccountId === '9341458526548316'
            && $e->category === 'accounting'
            && $e->recordType === 'customer'
            && $e->providerRef === '901'
            && $e->event->deliveryId === 'dlv_context');
        foreach ([
            AccountingDocumentStatusChanged::class, AccountingMappingReady::class,
            ContextIndexReady::class, ContextRecordChanged::class, ConnectionHealthChanged::class, ConnectionReconnectRequired::class, ConnectionStatusChanged::class,
            MeetingArtifactsReady::class, SyncJobCompleted::class, SyncJobDeadLettered::class,
            SyncJobFailed::class, SyncJobResolved::class, WebhookTestReceived::class,
        ] as $other) {
            Event::assertNotDispatched($other);
        }
    }

    private static function emailBody(string $type, array $data): string
    {
        return json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_' . $type,
            'event_id' => 'conn_1:' . $type . ':1',
            'event_type' => $type,
            'occurred_at' => '2026-12-24T10:15:03.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => ['connection_id' => 'conn_1', 'provider_key' => 'microsoft-mail', 'provider_account_id' => 'org:person'] + $data,
        ], JSON_THROW_ON_ERROR);
    }

    public function test_email_message_events_fire_one_event_with_the_change(): void
    {
        $this->fakeRuntime(); // any runtime call would fail the test
        Event::fake();
        $change = ['provider_message_id' => 'AAk', 'change_version' => 'v1', 'changed_at' => '2026-12-24T10:15:00.000Z'];
        $state = ['thread_id' => 'thr', 'received_at' => '2026-12-24T10:14:54.000Z', 'is_read' => false, 'summary' => ['subject' => 'Hi']];
        $received = self::emailBody('email.message.received', $change + $state);
        $this->deliver($received)->assertOk();
        $this->deliver($received)->assertOk(); // redelivery, same delivery_id
        $this->deliver(self::emailBody('email.message.removed', $change))->assertOk();

        Event::assertDispatchedTimes(EmailMessageChanged::class, 2);
        Event::assertDispatched(EmailMessageChanged::class, fn(EmailMessageChanged $e) => $e->change === 'received'
            && $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->providerMessageId === 'AAk'
            && $e->changeVersion === 'v1'
            && $e->changedAt === '2026-12-24T10:15:00.000Z'
            && $e->threadId === 'thr'
            && $e->receivedAt === '2026-12-24T10:14:54.000Z'
            && $e->isRead === false
            && $e->summary === ['subject' => 'Hi']
            && $e->providerKey === 'microsoft-mail'
            && $e->providerAccountId === 'org:person');
        Event::assertDispatched(EmailMessageChanged::class, fn(EmailMessageChanged $e) => $e->change === 'removed'
            && $e->threadId === null && $e->receivedAt === null && $e->isRead === null && $e->summary === null);
        Event::assertNotDispatched(EmailSyncInterrupted::class);
    }

    public function test_email_sync_events_fire_one_event_with_the_last_good_time(): void
    {
        $this->fakeRuntime(); // any runtime call would fail the test
        Event::fake();
        $this->deliver(self::emailBody('email.sync.reset', ['last_good_at' => '2026-12-24T09:02:10.000Z']))->assertOk();
        $this->deliver(self::emailBody('email.sync.lost', ['last_good_at' => null]))->assertOk();

        Event::assertDispatchedTimes(EmailSyncInterrupted::class, 2);
        Event::assertDispatched(EmailSyncInterrupted::class, fn(EmailSyncInterrupted $e) => ! $e->lost
            && $e->connectionId === 'conn_1' && $e->lastGoodAt === '2026-12-24T09:02:10.000Z');
        Event::assertDispatched(EmailSyncInterrupted::class, fn(EmailSyncInterrupted $e) => $e->lost && $e->lastGoodAt === null);
        Event::assertNotDispatched(EmailMessageChanged::class);
    }

    public function test_context_returns_the_sdk_class_on_the_configured_client(): void
    {
        $transport = $this->fakeRuntime(self::runtimeJson(200, ['results' => [], 'invalid' => []]));
        $context = IntegrationRuntime::context();

        self::assertInstanceOf(Context::class, $context);
        self::assertSame(['results' => [], 'invalid' => []], $context->lookup('tnt_1', ['+16045550101']));
        self::assertSame('/v1/context/lookups', $transport->requests[0]->getUri()->getPath());
        self::assertSame('app_erp', $transport->requests[0]->getHeaderLine('X-IR-App-Id'));
    }

    public function test_the_test_event_is_acknowledged_and_fires_its_event(): void
    {
        $this->fakeRuntime();
        Event::fake();
        $this->deliver(json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_test',
            'event_id' => 'webhook.test:0190d3d0-2b10-7f00-9a11-5c6d7e8f9a0b',
            'event_type' => 'webhook.test',
            'occurred_at' => '2026-08-04T09:15:00.120Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => ['test' => ['endpoint_key' => 'primary', 'requested_by' => 'developer']],
        ], JSON_THROW_ON_ERROR))->assertOk();

        Event::assertDispatched(WebhookTestReceived::class, fn(WebhookTestReceived $e) => $e->tenantId === 'tnt_1' && $e->endpointKey === 'primary');
        Event::assertDispatchedTimes(WebhookReceived::class, 1);
        Event::assertNotDispatched(ConnectionStatusChanged::class);
    }

    public function test_dead_letter_maps_to_its_event(): void
    {
        $this->jobReads(1, 'dead_lettered');
        Event::fake();
        $this->deliver(self::body('dlv_2', 'dead_lettered'))->assertOk();
        Event::assertDispatched(SyncJobDeadLettered::class, fn(SyncJobDeadLettered $e) => $e->lastErrorCode === 'invoice_payload_conflict');
    }

    public function test_a_delayed_delivery_fires_the_current_state(): void
    {
        // The job was dead-lettered, then an operator resolved it; the
        // dead_lettered delivery arrives afterwards.
        $this->jobReads(1, 'manually_resolved');
        Event::fake();
        $this->deliver(self::body('dlv_6', 'dead_lettered'))->assertOk();
        Event::assertNotDispatched(SyncJobDeadLettered::class);
        Event::assertDispatched(SyncJobResolved::class);
    }

    public function test_bad_signature_is_401_and_fires_nothing(): void
    {
        Event::fake();
        $this->deliver(self::body(), secret: 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA')->assertStatus(401);
        Event::assertNotDispatched(WebhookReceived::class);
        Event::assertNotDispatched(SyncJobCompleted::class);
    }

    public function test_query_string_is_part_of_the_signed_target(): void
    {
        $this->jobReads(1);
        Event::fake();
        $this->deliver(self::body('dlv_3'), '/integration-runtime/webhooks?source=ir')->assertOk();
        Event::assertDispatched(SyncJobCompleted::class);
    }

    public function test_listener_failure_lets_the_runtime_redeliver(): void
    {
        $this->jobReads(2);
        Event::listen(SyncJobCompleted::class, function (): void {
            throw new \RuntimeException('database down');
        });
        $this->withoutExceptionHandling();
        try {
            $this->deliver(self::body('dlv_4'));
            self::fail('expected the listener failure to surface');
        } catch (\RuntimeException) {
        }
        Event::fake();
        $this->deliver(self::body('dlv_4'))->assertOk();
        Event::assertDispatched(SyncJobCompleted::class);
    }

    public function test_delivery_in_progress_is_not_acknowledged(): void
    {
        $this->jobReads(1);
        Event::fake();
        // A worker holds the claim (still running, or killed before finishing).
        Cache::add('integration-runtime:webhook-claim:dlv_5', 1, 120);
        $this->deliver(self::body('dlv_5'))->assertStatus(429);
        Event::assertNotDispatched(SyncJobCompleted::class);

        // Once the claim is gone the retry is processed, then deduped.
        Cache::forget('integration-runtime:webhook-claim:dlv_5');
        $this->deliver(self::body('dlv_5'))->assertOk();
        $this->deliver(self::body('dlv_5'))->assertOk();
        Event::assertDispatchedTimes(SyncJobCompleted::class, 1);
        self::assertFalse(Cache::has('integration-runtime:webhook-claim:dlv_5'));
    }

    public function testShippingDeliveriesFireTheirEvents(): void
    {
        Event::fake();
        $deliver = fn(string $type, array $data) => $this->deliver(json_encode([
            'schema_version' => 1,
            'delivery_id' => 'dlv_' . $type,
            'event_id' => 'evt_' . $type,
            'event_type' => $type,
            'occurred_at' => '2026-12-25T10:15:03.000Z',
            'app_id' => 'app_erp',
            'tenant_id' => 'tnt_1',
            'data' => ['connection_id' => 'conn_1', 'provider_key' => 'ups'] + $data,
        ], JSON_THROW_ON_ERROR))->assertOk();
        $deliver('shipping.shipment.void_failed', [
            'shipment_id' => 'shp_1',
            'error_code' => 'shipping.carrier_refused',
            'retry_shipment_id' => null,
        ]);
        $deliver('shipping.tracking.updated', [
            'shipment_id' => null,
            'tracking_number' => '1Z0001',
            'status' => 'delivered',
        ]);

        Event::assertDispatchedTimes(ShippingShipmentChanged::class, 1);
        Event::assertDispatched(ShippingShipmentChanged::class, fn(ShippingShipmentChanged $e) => $e->tenantId === 'tnt_1'
            && $e->connectionId === 'conn_1'
            && $e->providerKey === 'ups'
            && $e->shipmentId === 'shp_1'
            && $e->change === 'void_failed'
            && !$e->isUncertain()
            && $e->errorCode === 'shipping.carrier_refused'
            && $e->retryShipmentId === null);
        Event::assertDispatchedTimes(ShippingTrackingUpdated::class, 1);
        Event::assertDispatched(ShippingTrackingUpdated::class, fn(ShippingTrackingUpdated $e) => $e->connectionId === 'conn_1'
            && $e->shipmentId === null
            && $e->trackingNumber === '1Z0001'
            && $e->status === 'delivered');
    }
}
