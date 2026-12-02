<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StoreEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StoreTrackingController extends Controller
{
    // Repeat events from the same visitor inside these windows are counted once.
    private const DEDUPE_MINUTES = [
        'store_view' => 30,
        'product_view' => 30,
        'add_to_cart' => 1,
        'checkout_started' => 5,
    ];

    private const SOURCES = [
        'whatsapp' => ['whatsapp', 'wa.me'],
        'instagram' => ['instagram'],
        'facebook' => ['facebook', 'fb.com', 'fb.me', 'messenger'],
        'tiktok' => ['tiktok'],
        'x' => ['twitter', 't.co', 'x.com'],
        'google' => ['google'],
        'marketplace' => ['marketplace'],
    ];

    public function track(Request $request)
    {
        $validated = $request->validate([
            'store' => ['required', 'string', 'max:255'],
            'event' => ['required', 'string', Rule::in(StoreEvent::TYPES)],
            'product_id' => ['nullable', 'integer', 'required_if:event,product_view,add_to_cart'],
            'visitor_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'referrer' => ['nullable', 'string', 'max:2048'],
            'source' => ['nullable', 'string', 'max:64'],
        ]);

        $vendor = User::where('link', $validated['store'])->whereNull('suspended_at')->first();

        if (! $vendor) {
            return response()->json(['message' => 'Store not found'], 404);
        }

        // A seller browsing their own store shouldn't inflate their numbers.
        if ($request->user('sanctum')?->id === $vendor->id) {
            return response()->noContent();
        }

        $productId = $validated['product_id'] ?? null;

        if ($productId !== null
            && ! Product::whereKey($productId)->where('vendor_id', $vendor->id)->exists()) {
            throw ValidationException::withMessages(['product_id' => 'Unknown product for this store.']);
        }

        $isDuplicate = StoreEvent::where('vendor_id', $vendor->id)
            ->where('event_type', $validated['event'])
            ->where('visitor_id', $validated['visitor_id'])
            ->where('product_id', $productId)
            ->where('created_at', '>=', now()->subMinutes(self::DEDUPE_MINUTES[$validated['event']]))
            ->exists();

        if (! $isDuplicate) {
            StoreEvent::create([
                'vendor_id' => $vendor->id,
                'product_id' => $productId,
                'event_type' => $validated['event'],
                'visitor_id' => $validated['visitor_id'],
                'source' => $this->classifySource($validated['source'] ?? null, $validated['referrer'] ?? null),
            ]);
        }

        return response()->noContent();
    }

    /**
     * Reduce a utm/ref tag or referrer URL to a coarse channel; the raw URL is never stored.
     */
    private function classifySource(?string $source, ?string $referrer): string
    {
        $candidate = strtolower(trim((string) ($source ?: parse_url((string) $referrer, PHP_URL_HOST))));

        if ($candidate === '') {
            return 'direct';
        }

        foreach (self::SOURCES as $channel => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($candidate, $needle)) {
                    return $channel;
                }
            }
        }

        $ownHost = parse_url((string) config('app.frontend_url'), PHP_URL_HOST);

        return $ownHost && str_contains($candidate, preg_replace('/^www\./', '', $ownHost))
            ? 'blue_space'
            : 'other';
    }
}
