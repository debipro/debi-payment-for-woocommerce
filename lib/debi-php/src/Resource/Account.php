<?php

declare(strict_types=1);

namespace Debi\Resource;

use Debi\ApiResource;
use Debi\DebiObject;

/**
 * The merchant account the API key belongs to.
 *
 * @property string     $id
 * @property string     $object
 * @property ?string    $name
 * @property ?string    $email
 * @property ?string    $phone
 * @property ?string    $mobile_number             Deprecated: same value as `phone`; use that instead
 * @property string     $country
 * @property string     $currency
 * @property ?string    $province
 * @property ?string    $locality
 * @property ?string    $address
 * @property ?string    $tax_id
 * @property ?string    $invoice_kind
 * @property bool       $suspend_submissions       when `true`, Debi does not send payments to gateways
 * @property bool       $customer_portal           whether the billing portal is enabled
 * @property string[]   $allowed_iframe_domains
 * @property bool       $livemode
 * @property string     $environment
 * @property DebiObject $available_payment_methods payment methods the account can charge, keyed by type
 * @property bool       $supports_binary_mode
 */
final class Account extends ApiResource
{
    public const OBJECT_NAME = 'account';
}
