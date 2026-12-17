<?php

declare(strict_types=1);

namespace Debi\Service;

use Debi\Collection;
use Debi\RequestOptions;
use Debi\Resource\WebhookEndpoint;
use Debi\Resource\WebhookMessage;

/**
 * Operations on `/v1/webhooks` and their deliveries under `/v1/webhook_messages`.
 */
final class WebhookEndpointService extends AbstractService
{
    private const BASE = '/v1/webhooks';
    private const MESSAGES_BASE = '/v1/webhook_messages';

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
    public function retrieve(string $id, array $params = [], array|RequestOptions|null $opts = null): WebhookEndpoint
    {
        /** @var WebhookEndpoint $obj */
        $obj = $this->request('GET', self::BASE . '/' . $id, $params, $opts);
        return $obj;
    }

    /**
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function create(array $params, array|RequestOptions|null $opts = null): WebhookEndpoint
    {
        /** @var WebhookEndpoint $obj */
        $obj = $this->request('POST', self::BASE, $params, $opts);
        return $obj;
    }

    /**
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function update(string $id, array $params, array|RequestOptions|null $opts = null): WebhookEndpoint
    {
        /** @var WebhookEndpoint $obj */
        $obj = $this->request('PUT', self::BASE . '/' . $id, $params, $opts);
        return $obj;
    }

    /**
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function delete(string $id, array|RequestOptions|null $opts = null): void
    {
        $this->request('DELETE', self::BASE . '/' . $id, [], $opts);
    }

    /**
     * Deliveries made to this endpoint.
     *
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function messages(string $id, array $params = [], array|RequestOptions|null $opts = null): Collection
    {
        return $this->requestCollection(self::BASE . '/' . $id . '/messages', $params, $opts);
    }

    /**
     * Queue a new delivery attempt for a message that is not `pending`.
     *
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function resendMessage(string $messageId, array|RequestOptions|null $opts = null): WebhookMessage
    {
        /** @var WebhookMessage $obj */
        $obj = $this->customAction('resend', self::MESSAGES_BASE, $messageId, [], $opts);
        return $obj;
    }
}
