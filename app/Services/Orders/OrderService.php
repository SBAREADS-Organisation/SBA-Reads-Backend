<?php

namespace App\Services\Orders;

use App\Models\Book;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Paystack\CurrencyConversionService;
use App\Services\Payments\PaymentService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class OrderService
{
    use ApiResponse;

    protected $paymentService;
    protected $currencyConversionService;

    public function __construct(PaymentService $paymentService, CurrencyConversionService $currencyConversionService)
    {
        $this->paymentService = $paymentService;
        $this->currencyConversionService = $currencyConversionService;
    }

    public function create($user, $payload)
    {
        DB::beginTransaction();

        try {
            $deliveryType = $payload->input('delivery_type', 'delivery');
            $currency = isset($payload->currency) ? strtoupper($payload->currency) : 'USD';

            // For pickup orders use the store address; for delivery use the provided address
            $addressString = $deliveryType === 'pickup'
                ? 'SBAreads Store, Lagos, Nigeria'
                : $payload->delivery_address;

            $addressId = $this->handleDeliveryAddress(
                $user,
                $addressString,
                $deliveryType === 'delivery' ? $payload->input('delivery_state', 'Not specified') : 'Lagos',
                $deliveryType === 'delivery' ? $payload->input('delivery_country', 'Not specified') : 'Nigeria'
            );

            $deliveryCountry = $deliveryType === 'delivery'
                ? $payload->input('delivery_country', 'Not specified')
                : 'Nigeria';

            $shippingCostUsd = $this->getShippingCostUsd($deliveryCountry, $deliveryType);

            $order = Order::create([
                'user_id'             => $user->id,
                'delivery_address_id' => $addressId,
                'delivery_type'       => $deliveryType,
                'contact_name'        => $payload->contact_name,
                'contact_phone'       => $payload->contact_phone,
                'delivery_state'      => $deliveryType === 'delivery' ? $payload->input('delivery_state') : 'Lagos',
                'delivery_country'    => $deliveryCountry,
                'total_amount'        => 0,
                'shipping_cost_usd'   => $shippingCostUsd,
                'shipping_cost'       => 0,
                'status'              => 'pending',
                'tracking_number'     => Order::generateTrackingNumber(),
                'currency'            => $currency,
            ]);

            $total = 0;

            foreach ($payload->books as $item) {
                $book = Book::findOrFail($item['book_id']);
                $quantity = $item['quantity'];

                // Check printed stock availability
                $available = ($book->stock_quantity ?? 0) - ($book->stock_reserved ?? 0);
                if ($available < $quantity) {
                    throw new \Exception(
                        $available <= 0
                            ? "'{$book->title}' is out of stock."
                            : "Only {$available} cop" . ($available === 1 ? 'y' : 'ies') . " of '{$book->title}' available."
                    );
                }

                // Reserve the stock for this order
                $book->increment('stock_reserved', $quantity);

                $price = $book->pricing['actual_price'];
                $totalPrice = $price * $quantity;
                $authorPayout = $totalPrice * 0.7;

                OrderItem::create([
                    'order_id' => $order->id,
                    'book_id' => $book->id,
                    'author_id' => $book->author_id,
                    'quantity' => $quantity,
                    'unit_price' => $price,
                    'total_price' => $this->currencyConversionService->convert((float) $totalPrice, 'USD', $currency),
                    'total_price_usd' => $totalPrice,
                    'author_payout_amount' => $this->currencyConversionService->convert($authorPayout, 'USD', $currency),
                    'author_payout_amount_usd' => $authorPayout,
                    'platform_fee_amount' => $this->currencyConversionService->convert($totalPrice - $authorPayout, 'USD', $currency),
                    'platform_fee_amount_usd' => $totalPrice - $authorPayout,
                ]);

                $total += $totalPrice;
            }



            // Add shipping cost (already in USD) to the books subtotal
            $total += $shippingCostUsd;

            // Convert total amount from USD to requested currency if needed
            $payableAmount = $total;
            $shippingCostConverted = $shippingCostUsd;
            if ($currency !== 'USD') {
                try {
                    $payableAmount = $this->currencyConversionService->convert((float) $total, 'USD', $currency);
                    $shippingCostConverted = $this->currencyConversionService->convert((float) $shippingCostUsd, 'USD', $currency);
                } catch (\Exception $e) {
                    throw new \Exception('Unable to convert currency at this time: ' . $e->getMessage(), 0, $e);
                }
            }

            $order->update([
                'total_amount'  => $payableAmount,
                'shipping_cost' => $shippingCostConverted,
            ]);

            // Determine the appropriate payment provider based on currency
            $provider = $this->getPaymentProvider($currency);

            $transaction = $this->paymentService->createPayment([
                'amount' => $payableAmount,
                'currency' => $currency,
                'description' => 'Book order',
                'purpose' => 'order',
                'purpose_id' => $order->id,
                'payment_provider' => $provider,
                'meta_data' => [
                    'order_id' => $order->id,
                    'user_id' => $user->id,
                    'provider' => $provider,
                    'currency' => $currency,
                    'amount_usd' => $total,
                    'amount_converted' => $payableAmount,
                ],
            ], $user);

            if ($transaction instanceof JsonResponse) {
                $responseData = $transaction->getData(true);
                return $this->error(
                    'An error occurred while initiating the books order process.' . ($responseData['error'] ?? 'Unknown error from payment service.'),
                    $transaction->getStatusCode()
                );
            }

            $order->update(['transaction_id' => $transaction->id]);

            DB::commit();

            return $this->success(
                [
                    'order' => $order,
                    'transaction' => $transaction,
                    'provider' => $provider,
                    'currency' => $currency,
                    // Payment processing fields
                    'authorization_url' => $provider === 'paystack' ? $transaction->payment_client_secret : null
                ],
                'Order created successfully. Please proceed to payment.'
            );
        } catch (\Exception $e) {
            DB::rollBack();
            throw new \Exception('An error occurred while creating the order: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Handle delivery address - create new address from string
     */
    private function handleDeliveryAddress($user, $addressString, $state = 'Not specified', $country = 'Not specified')
    {
        $address = \App\Models\Address::create([
            'user_id'     => $user->id,
            'address'     => $addressString,
            'city'        => $state,
            'country'     => $country,
            'postal_code' => '00000',
            'is_default'  => false,
        ]);

        return $address->id;
    }

    /**
     * Return the shipping cost in USD for a given delivery country.
     * Nigeria is billed separately — no cost is added upfront.
     * Pickup orders have no shipping cost.
     */
    /** The shipping charge in USD for a delivery country (the Bookstore uses the same rates). */
    public function shippingCostUsd(string $country, string $deliveryType): float
    {
        return $this->getShippingCostUsd($country, $deliveryType);
    }

    private function getShippingCostUsd(string $country, string $deliveryType): float
    {
        if ($deliveryType === 'pickup') {
            return 0.0;
        }

        // Rates defined in their native currency; we convert to USD for the order total
        $rates = [
            'united states'  => ['amount' => 10.00, 'currency' => 'USD'],
            'canada'         => ['amount' => 15.00, 'currency' => 'CAD'],
            'united kingdom' => ['amount' => 10.00, 'currency' => 'GBP'],
            'nigeria'        => ['amount' => 0.00,  'currency' => 'NGN'], // invoiced separately
        ];

        $key = strtolower(trim($country));

        if (! isset($rates[$key]) || $rates[$key]['amount'] === 0.0) {
            return 0.0;
        }

        $rate = $rates[$key];

        if ($rate['currency'] === 'USD') {
            return $rate['amount'];
        }

        try {
            return (float) $this->currencyConversionService->convert($rate['amount'], $rate['currency'], 'USD');
        } catch (\Exception $e) {
            // If conversion fails, fall back to 0 rather than blocking the order
            \Illuminate\Support\Facades\Log::warning("Shipping cost conversion failed for {$country}: " . $e->getMessage());
            return 0.0;
        }
    }

    /**
     * Determine the appropriate payment provider based on currency
     *
     * @param string $currency
     * @return string
     */
    private function getPaymentProvider(string $currency): string
    {
        $currency = strtoupper($currency);

        // Provider currency mapping
        $stripeSupported = ['USD', 'EUR', 'GBP', 'CAD', 'AUD'];
        $paystackSupported = ['NGN', 'GHS', 'KES', 'ZAR'];

        // African currencies prioritize Paystack
        $africanCurrencies = ['NGN', 'GHS', 'KES', 'ZAR'];
        if (in_array($currency, $africanCurrencies)) {
            return 'paystack';
        }

        // For USD, prefer Stripe for global use
        if ($currency === 'USD') {
            return 'stripe';
        }

        // Check Stripe support first
        if (in_array($currency, $stripeSupported)) {
            return 'stripe';
        }

        // Check Paystack support
        if (in_array($currency, $paystackSupported)) {
            return 'paystack';
        }

        // Default to Stripe for unsupported currencies
        return 'stripe';
    }

    public function trackOrder($user, $tracking_number)
    {
        try {
            return Order::where('tracking_number', $tracking_number)
                ->with(['items.book' => fn ($q) => $q->without(['author', 'authors'])])
                ->firstOrFail();
        } catch (\Exception $e) {
            throw new \Exception('An error occurred while tracking the order: ' . $e->getMessage(), 0, $e);
            // throw $e;
        }
    }
}
