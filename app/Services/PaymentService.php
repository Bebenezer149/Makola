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
            'X-API-USER' => 'bluespace0fficial',
            'Content-Type' => 'application/json',
            'X-API-PUBKEY' => env('X-API-PUBKEY')
        ])->post(
            'https://api.moolre.com/embed/link',
            [
                'type' => 1,
                'amount' => $amount,
                'currency' => 'GHS',
                'accountnumber' => env('ACCOUNTNUMBER'),
                'email' => env('MOOLRE_EMAIL'),
                'externalref' => $reference,
                'callback' => 'https://makola-pzk5.onrender.com/api/moolre/callback',
                'redirect' => env('FRONTEND_URL') . '/success',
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

        $feedback = Http::withHeaders([
            'X-API-USER' => 'bluespace0fficial',
            'Content-Type' => 'application/json',
        ])->post('https://sandbox.moolre.com/open/transact/status', [
            'type' => 1,
            'idtype' => 1,
            'id' => $reference,
            "accountnumber" => env('ACCOUNTNUMBER')
        ]);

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

        if (in_array($status, [3, '3'], true)) {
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
                "An Order has been placed with payment made by " . $order->customer_name . ". Kindly review it here " . env('FRONTEND_URL') . "/login"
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
            'X-API-USER' => "bluespace0fficial",
            'X-API-PUBKEY' => env('X-API-PUBKEY')
        ])->post("https://api.moolre.com/open/transact/validate", [
            'type' => "1",
            "receiver" => $receiver,
            "channel" => $channel,
            "currency" => "GHS",
            "accountnumber" => env('ACCOUNTNUMBER')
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
            'X-API-USER' => "bluespace0fficial",
            'X-API-KEY' => env('PRIVATE')
        ])->post("https://api.moolre.com/open/transact/transfer", [
            'type' => "1",
            "receiver" => $receiver,
            'amount' => $amount,
            "channel" => $channel,
            'externalref' => $reference,
            "currency" => "GHS",
            "accountnumber" => env('ACCOUNTNUMBER'),
            "status" => "success"
        ]);
    }

    public function checkTransferStatus(string $reference): Response
    {
        return Http::withHeaders([
            'X-API-USER' => 'bluespace0fficial',
        ])->post('https://sandbox.moolre.com/open/transact/status', [
            'type' => 1,
            'idtype' => 1,
            'id' => $reference,
            'accountnumber' => env('ACCOUNTNUMBER'),
        ]);
    }
}
