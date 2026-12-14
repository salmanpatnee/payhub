<?php

namespace App\Services\Paddle;

use App\Models\Payment;
use GuzzleHttp\Client as GuzzleClient;
use Http\Adapter\Guzzle7\Client as GuzzleAdapter;
use Paddle\SDK\Client;
use Paddle\SDK\Entities\Shared\CollectionMode;
use Paddle\SDK\Entities\Shared\CurrencyCode;
use Paddle\SDK\Entities\Shared\CustomData;
use Paddle\SDK\Entities\Shared\Money;
use Paddle\SDK\Entities\Shared\Status;
use Paddle\SDK\Entities\Shared\TaxMode;
use Paddle\SDK\Entities\Shared\TransactionStatus;
use Paddle\SDK\Environment;
use Paddle\SDK\Exceptions\ApiError;
use Paddle\SDK\Options;
use Paddle\SDK\Resources\Transactions\Operations\Create\TransactionCreateItemWithPrice;
use Paddle\SDK\Resources\Transactions\Operations\CreateTransaction;
use Paddle\SDK\Resources\Transactions\Operations\Price\TransactionNonCatalogPrice;
use Paddle\SDK\Resources\Transactions\Operations\UpdateTransaction;
use Psr\Http\Client\ClientExceptionInterface;

/**
 * Thin wrapper over Paddle's PHP SDK for one account (spec 0019). The only class that uses the SDK
 * and, with PaddleWebhookPayload, the only place that knows Paddle field names.
 *
 * Build one per PaddleAccount with that account's decrypted key, never a global credential:
 * app()->make(PaddleClient::class, ['apiKey' => ..., 'environment' => ...]). Every failure becomes a
 * PaddleException (network, api or unreadable), so callers never see SDK or Guzzle types.
 */
class PaddleClient
{
    private ?Client $sdk = null;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $environment = 'sandbox',
    ) {}

    /**
     * Read one product (Test connection, AC-2).
     *
     * @return array{id: string, active: bool}
     */
    public function product(string $productId): array
    {
        $product = $this->call(fn () => $this->sdk()->products->get($productId));

        return [
            'id' => (string) $product->id,
            'active' => $product->status->equals(Status::Active()),
        ];
    }

    /**
     * Create the one draft transaction for a payment (AC-7): a non catalog price on the account's product,
     * tax inclusive, with the amount and currency taken from the Payment record, never from a request.
     * No customer or address, so the transaction stays `draft` until the frame collects them.
     *
     * @return array{id: string}
     */
    public function createTransaction(Payment $payment, string $productId): array
    {
        $currency = strtoupper((string) $payment->currency);
        $reference = $payment->formattedReferenceCode();

        $operation = new CreateTransaction(
            items: [new TransactionCreateItemWithPrice(
                new TransactionNonCatalogPrice(
                    description: 'Payment '.$reference,
                    unitPrice: new Money((string) $payment->amount, CurrencyCode::from($currency)),
                    productId: $productId,
                    taxMode: TaxMode::Internal(),
                ),
                1,
            )],
            customData: new CustomData([
                'payhub_payment_uuid' => (string) $payment->uuid,
                'payhub_reference' => $reference,
            ]),
            currencyCode: CurrencyCode::from($currency),
            collectionMode: CollectionMode::Automatic(),
        );

        $transaction = $this->call(fn () => $this->sdk()->transactions->create($operation));

        $id = (string) $transaction->id;

        if ($id === '') {
            throw new PaddleException(PaddleException::UNREADABLE);
        }

        return ['id' => $id];
    }

    /** Cancel a transaction (AC-8). Throws PaddleException when Paddle refuses, e.g. already paid. */
    public function cancelTransaction(string $transactionId): void
    {
        $this->call(fn () => $this->sdk()->transactions->update(
            $transactionId,
            new UpdateTransaction(status: TransactionStatus::Canceled()),
        ));
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function call(\Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (ApiError $e) {
            throw new PaddleException(PaddleException::API, $e->errorCode, $e);
        } catch (ClientExceptionInterface $e) {
            throw new PaddleException(PaddleException::NETWORK, null, $e);
        } catch (PaddleException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new PaddleException(PaddleException::UNREADABLE, null, $e);
        }
    }

    private function sdk(): Client
    {
        return $this->sdk ??= new Client(
            $this->apiKey,
            new Options($this->environment === 'live' ? Environment::PRODUCTION : Environment::SANDBOX, 0),
            new GuzzleAdapter(new GuzzleClient([
                'connect_timeout' => (int) config('services.paddle.connect_timeout', 5),
                'timeout' => (int) config('services.paddle.timeout', 15),
                'http_errors' => false,
            ])),
        );
    }
}
