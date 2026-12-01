<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

class PaymentService
{
    public function createPayment(Order $order)
    {
        $amount = $order->total_amount;

        // Generate reference
        $reference = "BS-{$order->id}-" . strtoupper(Str::random(6));


        // Make call to generate payment link
        $feedback = Http::withHeaders([
            'X-API-USER' => config('services.moolre.api_user'),
            'Content-Type' => 'application/json',
            'X-API-PUBKEY' => config('services.moolre.public_key')
        ])->post(
            $this->moolreUrl('/embed/link'),
            [
                'type' => 1,
                'amount' => $amount,
                'currency' => 'GHS',
                'accountnumber' => config('services.moolre.account_number'),
                'email' => config('services.moolre.email'),
                'externalref' => $reference,
                'callback' => config('services.moolre.callback_url'),
                'redirect' => config('app.frontend_url') . '/success',
                'reusable' => '0',
            ]
        );

        // If call is success create payment in DB and return response
        if ($feedback->successful()) {
            $payment = Payment::create([
                'order_id' => $order->id,
                'vendor_id' => $order->vendor_id,
                'amount' => $amount,
                'payment_method' => $order->payment_method,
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
            return response()->json([
                'message' => "Something went wrong"
            ], 502);
        }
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

            $order = Order::whereKey($lockedPayment->order_id)
                ->lockForUpdate()
                ->firstOrFail();
            $alreadyPaid = $order->payments()
                ->where('payment_status', 'PAID')
                ->exists();

            $lockedPayment->update(['payment_status' => 'PAID']);

            return $alreadyPaid ? null : $order->id;
        });

        if ($orderId === null) {
            return false;
        }

        $order = Order::with('vendor')->findOrFail($orderId);

        try {
            MoolreService::sendMessage(
                $order->vendor->phone_number,
                "Payment received for order #" . $order->id . " from " . $order->customer_name
                    . ". Kindly review it here " . config('app.frontend_url') . "/login"
            );
        } catch (ConnectionException $exception) {
            Log::warning('Paid order seller notification failed.', [
                'order_id' => $order->id,
                'exception' => $exception->getMessage(),
            ]);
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
