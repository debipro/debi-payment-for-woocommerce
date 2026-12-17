<?php

declare(strict_types=1);

namespace Debi\Resource;

use Debi\ApiResource;
use Debi\DebiObject;

/**
 * A report export job (CSV / Excel).
 *
 * Export payloads carry no `object` discriminator, unlike most of the API, so
 * {@see \Debi\Service\ExportService} names this class explicitly when hydrating
 * rather than relying on the discriminator map.
 *
 * @property string     $id
 * @property string     $type             what is being exported, e.g. `payments_monthly`, `customers`
 * @property string     $filename         generated from the type and creation date when not supplied
 * @property string     $status           one of `pending`, `ready`, `failed`, `skipped`
 * @property string     $created_from     `manual` for API/dashboard exports, `schedule` for reports
 * @property ?string    $begin_date       start of the window a windowed export covers
 * @property ?string    $end_date         end of the window a windowed export covers
 * @property ?int       $records_count    records in the file, `null` until it is written
 * @property DebiObject $omitted_payments payments left out of an emulated gateway response, counted by status
 * @property ?string    $downloaded_at    when someone from the account first downloaded the file
 * @property bool       $livemode
 * @property string     $created_at
 * @property string     $updated_at
 */
final class Export extends ApiResource
{
    public const OBJECT_NAME = 'export';
}
