<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StoreEvent;
use App\Models\StoreReview;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StoreInsightsController extends Controller
{
    private const SOURCE_LABELS = [
        'whatsapp' => 'WhatsApp',
        'instagram' => 'Instagram',
        'facebook' => 'Facebook',
        'tiktok' => 'TikTok',
        'x' => 'X (Twitter)',
        'google' => 'Google',
        'marketplace' => 'Blue Space Marketplace',
        'blue_space' => 'Blue Space',
        'direct' => 'Direct / shared link',
        'other' => 'Other websites',
    ];

    public function show(Request $request)
    {
        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'in:7,30,90'],
        ]);

        $vendorId = $request->user()->id;
        $days = (int) ($validated['days'] ?? 30);
        $to = CarbonImmutable::now();
        $from = $to->subDays($days - 1)->startOfDay();
        $previousFrom = $from->subDays($days);

        $totals = $this->totals($vendorId, $from, $to);
        $previous = $this->totals($vendorId, $previousFrom, $from);
        $products = $this->productStats($vendorId, $from, $to);
        $sources = $this->sources($vendorId, $from, $to);
        $daily = $this->daily($vendorId, $from, $to, $days);
        $busiestDay = $this->busiestWeekday($daily);

        return response()->json([
            'range' => [
                'days' => $days,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
            'totals' => $totals,
            'changes' => collect(['store_views', 'unique_visitors', 'orders', 'revenue'])
                ->mapWithKeys(fn ($key) => [$key => $this->percentChange($totals[$key], $previous[$key])]),
            'funnel' => $this->funnel($vendorId, $from, $to, $totals),
            'daily' => $daily,
            'products' => $products,
            'sources' => $sources,
            'busiest_day' => $busiestDay,
            'rating' => StoreReview::summaryFor($vendorId),
            'recent_reviews' => StoreReview::visible()
                ->where('vendor_id', $vendorId)
                ->latest()
                ->limit(5)
                ->get(['id', 'rating', 'comment', 'reviewer_name', 'created_at']),
            'insights' => $this->insights($totals, $previous, $products, $sources, $busiestDay),
        ]);
    }

    private function events(int $vendorId, CarbonImmutable $from, CarbonImmutable $to)
    {
        return StoreEvent::where('vendor_id', $vendorId)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to->addSecond());
    }

    private function paidOrders(int $vendorId, CarbonImmutable $from, CarbonImmutable $to)
    {
        return Order::paid()
            ->where('vendor_id', $vendorId)
            ->where('status', '!=', 'CANCELLED')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to->addSecond());
    }

    private function totals(int $vendorId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $counts = $this->events($vendorId, $from, $to)
            ->select('event_type', DB::raw('count(*) as total'))
            ->groupBy('event_type')
            ->pluck('total', 'event_type');

        $uniqueVisitors = (int) $this->events($vendorId, $from, $to)->distinct()->count('visitor_id');
        $orders = $this->paidOrders($vendorId, $from, $to);
        $orderCount = (int) (clone $orders)->count();

        return [
            'store_views' => (int) ($counts['store_view'] ?? 0),
            'unique_visitors' => $uniqueVisitors,
            'product_views' => (int) ($counts['product_view'] ?? 0),
            'add_to_carts' => (int) ($counts['add_to_cart'] ?? 0),
            'checkouts_started' => (int) ($counts['checkout_started'] ?? 0),
            'orders' => $orderCount,
            'revenue' => round((float) (clone $orders)->sum('subtotal_amount'), 2),
            'conversion_rate' => $uniqueVisitors > 0 ? round($orderCount / $uniqueVisitors * 100, 1) : 0.0,
        ];
    }

    /**
     * Distinct shoppers reaching each step, so every bar counts people, not clicks.
     */
    private function funnel(int $vendorId, CarbonImmutable $from, CarbonImmutable $to, array $totals): array
    {
        $visitorsByStep = $this->events($vendorId, $from, $to)
            ->select('event_type', DB::raw('count(distinct visitor_id) as visitors'))
            ->groupBy('event_type')
            ->pluck('visitors', 'event_type');

        return [
            ['step' => 'visited', 'label' => 'Visited your store', 'visitors' => $totals['unique_visitors']],
            ['step' => 'viewed_product', 'label' => 'Viewed a product', 'visitors' => (int) ($visitorsByStep['product_view'] ?? 0)],
            ['step' => 'added_to_cart', 'label' => 'Added to cart', 'visitors' => (int) ($visitorsByStep['add_to_cart'] ?? 0)],
            ['step' => 'started_checkout', 'label' => 'Started checkout', 'visitors' => (int) ($visitorsByStep['checkout_started'] ?? 0)],
            ['step' => 'paid', 'label' => 'Paid', 'visitors' => $totals['orders']],
        ];
    }

    private function daily(int $vendorId, CarbonImmutable $from, CarbonImmutable $to, int $days): array
    {
        $views = $this->events($vendorId, $from, $to)
            ->where('event_type', 'store_view')
            ->select(DB::raw('date(created_at) as day'), DB::raw('count(*) as views'), DB::raw('count(distinct visitor_id) as visitors'))
            ->groupBy('day')
            ->get()
            ->keyBy(fn ($row) => (string) $row->day);

        $orders = $this->paidOrders($vendorId, $from, $to)
            ->select(DB::raw('date(created_at) as day'), DB::raw('count(*) as orders'))
            ->groupBy('day')
            ->pluck('orders', 'day');

        return collect(range(0, $days - 1))->map(function (int $offset) use ($from, $views, $orders) {
            $date = $from->addDays($offset);
            $key = $date->toDateString();

            return [
                'date' => $key,
                'views' => (int) ($views[$key]->views ?? 0),
                'visitors' => (int) ($views[$key]->visitors ?? 0),
                'orders' => (int) ($orders[$key] ?? 0),
            ];
        })->all();
    }

    private function productStats(int $vendorId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $stats = $this->events($vendorId, $from, $to)
            ->whereNotNull('product_id')
            ->select(
                'product_id',
                DB::raw("sum(case when event_type = 'product_view' then 1 else 0 end) as views"),
                DB::raw("count(distinct case when event_type = 'product_view' then visitor_id end) as unique_viewers"),
                DB::raw("sum(case when event_type = 'add_to_cart' then 1 else 0 end) as add_to_carts")
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $unitsSold = OrderItem::query()
            ->whereIn('order_id', $this->paidOrders($vendorId, $from, $to)->select('id'))
            ->select('product_id', DB::raw('sum(quantity) as units'))
            ->groupBy('product_id')
            ->pluck('units', 'product_id');

        return Product::where('vendor_id', $vendorId)
            ->get(['id', 'product_name', 'img', 'price', 'quantity', 'status'])
            ->map(function (Product $product) use ($stats, $unitsSold) {
                $views = (int) ($stats[$product->id]->views ?? 0);
                $addToCarts = (int) ($stats[$product->id]->add_to_carts ?? 0);

                return [
                    'product_id' => $product->id,
                    'product_name' => $product->product_name,
                    'img' => $product->img,
                    'price' => $product->price,
                    'stock' => (int) $product->quantity,
                    'status' => $product->status,
                    'views' => $views,
                    'unique_viewers' => (int) ($stats[$product->id]->unique_viewers ?? 0),
                    'add_to_carts' => $addToCarts,
                    'units_sold' => (int) ($unitsSold[$product->id] ?? 0),
                    'cart_rate' => $views > 0 ? round(min($addToCarts / $views, 1) * 100, 1) : 0.0,
                ];
            })
            ->sortBy([['views', 'desc'], ['add_to_carts', 'desc'], ['units_sold', 'desc']])
            ->values()
            ->all();
    }

    private function sources(int $vendorId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->events($vendorId, $from, $to)
            ->where('event_type', 'store_view')
            ->select('source', DB::raw('count(distinct visitor_id) as visitors'))
            ->groupBy('source')
            ->orderByDesc('visitors')
            ->get()
            ->map(fn ($row) => [
                'source' => $row->source,
                'label' => self::SOURCE_LABELS[$row->source] ?? ucfirst($row->source),
                'visitors' => (int) $row->visitors,
            ])
            ->all();
    }

    private function busiestWeekday(array $daily): ?string
    {
        $byWeekday = collect($daily)
            ->groupBy(fn ($day) => CarbonImmutable::parse($day['date'])->format('l'))
            ->map(fn (Collection $days) => $days->sum('views'));

        return $byWeekday->max() > 0 ? $byWeekday->sortDesc()->keys()->first() : null;
    }

    private function percentChange(float|int $current, float|int $previous): ?float
    {
        if ($previous == 0) {
            return $current > 0 ? null : 0.0;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    /**
     * Plain-language suggestions for the seller, most urgent first.
     */
    private function insights(array $totals, array $previous, array $products, array $sources, ?string $busiestDay): array
    {
        $insights = [];

        if ($totals['store_views'] === 0) {
            return [[
                'type' => 'tip',
                'title' => 'Get your first visitors',
                'message' => 'No one has visited your store in this period yet. Share your store link on WhatsApp status, Instagram and Facebook to start bringing in shoppers.',
            ]];
        }

        foreach ($products as $product) {
            if ($product['stock'] === 0 && $product['views'] >= 3) {
                $insights[] = [
                    'type' => 'warning',
                    'title' => "Restock {$product['product_name']}",
                    'message' => "{$product['unique_viewers']} shoppers looked at {$product['product_name']} but it's out of stock. Restocking it could turn that interest into sales.",
                ];
            }
        }

        $viewChange = $this->percentChange($totals['store_views'], $previous['store_views']);
        if ($viewChange !== null && $viewChange <= -20) {
            $insights[] = [
                'type' => 'warning',
                'title' => 'Fewer visits than before',
                'message' => 'Store visits are down '.abs($viewChange).'% compared with the previous period. Sharing your link again or posting new products can bring shoppers back.',
            ];
        }

        if ($totals['checkouts_started'] >= 3 && $totals['orders'] < $totals['checkouts_started'] * 0.5) {
            $insights[] = [
                'type' => 'warning',
                'title' => 'Shoppers are leaving at checkout',
                'message' => "{$totals['checkouts_started']} checkouts were started but only {$totals['orders']} became paid orders. Clear delivery fees and timelines in your product descriptions help shoppers finish paying.",
            ];
        }

        foreach ($products as $product) {
            if ($product['views'] >= 10 && $product['cart_rate'] < 5 && $product['stock'] > 0) {
                $insights[] = [
                    'type' => 'tip',
                    'title' => "{$product['product_name']} gets views but few carts",
                    'message' => "{$product['views']} views but only {$product['add_to_carts']} added to cart. Better photos, a clearer description or a price check could help.",
                ];
                break;
            }
        }

        $topSeller = collect($products)->sortByDesc('add_to_carts')->first();
        if ($topSeller && $topSeller['add_to_carts'] >= 2) {
            $insights[] = [
                'type' => 'positive',
                'title' => "{$topSeller['product_name']} is your crowd favourite",
                'message' => "It was added to cart {$topSeller['add_to_carts']} times. Feature it in your posts and keep it well stocked.",
            ];
        }

        if ($viewChange !== null && $viewChange >= 20) {
            $insights[] = [
                'type' => 'positive',
                'title' => 'Your store is growing',
                'message' => "Store visits are up {$viewChange}% compared with the previous period. Keep doing what you're doing.",
            ];
        }

        $topSource = $sources[0] ?? null;
        if ($topSource && $topSource['visitors'] >= 3 && $topSource['source'] !== 'other') {
            $insights[] = [
                'type' => 'tip',
                'title' => "Most shoppers come from {$topSource['label']}",
                'message' => "{$topSource['visitors']} visitors found you through {$topSource['label']}. Keep sharing there, and try a second channel to reach new buyers.",
            ];
        }

        if ($busiestDay && $totals['store_views'] >= 10) {
            $insights[] = [
                'type' => 'tip',
                'title' => "{$busiestDay}s are your busiest day",
                'message' => "Your store gets the most visits on {$busiestDay}s. Post new products or promotions just before then.",
            ];
        }

        $unseen = collect($products)->where('views', 0)->pluck('product_name');
        if ($totals['store_views'] >= 20 && $unseen->isNotEmpty()) {
            $insights[] = [
                'type' => 'tip',
                'title' => 'Some products are being overlooked',
                'message' => 'No one opened '.$unseen->take(3)->implode(', ').($unseen->count() > 3 ? ' and others' : '').' in this period. A better cover photo or sharing them directly can help.',
            ];
        }

        return array_slice($insights, 0, 6);
    }
}
