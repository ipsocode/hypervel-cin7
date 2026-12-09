<?php

declare(strict_types=1);

namespace Ipsocode\Cin7;

use DateTimeImmutable;
use DateTimeZone;
use Hypervel\RateLimiter\AdmissionPolicy;
use Hypervel\RateLimiter\Contracts\Decision;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Saloon\Data\RetryPolicy;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Pagination\Contracts\HasPagination;
use Hypervel\Saloon\RateLimit\Traits\HasRateLimits;
use Hypervel\Support\Facades\Date;
use Ipsocode\Cin7\Pagination\Cin7Paginator;
use Ipsocode\Cin7\Resources\AdvancedPurchaseResource;
use Ipsocode\Cin7\Resources\AdvancedSaleResource;
use Ipsocode\Cin7\Resources\BankTransferResource;
use Ipsocode\Cin7\Resources\CrmResource;
use Ipsocode\Cin7\Resources\CustomerResource;
use Ipsocode\Cin7\Resources\CustomPricesResource;
use Ipsocode\Cin7\Resources\DisassemblyListResource;
use Ipsocode\Cin7\Resources\DisassemblyResource;
use Ipsocode\Cin7\Resources\FinishedGoodsListResource;
use Ipsocode\Cin7\Resources\FinishedGoodsResource;
use Ipsocode\Cin7\Resources\InventoryWriteOffListResource;
use Ipsocode\Cin7\Resources\InventoryWriteOffResource;
use Ipsocode\Cin7\Resources\JournalResource;
use Ipsocode\Cin7\Resources\MeResource;
use Ipsocode\Cin7\Resources\MoneyTaskListResource;
use Ipsocode\Cin7\Resources\MoneyTaskResource;
use Ipsocode\Cin7\Resources\ProductFamilyResource;
use Ipsocode\Cin7\Resources\ProductionResource;
use Ipsocode\Cin7\Resources\ProductResource;
use Ipsocode\Cin7\Resources\ProductSuppliersResource;
use Ipsocode\Cin7\Resources\PurchaseCreditNoteListResource;
use Ipsocode\Cin7\Resources\PurchaseListResource;
use Ipsocode\Cin7\Resources\PurchaseResource;
use Ipsocode\Cin7\Resources\ReferenceResource;
use Ipsocode\Cin7\Resources\RefResource;
use Ipsocode\Cin7\Resources\SaleCreditNoteListResource;
use Ipsocode\Cin7\Resources\SaleListResource;
use Ipsocode\Cin7\Resources\SaleResource;
use Ipsocode\Cin7\Resources\StockAdjustmentListResource;
use Ipsocode\Cin7\Resources\StockAdjustmentResource;
use Ipsocode\Cin7\Resources\StockTakeListResource;
use Ipsocode\Cin7\Resources\StockTakeResource;
use Ipsocode\Cin7\Resources\StockTransferListResource;
use Ipsocode\Cin7\Resources\StockTransferResource;
use Ipsocode\Cin7\Resources\SupplierResource;
use Ipsocode\Cin7\Resources\TransactionsResource;
use Ipsocode\Cin7\Resources\WebhooksResource;
use Ipsocode\Cin7\Support\RetrySettings;

/**
 * The Cin7 Core connector.
 *
 * It holds only readonly values, all set in the constructor, so one instance is shared across
 * coroutines. Saloon's `Connector` adds none that a caller can change: its headers, query and
 * options come from methods, its only property (`$response`) has no setter, and a mock client
 * travels with `send()` or the request.
 *
 * It stays `final` to protect that: the instance is shared and readonly for the worker's
 * lifetime, so a subclass adding mutable state would leak it across requests.
 *
 * @see src/docs/connector.md
 *
 * @extends Connector<mixed>
 * @implements HasPagination<mixed>
 */
final class Cin7Connector extends Connector implements HasPagination
{
    use HasRateLimits;

    /**
     * The default cooldown, in seconds, after a throttling response that names no `Retry-After`.
     */
    public const int THROTTLE_COOLDOWN = 5;

    /**
     * The Cin7 Core V2 API, which `cin7.base_url` defaults to.
     */
    public const string BASE_URL = 'https://inventory.dearsystems.com/ExternalApi/v2/';

    /**
     * The calls allowed per `RATE_LIMIT_PERIOD` seconds, which `cin7.rate_limit.max` defaults to.
     */
    public const int RATE_LIMIT_MAX = 60;

    /**
     * The window, in seconds, which `cin7.rate_limit.period` defaults to.
     */
    public const int RATE_LIMIT_PERIOD = 60;

