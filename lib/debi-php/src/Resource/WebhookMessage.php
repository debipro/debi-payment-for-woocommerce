<?php

declare(strict_types=1);

namespace Debi\Resource;

use Debi\ApiResource;
use Debi\DebiObject;

/**
 * One delivery of an {@see Event} to a {@see WebhookEndpoint}.
 *
 * @property string          $id
 * @property string          $object
 * @property Event           $event
 * @property WebhookEndpoint $webhook
 * @property string          $status            one of `pending`, `failed`, `sent`
 * @property int             $attempts_left
 * @property ?string         $next_attempt_at
 * @property DebiObject[]    $delivery_attempts
 * @property string          $created_at
 * @property string          $updated_at
 */
final class WebhookMessage extends ApiResource
{
    public const OBJECT_NAME = 'webhook-message';
}
