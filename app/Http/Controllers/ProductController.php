<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\User;
use App\Models\ResellerApplication;
use App\Models\ResellerProductListing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function createProduct(Request $request)
    {
        $validated = $request->validate([
            'product_name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:65535'],
            'price' => ['required', 'numeric', 'min:0'],
            'quantity' => ['required', 'integer', 'min:0'],
            'img' => ['required', 'url', 'max:2048'],
            'images' => ['nullable', 'array', 'max:6'],
            'images.*' => ['required', 'url', 'max:2048'],
            'category' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['AVAILABLE', 'OUT_OF_STOCK'])],
        ]);

        $validated['status'] = (int) ($validated['quantity'] ?? 0) === 0 ? 'OUT_OF_STOCK' : 'AVAILABLE';

        $imageUrls = $validated['images'] ?? [];
        unset($validated['images']);

        $product = DB::transaction(function () use ($request, $validated, $imageUrls) {
            $product = Product::create([
                'vendor_id' => $request->user()->id,
                ...$validated,
            ]);

            if ($imageUrls !== []) {
                $product->product_image()->createMany(
                    array_map(fn (string $url) => ['secondary_url' => $url], $imageUrls)
                );
            }

            return $product->load('product_image');
        });

        return response()->json([
            'message' => 'Success',
            'product' => $product,
        ], 201);
    }

    public function fetchProducts()
    {
        $foundProducts = Product::with('product_image')
            ->where('vendor_id', auth()->id())
            ->get();

        return response()->json([
            'message' => 'Products Retrieved Successfully',
            'products' => $foundProducts,
        ]);
    }

    public function fetchOneProduct(Request $request)
    {
        $id = $request->input('id');

        $foundProduct = Product::where('id', $id)
            ->where('vendor_id', $request->user()->id)
            ->with('product_image')
            ->firstOrFail();

        return response()->json([
            'message' => 'Product retrieved successfully',
            'product' => $foundProduct,
        ]);
    }

    public function updateProduct(Request $request)
    {
        $id = $request->input('id');
        $product = Product::findOrFail($id);

        if ((int) $product->vendor_id !== (int) $request->user()->id) {
            return response()->json([
                'message' => 'Cannot update product',
            ], 403);
        }

        $validated = $request->validate([
            'product_name' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'string', 'max:65535'],
            'category' => ['nullable', 'string', 'max:255'],
            'price' => ['sometimes', 'numeric', 'min:0'],
            'quantity' => ['sometimes', 'integer', 'min:0'],
            'img' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'images' => ['nullable', 'array', 'max:6'],
            'images.*' => ['required', 'url', 'max:2048'],
            'status' => ['sometimes', Rule::in(['AVAILABLE', 'OUT_OF_STOCK'])],
        ]);

        if (array_key_exists('quantity', $validated)) {
            $validated['status'] = (int) $validated['quantity'] === 0 ? 'OUT_OF_STOCK' : 'AVAILABLE';
        }

        $hasImages = $request->boolean('images_present') || array_key_exists('images', $validated);
        $imageUrls = $validated['images'] ?? [];
        unset($validated['images']);

        $product = DB::transaction(function () use ($product, $validated, $hasImages, $imageUrls) {
            $product->update($validated);
            ResellerProductListing::where('product_id', $product->id)
                ->where('reseller_price', '<', $product->price)
                ->update(['is_active' => false]);

            if ($hasImages) {
                $product->product_image()->delete();

                if ($imageUrls !== []) {
                    $product->product_image()->createMany(
                        array_map(fn (string $url) => ['secondary_url' => $url], $imageUrls)
                    );
                }
            }

            return $product->load('product_image');
        });

        return response()->json([
            'message' => 'Product updated successfully',
            'product' => $product,
        ], 200);
    }

    public function deleteProduct(Request $request)
    {
        $id = $request->input('id');
        $foundProduct = Product::findOrFail($id);

        if ((int) $foundProduct->vendor_id !== (int) auth()->id()) {
            return response()->json([
                'message' => 'Cannot delete Product',
            ], 403);
        }

        DB::transaction(function () use ($foundProduct) {
            $foundProduct->product_image()->delete();
            $foundProduct->delete();
        });

        return response()->json([
            'message' => 'Product deleted successfully',
        ], 200);
    }

    public function showStore(Request $request)
    {
        $link = $request->query('link');

        $vendor = User::where('link', $link)->whereNull('suspended_at')->firstOrFail();

        $ownedProducts = Product::with('product_image')
            ->where('vendor_id', $vendor->id)
            ->get();
        $approvedEnterpriseIds = ResellerApplication::where('reseller_id', $vendor->id)
            ->where('status', 'APPROVED')->pluck('enterprise_id');
        $resellerProducts = $vendor->store_type === 'MICRO_STORE' ? ResellerProductListing::with('product.product_image')
            ->where('reseller_id', $vendor->id)
            ->where('is_active', true)
            ->whereIn('product_id', Product::whereIn('vendor_id', $approvedEnterpriseIds)
                ->whereHas('user', fn ($query) => $query->where('store_type', 'ENTERPRISE')->whereNull('suspended_at'))
                ->where('status', 'AVAILABLE')->where('quantity', '>', 0)->select('id'))
            ->get()
            ->map(function (ResellerProductListing $listing) {
                $product = $listing->product;
                if (! $product) return null;
                $product->setAttribute('reseller_listing_id', $listing->id);
                $product->setAttribute('price', $listing->reseller_price);
                $product->setAttribute('vendor_id', null);
                return $product;
            })->filter() : collect();
        $foundProduct = $ownedProducts->concat($resellerProducts)->values();
        $codEligible = app(\App\Services\CodDebtService::class)->isEligible($vendor);

        return response()->json([
            'message' => 'products retrieved successfully',
            'products' => $foundProduct,
            'business_name' => $vendor->business_name,
            'store_id' => $vendor->id,
            'store_type' => $vendor->store_type,
            'business_location' => $vendor->business_location,
            'business_latitude' => $vendor->business_latitude,
            'business_longitude' => $vendor->business_longitude,
            'phone_number' => $vendor->phone_number,
            'email' => $vendor->email,
            'profile_picture' => $vendor->profile_picture,
            'banner' => $vendor->banner,
            'rating' => \App\Models\StoreReview::summaryFor($vendor->id),
            'cod_available' => $resellerProducts->isEmpty() && $codEligible
                && abs(min(0, (float) $vendor->cod_debt_balance))
                    + (float) $vendor->cod_reserved_commission
                    < \App\Services\CodDebtService::COD_PAUSE_THRESHOLD,
        ]);
    }
}
