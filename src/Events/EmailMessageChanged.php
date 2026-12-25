<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * A message arrived in, changed in or left the Inbox of a connected mailbox
 * (`email.message.received`, `email.message.updated`, `email.message.removed`;
 * `$change` is `received`, `updated` or `removed`). Delivered only when the
 * webhook endpoint lists the event (it is opt-in).
 *
 * It carries ids and times, never the message. Ignore an event whose
 * `$changedAt` is older than what you hold for that message.
 */
class EmailMessageChanged
{
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly string $change,
        public readonly string $providerMessageId,
        public readonly ?string $changeVersion,
        public readonly ?string $changedAt,
        public readonly ?string $threadId,
        public readonly ?string $receivedAt,
        public readonly ?bool $isRead,
        public readonly ?string $providerKey,
        public readonly ?string $providerAccountId,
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

        return new static(
            $event->tenantId,
            $string('connection_id') ?? '',
            substr($event->eventType, strlen('email.message.')),
            $string('provider_message_id') ?? '',
            $string('change_version'),
            $string('changed_at'),
            $string('thread_id'),
            $string('received_at'),
            isset($data['is_read']) && is_bool($data['is_read']) ? $data['is_read'] : null,
            $string('provider_key'),
            $string('provider_account_id'),
            $event,
        );
    }
}
