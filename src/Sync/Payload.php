<?php

declare(strict_types=1);

namespace Ipsocode\Cin7\Sync;

use Hypervel\Data\Data;
use Hypervel\Database\Eloquent\Attributes\Table;
use Hypervel\Database\Eloquent\Attributes\Unguarded;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\CarbonImmutable;
use Ipsocode\Cin7\Cin7Connector;

/**
 * One synced Cin7 record: a list row or a full document, as Cin7 returned it.
 *
 * @property int $id
 * @property string $account_id
 * @property string $module
 * @property string $cin7_id
 * @property array<string, mixed> $payload
 * @property null|CarbonImmutable $cin7_modified_at
 * @property CarbonImmutable $synced_at
 * @property int $failures
 * @property null|CarbonImmutable $failed_at
 * @property null|string $last_error
 * @property null|CarbonImmutable $created_at
 * @property null|CarbonImmutable $updated_at
 *
 * @see src/docs/sync.md
 */
#[Table(self::TABLE)]
#[Unguarded]
class Payload extends Model
{
    public const string TABLE = 'cin7_sync_payloads';

    public function getConnectionName(): ?string
    {
        return SyncConfig::connection();
    }

    /**
     * One module's records for one account: by default the account the connector calls.
     *
     * @return Builder<static>
     */
    public static function forModule(Module|string $module, ?string $accountId = null): Builder
    {
        return self::query()
            ->where('account_id', $accountId ?? app(Cin7Connector::class)->accountId())
            ->where('module', $module instanceof Module ? $module->value : $module);
    }

    /**
     * The payload as its module's data object, such as a `CustomerData` or a `SaleData`.
     */
    public function data(): Data
    {
        return SyncConfig::module($this->module)->dataClass()::from($this->payload);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'cin7_modified_at' => 'immutable_datetime',
            'synced_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
        ];
    }
}
