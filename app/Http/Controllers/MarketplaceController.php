<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;

class MarketplaceController extends Controller
{
    //

    public function fetchProductsForShelf(Request $request){
       // Only the store's public slug and name are exposed, so shelf items can link to the store.
       $products=Product::with(['product_image', 'user:id,link,business_name'])
           ->where('status','AVAILABLE')
           ->whereHas('user', fn ($query) => $query->whereNull('suspended_at'))
           ->get();
       return response()->json($products);
    }
    public function fetchSellersForMarket(Request $request){
        // Public storefront details only: never expose sellers' email, phone or account fields.
        $sellers=User::select(['id', 'business_name', 'link', 'profile_picture', 'banner', 'store_type', 'business_location'])
            ->whereNull('suspended_at')
            ->withCount(['products as available_products' => fn ($query) => $query->where('status', 'AVAILABLE')])
            ->withCount(['reviews as rating_count' => fn ($query) => $query->where('is_hidden', false)])
            ->withAvg(['reviews as rating_average' => fn ($query) => $query->where('is_hidden', false)], 'rating')
            ->paginate(10);

        return response()->json($sellers);
    }
}
