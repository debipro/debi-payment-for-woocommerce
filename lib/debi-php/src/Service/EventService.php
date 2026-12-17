<?php

declare(strict_types=1);

namespace Debi\Service;

use Debi\Collection;
use Debi\RequestOptions;
use Debi\Resource\Event;
use Debi\Resource\WebhookMessage;

/**
 * Operations on `/v1/events`.
 */
final class EventService extends AbstractService
{
    private const BASE = '/v1/events';

    /**
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function all(array $params = [], array|RequestOptions|null $opts = null): Collection
    {
        return $this->requestCollection(self::BASE, $params, $opts);
    }

    /**
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function retrieve(string $id, array $params = [], array|RequestOptions|null $opts = null): Event
    {
        /** @var Event $obj */
        $obj = $this->request('GET', self::BASE . '/' . $id, $params, $opts);
        return $obj;
    }

    /**
     * Queue a new delivery to every enabled webhook endpoint subscribed to the
     * event's type. Events older than 30 days cannot be resent.
     *
     * @param array<string,mixed>|RequestOptions|null $opts
     * @return list<WebhookMessage> one pending delivery per matching endpoint
     */
    public function resend(string $id, array|RequestOptions|null $opts = null): array
    {
        /** @var list<WebhookMessage> $messages */
        $messages = $this->customAction('resend', self::BASE, $id, [], $opts)['data'];
        return $messages;
    }
}
