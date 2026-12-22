<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ResellerApplication;
use App\Models\ResellerProductListing;
use App\Models\User;
use App\Services\MoolreService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockUpController extends Controller
{
    public function marketplace()
    {
        $enterprises = User::query()
            ->where('role', 'SELLER')
            ->where('store_type', 'ENTERPRISE')
            ->whereNull('suspended_at')
            ->whereHas('products', fn ($query) => $query
                ->where('status', 'AVAILABLE')
                ->where('quantity', '>', 0))
            ->select(['id', 'business_name', 'link', 'profile_picture', 'banner', 'business_location'])
            ->withCount(['products as stock_up_products' => fn ($query) => $query
                ->where('status', 'AVAILABLE')
                ->where('quantity', '>', 0)])
            ->orderBy('business_name')
            ->get();

        $productsByEnterprise = Product::query()
            ->whereIn('vendor_id', $enterprises->pluck('id'))
            ->where('status', 'AVAILABLE')
            ->where('quantity', '>', 0)
            ->orderBy('product_name')
            ->get(['id', 'vendor_id', 'product_name', 'description', 'category', 'price', 'quantity', 'img'])
            ->groupBy('vendor_id')
            ->map(fn ($products) => $products->values());

        return response()->json([
            'data' => $enterprises->map(fn (User $enterprise) => [
                'id' => $enterprise->id,
                'business_name' => $enterprise->business_name,
                'link' => $enterprise->link,
                'profile_picture' => $enterprise->profile_picture,
                'banner' => $enterprise->banner,
                'business_location' => $enterprise->business_location,
                'stock_up_products' => $enterprise->stock_up_products,
                'products' => $productsByEnterprise->get($enterprise->id, collect()),
            ])->values(),
        ]);
    }

    public function enterprises()
    {
        return User::query()
            ->where('role', 'SELLER')
            ->where('store_type', 'ENTERPRISE')
            ->whereNull('suspended_at')
            ->select(['id', 'business_name', 'link', 'profile_picture', 'business_location'])
            ->withCount(['products as stock_up_products' => fn ($query) => $query->where('status', 'AVAILABLE')->where('quantity', '>', 0)])
            ->orderBy('business_name')
            ->paginate(20);
    }

    public function apply(Request $request, User $enterprise)
    {
        $reseller = $request->user();
        abort_unless($reseller->role === 'SELLER' && $reseller->store_type === 'MICRO_STORE', 403);
        abort_unless($enterprise->role === 'SELLER' && $enterprise->store_type === 'ENTERPRISE' && ! $enterprise->suspended_at, 404);
        abort_if($enterprise->id === $reseller->id, 422, 'You cannot apply to your own enterprise.');

        $application = ResellerApplication::firstOrNew([
            'enterprise_id' => $enterprise->id,
            'reseller_id' => $reseller->id,
        ]);
        if ($application->exists && in_array($application->status, ['PENDING', 'APPROVED'], true)) {
            throw ValidationException::withMessages(['application' => 'An application is already active for this enterprise.']);
        }
        $application->fill(['status' => 'PENDING', 'message' => $request->validate(['message' => 'nullable|string|max:1000'])['message'] ?? null]);
        $application->save();

        $dashboardUrl = rtrim((string) config('app.frontend_url'), '/').'/dashboard';
        $productPageUrl = rtrim((string) config('app.frontend_url'), '/').'/store/'.rawurlencode((string) $enterprise->link);
        $message = 'New reseller application from '.$reseller->business_name.'. Review it in your dashboard: '
            .$dashboardUrl.'. Your product page: '.$productPageUrl;

        try {
            $sms = MoolreService::sendMessage($enterprise->phone_number, $message);
            if (! $sms instanceof Response || ! $sms->successful()) {
                Log::warning('Reseller application SMS notification was rejected.', [
                    'application_id' => $application->id,
                    'enterprise_id' => $enterprise->id,
                    'http_status' => $sms instanceof Response ? $sms->status() : null,
                ]);
            }
        } catch (ConnectionException $exception) {
            Log::warning('Reseller application SMS notification could not be sent.', [
                'application_id' => $application->id,
                'enterprise_id' => $enterprise->id,
                'exception' => $exception->getMessage(),
            ]);
        }

        return response()->json(['application' => $application], 201);
    }

    public function myApplications(Request $request)
    {
        return ResellerApplication::with('enterprise:id,business_name,link,profile_picture,business_location')
            ->where('reseller_id', $request->user()->id)
            ->latest()
            ->get();
    }

    public function enterpriseApplications(Request $request)
    {
        abort_unless($request->user()->store_type === 'ENTERPRISE', 403);

        return ResellerApplication::with('reseller:id,business_name,profile_picture,business_location')
            ->where('enterprise_id', $request->user()->id)
            ->latest()
            ->get();
    }

    public function updateApplication(Request $request, ResellerApplication $application)
    {
        abort_unless((int) $application->enterprise_id === (int) $request->user()->id, 404);
        abort_unless($request->user()->store_type === 'ENTERPRISE', 403);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['APPROVED', 'REJECTED', 'SUSPENDED'])],
        ]);
        if ($validated['status'] === 'SUSPENDED' && $application->status !== 'APPROVED') {
            throw ValidationException::withMessages(['status' => 'Only an approved reseller can be suspended.']);
        }
        if ($validated['status'] === 'APPROVED' && ! User::whereKey($application->reseller_id)
            ->where('role', 'SELLER')->where('store_type', 'MICRO_STORE')->whereNull('suspended_at')->exists()) {
            throw ValidationException::withMessages(['status' => 'Only an active Micro Store can be approved as a reseller.']);
        }
        $application->update($validated);
        if ($validated['status'] !== 'APPROVED') {
            ResellerProductListing::where('reseller_id', $application->reseller_id)
                ->whereHas('product', fn ($query) => $query->where('vendor_id', $application->enterprise_id))
                ->update(['is_active' => false]);
        }

        return response()->json(['application' => $application->fresh('reseller:id,business_name')]);
    }

    public function catalog(Request $request, User $enterprise)
    {
        $reseller = $request->user();
        abort_unless($reseller->role === 'SELLER' && $reseller->store_type === 'MICRO_STORE', 403);
        abort_unless($enterprise->role === 'SELLER' && $enterprise->store_type === 'ENTERPRISE' && ! $enterprise->suspended_at, 404);
        $approved = ResellerApplication::where('enterprise_id', $enterprise->id)
            ->where('reseller_id', $reseller->id)->where('status', 'APPROVED')->exists();
        abort_unless($approved, 403, 'Apply and wait for approval to view this enterprise catalog.');

        return Product::with('product_image')
            ->where('vendor_id', $enterprise->id)
            ->where('status', 'AVAILABLE')->where('quantity', '>', 0)
            ->orderBy('product_name')->paginate(24);
    }

    public function listings(Request $request)
    {
        return ResellerProductListing::with('product:id,product_name,description,category,price,quantity,img,status,vendor_id')
            ->where('reseller_id', $request->user()->id)->latest()->get();
    }

    public function saveListing(Request $request)
    {
        $reseller = $request->user();
        abort_unless($reseller->role === 'SELLER' && $reseller->store_type === 'MICRO_STORE', 403);
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'reseller_price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
        ]);

        $listing = DB::transaction(function () use ($reseller, $validated) {
            $product = Product::whereKey($validated['product_id'])->lockForUpdate()->firstOrFail();
            $approved = ResellerApplication::where('enterprise_id', $product->vendor_id)
                ->where('reseller_id', $reseller->id)->where('status', 'APPROVED')->exists();
            $enterprise = User::whereKey($product->vendor_id)->where('store_type', 'ENTERPRISE')->whereNull('suspended_at')->exists();
            abort_unless($approved && $enterprise, 403, 'This enterprise has not approved your reseller application.');
            if ((float) $validated['reseller_price'] < (float) $product->price) {
                throw ValidationException::withMessages(['reseller_price' => 'Your price must be at least the enterprise price.']);
            }

            return ResellerProductListing::updateOrCreate(
                ['reseller_id' => $reseller->id, 'product_id' => $product->id],
                ['reseller_price' => $validated['reseller_price'], 'is_active' => true],
            );
        });

        return response()->json(['listing' => $listing->load('product:id,product_name,description,category,price,quantity,img,status,vendor_id')], 201);
    }

    public function deleteListing(Request $request, ResellerProductListing $listing)
    {
        abort_unless((int) $listing->reseller_id === (int) $request->user()->id, 404);
        $listing->update(['is_active' => false]);

        return response()->json(['message' => 'Listing removed from your storefront.']);
    }
}
