<?php

declare(strict_types=1);

namespace Debi\Service;

use Debi\Collection;
use Debi\RequestOptions;
use Debi\Resource\Gateway;

/**
 * Operations on `/v1/gateways`.
 */
final class GatewayService extends AbstractService
{
    private const BASE = '/v1/gateways';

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
    public function retrieve(string $id, array $params = [], array|RequestOptions|null $opts = null): Gateway
    {
        /** @var Gateway $obj */
        $obj = $this->request('GET', self::BASE . '/' . $id, $params, $opts);
        return $obj;
    }

    /**
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function create(array $params, array|RequestOptions|null $opts = null): Gateway
    {
        /** @var Gateway $obj */
        $obj = $this->request('POST', self::BASE, $params, $opts);
        return $obj;
    }

    /**
     * Connect a Mercado Pago account with its `access_token` and `public_key`.
     *
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function createMercadoPago(array $params, array|RequestOptions|null $opts = null): Gateway
    {
        /** @var Gateway $obj */
        $obj = $this->request('POST', self::BASE . '/mercado-pago', $params, $opts);
        return $obj;
    }

    /**
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function update(string $id, array $params, array|RequestOptions|null $opts = null): Gateway
    {
        /** @var Gateway $obj */
        $obj = $this->request('PUT', self::BASE . '/' . $id, $params, $opts);
        return $obj;
    }

    /**
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function enable(string $id, array|RequestOptions|null $opts = null): Gateway
    {
        return $this->resourceAction('enable', self::BASE, $id, Gateway::class, $opts);
    }

    /**
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function disable(string $id, array|RequestOptions|null $opts = null): Gateway
    {
        return $this->resourceAction('disable', self::BASE, $id, Gateway::class, $opts);
    }
}