    private const int MICROSECONDS_PER_SECOND = 1_000_000;

    /**
     * The longest whole-seconds `Retry-After` read; a longer digit string is treated as unusable.
     */
    private const int RETRY_AFTER_MAX_DIGITS = 15;

    /**
     * @var array<string, string>
     */
    private readonly array $headers;

    /**
     * Cin7 meters each API application, so the window and the cooldown are keyed by the account
     * and a short digest of the application key, never the key itself.
     */
    private readonly string $rateLimitKey;

    /**
     * @var list<AdmissionPolicy>
     */
    private readonly array $rateLimitPolicies;

    /**
     * The throttling retry settings every request through this connector uses.
     */
    private readonly RetrySettings $retrySettings;

    public function __construct(
        private readonly string $accountId,
        private readonly string $applicationKey,
        private readonly int $rateLimitMax = self::RATE_LIMIT_MAX,
        private readonly int $rateLimitPeriod = self::RATE_LIMIT_PERIOD,
        private readonly ?string $rateLimitStore = null,
        private readonly int $rateLimitCooldown = self::THROTTLE_COOLDOWN,
        private readonly string $baseUrl = self::BASE_URL,
        private readonly ?int $timeout = null,
        private readonly ?int $connectTimeout = null,
        ?RetrySettings $retry = null,
    ) {
        $this->retrySettings = $retry ?? RetrySettings::fromConfig();
        $this->headers = [
            'Content-Type' => 'application/json',
            'api-auth-accountid' => $this->accountId,
            'api-auth-applicationkey' => $this->applicationKey,
        ];
        // sha256 rather than xxh128: the digest is derived from a credential.
        $this->rateLimitKey = 'cin7:api:' . $this->accountId . ':' . substr(hash('sha256', $this->applicationKey), 0, 16);
        // A non-positive max or period disables the window.
        $this->rateLimitPolicies = $this->rateLimitMax > 0 && $this->rateLimitPeriod > 0
            ? [new Limit($this->rateLimitMax, $this->rateLimitPeriod)->by($this->rateLimitKey)]
            : [];
    }

    /**
     * The Cin7 account the connector calls, which the sync keys its rows by. A credential:
     * never print it.
     */
    public function accountId(): string
    {
        return $this->accountId;
    }

    /**
     * The limiter store the connection names, or null to fall back to `saloon.rate_limiter.store`
     * and then the limiter's default.
     */
    public function rateLimitStore(): ?string
    {
        return $this->rateLimitStore;
    }

    /**
     * The limiter store requests use: the connection's, else `saloon.rate_limiter.store`, else the
     * limiter's default. A blank name counts as unset.
     */
    public function limiterStore(): string
    {
        // @phpstan-ignore hypervel.untypedConfigRead (anything but a non-blank string falls through to the next store)
        $configured = config('saloon.rate_limiter.store');

        foreach ([$this->rateLimitStore, $configured] as $store) {
            if (is_string($store) && $store !== '') {
                return $store;
            }
        }

        return app(RateLimiter::class)->getDefaultInstance();
    }

    /**
     * The window as `[calls, seconds]`, or null when a non-positive max or period turns it off.
     *
     * @return null|array{int, int}
     */
    public function rateLimitWindow(): ?array
    {
        return $this->rateLimitPolicies === [] ? null : [$this->rateLimitMax, $this->rateLimitPeriod];
    }

    /**
     * The throttling retry settings, read from `cin7.retry.*` when the connector was built.
     */
    public function retrySettings(): RetrySettings
    {
        return $this->retrySettings;
    }

    protected function defaultRetryPolicy(): RetryPolicy
    {
        return $this->retrySettings->policy();
    }

    public function resolveBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Return only the timeouts the connection sets: a request option overrides the `saloon` HTTP
     * connection's, and one left null inherits it.
     *
     * @return array<string, int>
     */
    protected function defaultOptions(): array
    {
        return array_filter([
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
        ], static fn (?int $seconds): bool => $seconds !== null);
    }

    public function paginate(Request $request): Cin7Paginator
    {
        return new Cin7Paginator($this, $request);
    }

    /**
     * Fail a response whose body is Cin7's Error Model, `{ErrorCode, Exception}` or a list
     * starting with one, whatever its status; anything else is left to the status code.
     *
     * @param Response<mixed> $response
     */
    public function hasRequestFailed(Response $response): ?bool
    {
        $body = $response->json();

        if (! is_array($body)) {
            return null;
        }

        $error = array_is_list($body) ? ($body[0] ?? null) : $body;

        return is_array($error) && array_key_exists('ErrorCode', $error) ? true : null;
    }

