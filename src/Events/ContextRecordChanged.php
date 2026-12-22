<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * A customer your app watches changed in the accounting system
 * (`context.record.changed`): read its summary again with
 * `IntegrationRuntime::context()->summary()`. Delivered only when the webhook
 * endpoint lists the event (it is opt-in).
 *
 * It carries no customer data. Deliveries can repeat and arrive out of order:
 * skip one whose `sequence` is not higher than the last one you handled for
 * the customer. `merged`, `deactivated` and `deleted` end the watch.
 */
class ContextRecordChanged
{
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly ?string $providerKey,
        public readonly ?string $providerAccountId,
        public readonly ?string $category,
        public readonly ?string $recordType,
        public readonly string $providerRef,
        public readonly ?int $sequence,
        public readonly ?string $change,
        public readonly ?string $mergedInto,
        public readonly WebhookEvent $event,
    ) {}

    /** Whether the watch is over: the customer was merged, deactivated or deleted. */
    public function watchEnded(): bool
    {
        return in_array($this->change, ['merged', 'deactivated', 'deleted'], true);
    }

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

        return new static(
            $event->tenantId,
            $string('connection_id') ?? '',
            $string('provider_key'),
            $string('provider_account_id'),
            $string('category'),
            $string('record_type'),
            $string('provider_ref') ?? '',
            is_int($data['sequence'] ?? null) ? $data['sequence'] : null,
            $string('change'),
            $string('merged_into'),
            $event,
        );
    }
}
