<?php

declare(strict_types=1);

namespace Debi\Service;

use Debi\ApiRequestor;
use Debi\Collection;
use Debi\DebiObject;
use Debi\RequestOptions;
use Debi\Util\Util;

/**
 * Base class for all resource services. Provides the small set of helpers
 * every service needs (`request`, `requestCollection`, `customAction`) so
 * that concrete services contain only path strings and method signatures.
 */
abstract class AbstractService
{
    public function __construct(protected readonly ApiRequestor $requestor) {}

    /**
     * @param array<int|string,mixed>          $params
     * @param array<string,mixed>|RequestOptions|null $opts
     * @param class-string<DebiObject>|null $expect class to hydrate into when the
     *        response carries no `object` discriminator. Services whose endpoint
     *        omits it must pass this, or their declared return type will not hold.
     */
    protected function request(
        string $method,
        string $path,
        array $params = [],
        array|RequestOptions|null $opts = null,
        ?string $expect = null,
    ): DebiObject {
        $options = RequestOptions::parse($opts);
        [$body] = $this->requestor->request($method, $path, $params, $options);

        // 2xx with no payload (DELETE returning 204, several action endpoints,
        // archive/restore in some configurations). Return an empty DebiObject
        // so callers that ignore the return value (`delete()`) keep working
        // and callers that consume it do not have to special-case the shape.
        if ($body === []) {
            return new DebiObject();
        }

        // Single-resource success responses are wrapped in a `data` envelope.
        // Unwrap before hydration so callers see a clean Customer/Payment/etc.
        if (
            isset($body['data'])
            && is_array($body['data'])
            && !array_is_list($body['data'])
        ) {
            $body = $body['data'];
        }

        $result = Util::convertToObject($body, $expect);
        if (!$result instanceof DebiObject) {
            throw new \UnexpectedValueException('Debi API returned a non-object response.');
        }
        return $result;
    }

    /**
     * @param array<int|string,mixed>          $params
     * @param array<string,mixed>|RequestOptions|null $opts
     * @param class-string<DebiObject>|null $expect class to hydrate items into
     *        when the endpoint omits the `object` discriminator
     */
    protected function requestCollection(
        string $path,
        array $params = [],
        array|RequestOptions|null $opts = null,
        ?string $expect = null,
    ): Collection {
        $options = RequestOptions::parse($opts);
        [$body] = $this->requestor->request('GET', $path, $params, $options);

        if (!isset($body['data']) || !is_array($body['data'])) {
            throw new \UnexpectedValueException(
                "Expected a list response from {$path} containing a `data` array."
            );
        }

        $collection = Collection::fromList($body, $expect);
        $collection->setRequestParams($this->requestor, $path, $params, $options);
        return $collection;
    }

    /**
     * Invoke an `actions/{verb}` endpoint such as `/v1/payments/{id}/actions/cancel`.
     * Centralizing this avoids a one-off method-per-action in every service.
     *
     * @param array<int|string,mixed>          $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    protected function customAction(
        string $verb,
        string $basePath,
        string $id,
        array $params = [],
        array|RequestOptions|null $opts = null,
    ): DebiObject {
        return $this->request('POST', "{$basePath}/{$id}/actions/{$verb}", $params, $opts);
    }

    /**
     * Invoke a state-machine action and return the resource it acted on.
     * These endpoints answer with `{"message": ...}` or an empty 202 rather
     * than the resource, so it is retrieved once the action has succeeded.
     * The retrieve drops the idempotency key, which belongs to the action.
     *
     * @template T of DebiObject
     *
     * @param class-string<T>                         $expect
     * @param array<string,mixed>|RequestOptions|null $opts
     *
     * @return T
     */
    protected function resourceAction(
        string $verb,
        string $basePath,
        string $id,
        string $expect,
        array|RequestOptions|null $opts = null,
    ): DebiObject {
        $options = RequestOptions::parse($opts);

        $result = $this->customAction($verb, $basePath, $id, [], $options);
        if ($result instanceof $expect) {
            return $result;
        }

        $resource = $this->request(
            'GET',
            "{$basePath}/{$id}",
            [],
            new RequestOptions($options->apiKey, $options->apiVersion, null, $options->headers),
            $expect,
        );
        if (!$resource instanceof $expect) {
            throw new \UnexpectedValueException("Expected {$expect} from {$basePath}/{$id}.");
        }
        return $resource;
    }

    /**
     * Invoke a sub-resource verb that lives directly under the resource path,
     * with no `/actions/` prefix — e.g. `POST /v1/payment_methods/{id}/attach`
     * (not `/v1/payment_methods/{id}/actions/attach`). The Debi API uses both
     * conventions, with `/actions/` for stateful state-machine transitions and
     * plain sub-paths for relationship operations.
     *
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    protected function subResource(
        string $method,
        string $basePath,
        string $id,
        string $subPath,
        array $params = [],
        array|RequestOptions|null $opts = null,
    ): DebiObject {
        return $this->request($method, "{$basePath}/{$id}/{$subPath}", $params, $opts);
    }
}