    /**
     * The `advanced-purchase` resource, the advanced purchase.
     */
    public function advancedPurchase(): AdvancedPurchaseResource
    {
        return new AdvancedPurchaseResource($this);
    }

    /**
     * The advanced sale, served by the `sale` endpoints.
     */
    public function advancedSale(): AdvancedSaleResource
    {
        return new AdvancedSaleResource($this);
    }

    /**
     * The `bankTransfer` resource.
     */
    public function bankTransfer(): BankTransferResource
    {
        return new BankTransferResource($this);
    }

    /**
     * The `crm/…` resources.
     */
    public function crm(): CrmResource
    {
        return new CrmResource($this);
    }

    /**
     * The `customer` resource.
     */
    public function customer(): CustomerResource
    {
        return new CustomerResource($this);
    }

    /**
     * The `custom-prices` resource.
     */
    public function customPrices(): CustomPricesResource
    {
        return new CustomPricesResource($this);
    }

    /**
     * The `disassembly` resource.
     */
    public function disassembly(): DisassemblyResource
    {
        return new DisassemblyResource($this);
    }

    /**
     * The `disassemblyList` resource.
     */
    public function disassemblyList(): DisassemblyListResource
    {
        return new DisassemblyListResource($this);
    }

    /**
     * The `finishedGoods` resource.
     */
    public function finishedGoods(): FinishedGoodsResource
    {
        return new FinishedGoodsResource($this);
    }

    /**
     * The `finishedGoodsList` resource.
     */
    public function finishedGoodsList(): FinishedGoodsListResource
    {
        return new FinishedGoodsListResource($this);
    }

    /**
     * The `inventoryWriteOff` resource.
     */
    public function inventoryWriteOff(): InventoryWriteOffResource
    {
        return new InventoryWriteOffResource($this);
    }

    /**
     * The `inventoryWriteOffList` resource.
     */
    public function inventoryWriteOffList(): InventoryWriteOffListResource
    {
        return new InventoryWriteOffListResource($this);
    }

    /**
     * The `journal` resource.
     */
    public function journal(): JournalResource
    {
        return new JournalResource($this);
    }

    /**
     * The `me` resource, the company the API application belongs to.
     */
    public function me(): MeResource
    {
        return new MeResource($this);
    }

    /**
     * The Money Task resource, on `moneyOperation`.
     */
    public function moneyTask(): MoneyTaskResource
    {
        return new MoneyTaskResource($this);
    }

    /**
     * The `moneyTaskList` resource.
     */
    public function moneyTaskList(): MoneyTaskListResource
    {
        return new MoneyTaskListResource($this);
    }

    /**
     * The `product` resource.
     */
    public function product(): ProductResource
    {
        return new ProductResource($this);
    }

    /**
     * The `productFamily` resource.
     */
    public function productFamily(): ProductFamilyResource
    {
        return new ProductFamilyResource($this);
    }

    /**
     * The `production/…` resources.
     */
    public function production(): ProductionResource
    {
        return new ProductionResource($this);
    }

    /**
     * The `product-suppliers` resource.
     */
    public function productSuppliers(): ProductSuppliersResource
    {
        return new ProductSuppliersResource($this);
    }

    /**
     * The `purchase` resource, the simple purchase.
     */
    public function purchase(): PurchaseResource
    {
        return new PurchaseResource($this);
    }

    /**
     * The `purchaseCreditNoteList` resource.
     */
    public function purchaseCreditNoteList(): PurchaseCreditNoteListResource
    {
        return new PurchaseCreditNoteListResource($this);
    }

    /**
     * The `purchaseList` resource.
     */
    public function purchaseList(): PurchaseListResource
    {
        return new PurchaseListResource($this);
    }

    /**
     * The `ref` grouping: `ref()->tax()`, `ref()->account()`, `ref()->paymentTerm()` and the
     * other `ref/…` resources.
     */
    public function ref(): RefResource
    {
        return new RefResource($this);
    }

    /**
     * The `reference/…` resources, the reference books.
     */
    public function reference(): ReferenceResource
    {
        return new ReferenceResource($this);
    }

    /**
     * The `sale` resource.
     */
    public function sale(): SaleResource
    {
        return new SaleResource($this);
    }

    /**
     * The `saleCreditNoteList` resource.
     */
    public function saleCreditNoteList(): SaleCreditNoteListResource
    {
        return new SaleCreditNoteListResource($this);
    }

