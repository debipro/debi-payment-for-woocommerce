<?php

declare(strict_types=1);

namespace Debi\Service;

use Debi\DebiObject;
use Debi\RequestOptions;
use Debi\Resource\Account;

/**
 * Operations on `/v1/account`, the merchant account the API key belongs to.
 */
final class AccountService extends AbstractService
{
    private const BASE = '/v1/account';

    /**
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function retrieve(array|RequestOptions|null $opts = null): Account
    {
        /** @var Account $obj */
        $obj = $this->request('GET', self::BASE, [], $opts);
        return $obj;
    }

    /**
     * The API answers with no body; call {@see retrieve()} to read the result.
     *
     * @param array<int|string,mixed>                 $params
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function update(array $params, array|RequestOptions|null $opts = null): void
    {
        $this->request('PUT', self::BASE, $params, $opts);
    }

    /**
     * Payment methods the account can charge with its configured gateways,
     * keyed by type (`card`, `cbu`, …).
     *
     * @param array<string,mixed>|RequestOptions|null $opts
     */
    public function availablePaymentMethods(array|RequestOptions|null $opts = null): DebiObject
    {
        return $this->request('GET', self::BASE . '/payment_methods', [], $opts);
    }
}
