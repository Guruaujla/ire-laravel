<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * Mappings that earlier writes were refused for (`accounting.mapping_missing`)
 * were fixed (`accounting.mapping.ready`). Delivered only when the webhook
 * endpoint lists the event (it is opt-in).
 *
 * Resend the outbox rows waiting on each listed mapping once, each with the
 * same idempotency key it was refused under. One event lists up to 100 mappings of one connection;
 * `more` is true when others were readied too: read
 * `IntegrationRuntime::accounting()->waitingWrites($tenantId, $connectionId, 'ready')`
 * for the full list and the waiting ERP ids. The delivery can repeat.
 */
class AccountingMappingReady
{
    /**
     * @param list<array{kind: string, erp_code: string, waiting_writes: int}> $mappings
     */
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly ?string $providerKey,
        public readonly ?string $providerAccountId,
        public readonly ?string $readyAt,
        public readonly array $mappings,
        public readonly bool $more,
        public readonly WebhookEvent $event,
    ) {}

    /**
     * @internal Built by the webhook controller from a verified delivery.
     *
     * Reads `data` from the verified body, so it works with every SDK version
     * that accepts the event type.
     */
    public static function fromWebhook(WebhookEvent $event): static
    {
        $data = $event->payload['data'] ?? null;
        $data = is_array($data) ? $data : [];
        $string = static fn(string $key): ?string => isset($data[$key]) && is_string($data[$key]) ? $data[$key] : null;
        $mappings = [];
        foreach (is_array($data['mappings'] ?? null) ? $data['mappings'] : [] as $m) {
            if (is_array($m) && is_string($m['kind'] ?? null) && is_string($m['erp_code'] ?? null)) {
                $mappings[] = [
                    'kind' => $m['kind'],
                    'erp_code' => $m['erp_code'],
                    'waiting_writes' => is_int($m['waiting_writes'] ?? null) ? $m['waiting_writes'] : 0,
                ];
            }
        }

        return new static(
            $event->tenantId,
            $string('connection_id') ?? '',
            $string('provider_key'),
            $string('provider_account_id'),
            $string('ready_at'),
            $mappings,
            ($data['more'] ?? false) === true,
            $event,
        );
    }
}
