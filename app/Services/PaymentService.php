<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

class PaymentService
{
    public function createPayment(
        Order $order,
        ?float $amountOverride = null,
        string $paymentPurpose = 'ORDER_TOTAL',
        ?string $redirect = null,
    )
    {
        $amount = $amountOverride ?? (float) $order->total_amount;

        // Generate reference
        $reference = "BS-{$order->id}-" . strtoupper(Str::random(6));

        try {
            $storeSlug = $order->vendor()->value('link');
            $successUrl = rtrim((string) config('app.frontend_url'), '/').'/success?order='
                .$order->id.($storeSlug ? '&store='.rawurlencode($storeSlug) : '');
            $feedback = $this->requestCollection(
                $amount,
                $reference,
                $redirect ?? $successUrl,
            );
        } catch (ConnectionException $exception) {
            Log::warning('Moolre order payment link request failed.', [
                'order_id' => $order->id,
                'payment_purpose' => $paymentPurpose,
                'exception' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Could not start the payment.'], 502);
        }

        if ($feedback->successful() && (int) $feedback->json('status', 1) === 1) {
            $authorizationUrl = $feedback->json('data.authorization_url');
            if (! is_string($authorizationUrl) || $authorizationUrl === '') {
                $providerMessage = $feedback->json('message');
                Log::warning('Moolre order payment link response did not contain a link.', [
                    'order_id' => $order->id,
                    'payment_purpose' => $paymentPurpose,
                    'http_status' => $feedback->status(),
                    'provider_status' => $feedback->json('status'),
                    'provider_code' => $feedback->json('code'),
                    'provider_message' => is_string($providerMessage) ? $providerMessage : null,
                ]);

                return response()->json([
                    'message' => is_string($providerMessage) && $providerMessage !== ''
                        ? $providerMessage
                        : 'Moolre did not return a payment link.',
                ], 502);
            }

            $payment = Payment::create([
                'order_id' => $order->id,
                'vendor_id' => $order->vendor_id,
                'amount' => $amount,
                'payment_method' => 'MOMO',
                'payment_purpose' => $paymentPurpose,
                "reference" => $reference,
                "payment_status" => "PENDING"
            ]);

            return response()->json([
                'moolre_status' => $feedback->status(),
                'moolre_response' => $feedback->json(),
                'reference' => $reference,
            ]);
        }
        // If it fails bring me the error
        else {
            Log::warning('Moolre order payment link request was rejected.', [
                'order_id' => $order->id,
                'payment_purpose' => $paymentPurpose,
                'http_status' => $feedback->status(),
                'provider_status' => $feedback->json('status'),
                'provider_code' => $feedback->json('code'),
                'provider_message' => $feedback->json('message'),
            ]);

            return response()->json([
                'message' => $feedback->json('message') ?: 'Something went wrong',
            ], 502);
        }
    }

    public function createCodDebtPayment(User $seller)
    {
        $amount = round(abs((float) $seller->cod_debt_balance), 2);
        if ($amount <= 0) {
            return response()->json(['message' => 'There is no COD commission debt to pay.'], 422);
        }

        try {
            $payment = DB::transaction(function () use ($seller, $amount) {
                app(CodDebtService::class)->reserveDebtPayment($seller, $amount);

                return Payment::create([
                    'order_id' => null,
                    'vendor_id' => $seller->id,
                    'amount' => $amount,
                    'payment_method' => 'MOMO',
                    'payment_purpose' => 'COD_DEBT_PAYMENT',
                    'reference' => 'BS-DEBT-'.strtoupper(Str::random(12)),
                    'payment_status' => 'PENDING',
                ]);
            });
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        $reference = $payment->reference;

        try {
            $feedback = $this->requestCollection(
                $amount,
                $reference,
                rtrim((string) config('app.frontend_url'), '/').'/dashboard?debt-payment=success',
            );
        } catch (ConnectionException $exception) {
            $this->markPaymentFailed($payment);
            Log::warning('Moolre COD debt payment link request failed.', [
                'payment_id' => $payment->id,
                'reference' => $reference,
                'exception' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Could not start the debt payment.'], 502);
        }

        $authorizationUrl = $feedback->successful() ? $feedback->json('data.authorization_url') : null;
        if (! $feedback->successful() || ! is_string($authorizationUrl) || $authorizationUrl === '') {
            $this->markPaymentFailed($payment);
            return response()->json(['message' => 'Could not start the debt payment.'], 502);
        }

        return response()->json([
            'message' => 'Complete the Mobile Money payment to clear COD commission debt.',
            'payment' => $payment,
            'moolre_status' => $feedback->status(),
            'moolre_response' => $feedback->json(),
            'reference' => $reference,
        ]);
    }

    public function notifyCodOrder(Order $order): void
    {
        $order->refresh();
        $code = Crypt::decryptString($order->handoff_code_encrypted);
        $buyerMessage = 'Your Pay on Delivery code for order #'.$order->id.' is '.$code
            .'. Pay GH₵ '.number_format((float) $order->cod_amount_due_at_handoff, 2)
            .' directly to the seller at handoff, then share this code. It expires in 24 hours.';

        try {
            $sms = MoolreService::sendMessage($order->phone_number, $buyerMessage);
            if (! ($sms instanceof Response) || ! $sms->successful()) {
                Log::warning('COD handoff code SMS could not be sent.', ['order_id' => $order->id]);
            } else {
                $order->update(['handoff_code_sms_sent_at' => now()]);
            }
        } catch (ConnectionException $exception) {
            Log::warning('COD handoff code SMS could not be sent.', [
                'order_id' => $order->id,
                'exception' => $exception->getMessage(),
            ]);
        }

        try {
            $sms = MoolreService::sendMessage(
                $order->vendor->phone_number,
                'New Pay on Delivery order #'.$order->id.' from '.$order->customer_name
                    .'. Collect GH₵ '.number_format((float) $order->cod_amount_due_at_handoff, 2)
                    .' at handoff and verify the buyer code in your dashboard.',
            );
            if (! ($sms instanceof Response) || ! $sms->successful()) {
                Log::warning('COD order seller notification failed.', ['order_id' => $order->id]);
            }
        } catch (ConnectionException $exception) {
            Log::warning('COD order seller notification failed.', [
                'order_id' => $order->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function requestCollection(float $amount, string $reference, string $redirect): Response
    {
        return Http::withHeaders([
            'X-API-USER' => config('services.moolre.api_user'),
            'Content-Type' => 'application/json',
            'X-API-PUBKEY' => config('services.moolre.public_key'),
        ])->post($this->moolreUrl('/embed/link'), [
            'type' => 1,
            'amount' => number_format($amount, 2, '.', ''),
            'currency' => 'GHS',
            'accountnumber' => config('services.moolre.account_number'),
            'email' => config('services.moolre.email'),
            'externalref' => $reference,
            'callback' => config('services.moolre.callback_url'),
            'redirect' => $redirect,
            'reusable' => '0',
        ]);
    }

    // ------ Checking Status and updating payments and order

    public function checkStatus(string $reference)
    {

        $feedback = $this->transactionStatus($reference);

        if (!$feedback->successful()) {
            return response()->json([
                "message" => "Something went wrong"
            ], 502);
        }

        $status = $feedback->json('data.txstatus');
        $payment = Payment::where('reference', $reference)->first();

        if (!$payment) {
            return response()->json([
                'message' => 'Payment not found',
            ], 404);
        }

        if (in_array($status, [1, '1'], true)) {
            if ($payment->payment_purpose === 'COD_DEBT_PAYMENT') {
                $this->markPaymentPaid($payment);

                return response()->json([
                    'message' => 'COD commission debt payment confirmed.',
                    'payment_status' => 'PAID',
                ]);
            }

            $order = Order::find($payment->order_id);

            if (!$order) {
                return response()->json([
                    'message' => 'Order not found',
                ], 404);
            }

            $this->markPaymentPaid($payment);

            return response()->json([
                'message' => $feedback->json(),
                'payment_status' => 'PAID',
                'order' => $order,
                'redirect' => "/success"
            ]);
        }

        if ($this->isFailedStatus($status)) {
            $this->markPaymentFailed($payment);
            $payment->refresh();

            return response()->json([
                'message' => $payment->payment_status === 'FAILED'
                    ? 'Payment failed'
                    : 'Payment has already been confirmed',
                'payment_status' => $payment->payment_status,
                'redirect' => $payment->payment_status === 'FAILED' ? '/failed' : '/success',
            ]);
        }
        if (in_array($status, [0, '0'], true)) {
            $payment->update(['payment_status' => 'PENDING']);

            return response()->json([
                'message' => 'Payment pending',
                'payment_status' => $payment->payment_status,
                'redirect' => "/pending",

            ]);
        }
        return response()->json([
            'message' => 'Payment is still pending',
            'payment_status' => $payment->payment_status,
        ]);
    }

    public function markPaymentPaid(Payment $payment): bool
    {
        $orderId = DB::transaction(function () use ($payment) {
            $lockedPayment = Payment::whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPayment->payment_status === 'PAID') {
                return null;
            }

            $order = $lockedPayment->order_id === null
                ? null
                : Order::whereKey($lockedPayment->order_id)->lockForUpdate()->firstOrFail();
            $alreadyPaid = $order?->payments()
                ->where('payment_status', 'PAID')
                ->exists() ?? false;

            $lockedPayment->update(['payment_status' => 'PAID']);

            if ($lockedPayment->payment_purpose === 'COD_DEBT_PAYMENT') {
                app(CodDebtService::class)->settleDebtPayment($lockedPayment->id);
                return null;
            }

            if (! $order || $alreadyPaid) {
                return null;
            }

            if ($lockedPayment->payment_purpose === 'COD_SERVICE_FEE') {
                $order->update(['handoff_code_expires_at' => now()->addDay()]);
            }

            return $order->id;
        });

        if ($orderId === null) {
            return false;
        }

        $order = Order::with('vendor')->findOrFail($orderId);

        if ($order->payment_method === 'CASH') {
            $code = Crypt::decryptString($order->handoff_code_encrypted);
            $message = 'Your Pay on Delivery code for order #'.$order->id.' is '.$code
                .'. It expires in 24 hours. Share it with the seller only when your order arrives.';

            try {
                $sms = MoolreService::sendMessage($order->phone_number, $message);
            } catch (ConnectionException $exception) {
                Log::warning('COD handoff code SMS could not be sent.', ['order_id' => $order->id]);
                $sms = null;
            }

            if ($sms instanceof Response && $sms->successful()) {
                $order->update(['handoff_code_sms_sent_at' => now()]);
            } elseif ($sms !== null) {
                Log::warning('COD handoff code SMS could not be sent.', [
                    'order_id' => $order->id,
                    'http_status' => $sms instanceof Response ? $sms->status() : null,
                ]);
            }
        }

        if ($order->vendor?->store_type === 'ENTERPRISE') {
            try {
                $sms = MoolreService::sendMessage(
                    $order->vendor->phone_number,
                    'Payment confirmed for order #'.$order->id.' from '.$order->customer_name.'. Please prepare it for delivery. Review the order in your Blue Space dashboard.',
                );
                if (! $sms instanceof Response || ! $sms->successful()) {
                    Log::warning('Enterprise paid order preparation SMS failed.', ['order_id' => $order->id]);
                }
            } catch (ConnectionException $exception) {
                Log::warning('Enterprise paid order preparation SMS failed.', [
                    'order_id' => $order->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        } elseif ($order->payment_method !== 'CASH') {
            try {
                MoolreService::sendMessage(
                    $order->vendor->phone_number,
                    'Payment released for order #'.$order->id.'. Your Blue Space balance has been updated.'
                );
            } catch (ConnectionException $exception) {
                Log::warning('Reseller payment release SMS failed.', [
                    'order_id' => $order->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        return true;
    }

    public function markPaymentFailed(Payment $payment): bool
    {
        return DB::transaction(function () use ($payment) {
            $lockedPayment = Payment::whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPayment->payment_status !== 'PENDING') {
                return false;
            }

            $lockedPayment->update(['payment_status' => 'FAILED']);
            if ($lockedPayment->payment_purpose === 'COD_DEBT_PAYMENT') {
                app(CodDebtService::class)->releaseDebtPaymentReservation($lockedPayment->id);
            } elseif ($lockedPayment->order_id !== null) {
                app(OrderPlacement::class)->releaseReservation($lockedPayment->order_id);
            }

            return true;
        });
    }

    public function verifyName(string $receiver, string $channel)
    {
        $response = Http::withHeaders([
            'X-API-USER' => config('services.moolre.api_user'),
            'X-API-PUBKEY' => config('services.moolre.public_key')
        ])->post($this->moolreUrl('/open/transact/validate'), [
            'type' => "1",
            "receiver" => $receiver,
            "channel" => $channel,
            "currency" => "GHS",
            "accountnumber" => config('services.moolre.account_number')
        ]);

        if (!$response->successful()) {
            return response()->json([
                'message' => 'The receiver could not be verified.',
                'data' => $response->json(),
            ], 502);
        }

        return response()->json([
            "message" => "Receiver found",
            "body" => $response->json('data')
        ]);
    }

    public function initiateTransfer(
        int|float|string $amount,
        int|string $channel,
        string $receiver,

        string $reference,
    ): Response {
        return Http::withHeaders([
            'X-API-USER' => config('services.moolre.api_user'),
            'X-API-KEY' => config('services.moolre.private_key')
        ])->post($this->moolreUrl('/open/transact/transfer'), [
            'type' => "1",
            "receiver" => $receiver,
            'amount' => $amount,
            "channel" => $channel,
            'externalref' => $reference,
            "currency" => "GHS",
            "accountnumber" => config('services.moolre.account_number'),
            "status" => "success"
        ]);
    }

    public function checkTransferStatus(string $reference): Response
    {
        return $this->transactionStatus($reference);
    }

    /**
     * Ask Moolre for the authoritative status of a transaction by our external reference.
     * Payload `data.txstatus`: 0 = pending, 1 = succeeded, 2 = failed. An unknown
     * reference comes back as code SS07 with no txstatus, which callers treat as pending.
     */
    public function transactionStatus(string $reference): Response
    {
        // X-API-KEY accepts either key (transfer status docs); X-API-PUBKEY is what the
        // payment status docs name. Sending both covers collections and payouts.
        return Http::withHeaders([
            'X-API-USER' => config('services.moolre.api_user'),
            'X-API-KEY' => config('services.moolre.private_key') ?: config('services.moolre.public_key'),
            'X-API-PUBKEY' => config('services.moolre.public_key'),
            'Content-Type' => 'application/json',
        ])->post($this->moolreUrl('/open/transact/status'), [
            'type' => 1,
            'idtype' => 1,
            'id' => $reference,
            'accountnumber' => config('services.moolre.account_number'),
        ]);
    }

    /**
     * Moolre documents 2 as failed; 3 is kept for backwards compatibility.
     */
    public function isFailedStatus(mixed $txstatus): bool
    {
        return in_array((string) $txstatus, ['2', '3'], true);
    }

    private function moolreUrl(string $path): string
    {
        return rtrim(config('services.moolre.api_url'), '/') . $path;
    }
}