    /**
     * The `saleList` resource.
     */
    public function saleList(): SaleListResource
    {
        return new SaleListResource($this);
    }

    /**
     * The `stockadjustment` resource.
     */
    public function stockAdjustment(): StockAdjustmentResource
    {
        return new StockAdjustmentResource($this);
    }

    /**
     * The `stockadjustmentList` resource.
     */
    public function stockAdjustmentList(): StockAdjustmentListResource
    {
        return new StockAdjustmentListResource($this);
    }

    /**
     * The `stocktake` resource.
     */
    public function stockTake(): StockTakeResource
    {
        return new StockTakeResource($this);
    }

    /**
     * The `stockTakeList` resource.
     */
    public function stockTakeList(): StockTakeListResource
    {
        return new StockTakeListResource($this);
    }

    /**
     * The `stockTransfer` resource.
     */
    public function stockTransfer(): StockTransferResource
    {
        return new StockTransferResource($this);
    }

    /**
     * The `stockTransferList` resource.
     */
    public function stockTransferList(): StockTransferListResource
    {
        return new StockTransferListResource($this);
    }

    /**
     * The `supplier` resource.
     */
    public function supplier(): SupplierResource
    {
        return new SupplierResource($this);
    }

    /**
     * The `transactions` resource.
     */
    public function transactions(): TransactionsResource
    {
        return new TransactionsResource($this);
    }

    /**
     * The `webhooks` resource.
     */
    public function webhooks(): WebhooksResource
    {
        return new WebhooksResource($this);
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Throttle every call against one window per Cin7 API application.
     *
     * @param PendingRequest<mixed> $pendingRequest
     * @return list<AdmissionPolicy>
     */
    protected function resolveRateLimits(PendingRequest $pendingRequest): array
    {
        return $this->rateLimitPolicies;
    }

    /**
     * Null falls back to `saloon.rate_limiter.store`, then to the limiter's default store.
     */
    protected function resolveRateLimitStore(): ?string
    {
        return $this->rateLimitStore;
    }

    /**
     * Wait for capacity instead of throwing; the wait suspends only the calling coroutine. Every
     * policy and decision gets the same answer, so the arguments are unused.
     */
    protected function waitForRateLimits(AdmissionPolicy|Cooldown $policy, Decision $result): bool
    {
        return true;
    }

    /**
     * Key the cooldown like the window, so throttling on one Cin7 application never cools down another.
     *
     * @param PendingRequest<mixed> $pendingRequest
     */
    protected function resolveRateLimitCooldownKey(PendingRequest $pendingRequest): string
    {
        return $this->rateLimitKey;
    }

    /**
     * Read the cooldown a throttling response asks for. Cin7 throttles with a 429 (its documented limit response) or a 503. A 429 cools down for its
     * `Retry-After`, parsed here because the trait's parser is private and answers 60 seconds for a
     * value it cannot read; a 429 without a usable one, and every 503, for the configured
     * cooldown, `THROTTLE_COOLDOWN` seconds by default; a cooldown of 0 or less records none for
     * those.
     *
     * @param Response<mixed> $response
     */
    protected function resolveRateLimitCooldown(Response $response): ?int
    {
        return match ($response->status()) {
            429 => $this->retryAfter($response),
            503 => $this->throttleCooldown(),
            default => null,
        };
    }

    /**
     * The cooldown a 429 names in `Retry-After`: a count of seconds or an HTTP date. A date
     * already past names none to wait for, so it records no cooldown; a missing, malformed or
     * oversized value falls back to the configured cooldown.
     *
     * @param Response<mixed> $response
     */
    private function retryAfter(Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));

        if ($value === '') {
            return $this->throttleCooldown();
        }

        $limit = intdiv(AdmissionPolicy::MAX_INTEGER, self::MICROSECONDS_PER_SECOND);

        if (ctype_digit($value)) {
            $seconds = strlen($value) > self::RETRY_AFTER_MAX_DIGITS ? null : (int) $value;
        } else {
            $date = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('GMT'));
            $errors = DateTimeImmutable::getLastErrors();
            $valid = $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                && $date->format('D, d M Y H:i:s \G\M\T') === $value;
            $seconds = $valid ? $date->getTimestamp() - Date::now()->getTimestamp() : null;
        }

        if ($seconds === null || $seconds > $limit) {
            return $this->throttleCooldown();
        }

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * The cooldown for a throttling response with no usable `Retry-After`, or null for none.
     */
    private function throttleCooldown(): ?int
    {
        return $this->rateLimitCooldown > 0 ? $this->rateLimitCooldown : null;
    }
}
