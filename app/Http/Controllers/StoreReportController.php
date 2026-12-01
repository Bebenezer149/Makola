<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StoreReport;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class StoreReportController extends Controller
{
    /**
     * Public: a shopper contacts Blue Space support or reports a store/product.
     * Goes to the Blue Space team, never to the seller.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'store' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['report', 'support'])],
            'reason' => ['required', 'string', Rule::in(
                $request->input('type') === 'report' ? StoreReport::REPORT_REASONS : StoreReport::SUPPORT_TOPICS
            )],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'contact' => [$request->input('type') === 'support' ? 'required' : 'nullable', 'string', 'max:255'],
            'product_id' => ['nullable', 'integer'],
        ], [
            'contact.required' => 'Add an email or phone number so we can get back to you.',
            'message.min' => 'Please describe the issue in a little more detail.',
        ]);

        $vendor = User::where('link', $validated['store'])->first();
        if (! $vendor) {
            return response()->json(['message' => 'Store not found'], 404);
        }

        $productId = $validated['product_id'] ?? null;
        if ($productId !== null && ! Product::whereKey($productId)->where('vendor_id', $vendor->id)->exists()) {
            throw ValidationException::withMessages(['product_id' => 'Unknown product for this store.']);
        }

        $report = StoreReport::create([
            'vendor_id' => $vendor->id,
            'product_id' => $productId,
            'type' => $validated['type'],
            'reason' => $validated['reason'],
            'message' => trim($validated['message']),
            'contact' => isset($validated['contact']) ? trim($validated['contact']) : null,
        ]);

        $this->notifySupport($report, $vendor);

        return response()->json([
            'message' => $report->type === 'report'
                ? 'Thanks for reporting this. Our team will review it.'
                : 'Thanks, our support team will get back to you soon.',
            'reference' => $report->reference(),
        ], 201);
    }

    private function notifySupport(StoreReport $report, User $vendor): void
    {
        $to = config('services.support.email');
        if (! $to) {
            Log::warning('Store report received but SUPPORT_EMAIL is not set.', ['reference' => $report->reference()]);
            return;
        }

        $product = $report->product_id ? Product::find($report->product_id) : null;
        $body = implode("\n", array_filter([
            ($report->type === 'report' ? 'Abuse report' : 'Support request').' '.$report->reference(),
            'Store: '.$vendor->business_name.' ('.config('app.frontend_url').'/store/'.$vendor->link.')',
            'Seller: '.$vendor->email.' / '.$vendor->phone_number,
            $product ? 'Product: '.$product->product_name.' (#'.$product->id.')' : null,
            'Reason: '.$report->reason,
            'Contact: '.($report->contact ?: 'not provided'),
            '',
            $report->message,
        ], fn ($line) => $line !== null));

        // A mail failure must not lose the report; it is already stored.
        try {
            Mail::raw($body, function ($mail) use ($to, $report) {
                $mail->to($to)->subject('[Blue Space] '.$report->reference().' '.$report->reason);
            });
        } catch (TransportExceptionInterface $exception) {
            Log::error('Could not email store report.', [
                'reference' => $report->reference(),
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
