<?php

namespace Database\Seeders;

use App\Models\Ledger;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\StoreEvent;
use App\Models\StoreReview;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Local-only demo data for exercising the frontend against a local API.
 *
 *   php artisan db:seed --class=LocalDemoSeeder
 *
 * Vendor login: demo-vendor@makola.test / demo-pass-2026
 * Customer delivery link: /confirm-order/DEMOTOKN
 */
class LocalDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('LocalDemoSeeder must not run in production.');
            return;
        }

        $vendor = User::updateOrCreate(['email' => 'demo-vendor@makola.test'], [
            'first_name' => 'Ama',
            'last_name' => 'Mensah',
            'business_name' => 'Ama Crafts',
            'link' => 'ama-crafts',
            'phone_number' => '0240000001',
            'is_verified' => true,
            'password' => Hash::make('demo-pass-2026'),
        ]);

        $products = collect([
            ['Kente Scarf', 'Handwoven kente scarf.', 'Others', 120, 8],
            ['Shea Butter Jar', 'Raw unrefined shea butter, 500g.', 'Others', 45, 20],
            ['Beaded Bracelet', 'Krobo glass bead bracelet.', 'Jewelries&Accessories', 30, 0],
        ])->map(fn (array $p, int $i) => Product::updateOrCreate(
            ['vendor_id' => $vendor->id, 'product_name' => $p[0]],
            [
                'description' => $p[1],
                'category' => $p[2],
                'price' => $p[3],
                'quantity' => $p[4],
                'status' => $p[4] > 0 ? 'AVAILABLE' : 'OUT_OF_STOCK',
                'img' => 'https://picsum.photos/seed/makola-'.$i.'/600/600',
            ]
        ));

        // Extra photos so the product modal's gallery has thumbnails to show.
        foreach (['b', 'c'] as $suffix) {
            $products[0]->product_image()->firstOrCreate([
                'secondary_url' => "https://picsum.photos/seed/makola-0{$suffix}/600/600",
            ]);
        }

        // Extra catalogue variety (categories, low stock) for the Products page filters.
        collect([
            ['Sobolo Drink 1L', 'Chilled hibiscus drink.', 'Food&Drinks', 15, 3],
            ['Groundnut Paste', 'Smooth groundnut paste, 400g.', 'Food&Drinks', 25, 30],
            ['Bluetooth Speaker', 'Portable speaker with 10h battery.', 'Electronics', 280, 2],
            ['Phone Charger', 'Fast USB-C charger.', 'Electronics', 60, 0],
            ['Rattan Stool', 'Handmade rattan stool.', 'Housing&Furniture', 150, 6],
            ['Exercise Book Pack', 'Pack of 10 ruled exercise books.', 'Books&Stationery', 40, 4],
            ['Skipping Rope', 'Adjustable speed rope.', 'Fitness&Sports', 35, 12],
        ])->each(fn (array $p, int $i) => Product::updateOrCreate(
            ['vendor_id' => $vendor->id, 'product_name' => $p[0]],
            [
                'description' => $p[1],
                'category' => $p[2],
                'price' => $p[3],
                'quantity' => $p[4],
                'status' => $p[4] > 0 ? 'AVAILABLE' : 'OUT_OF_STOCK',
                'img' => 'https://picsum.photos/seed/makola-extra-'.$i.'/600/600',
            ]
        ));

        // A paid order awaiting the vendor, and a confirmed one the customer can mark delivered.
        $this->paidOrder($vendor, $products[0], 1, 'PENDING', 'DEMOPEND', 'Kofi Boateng');
        $this->paidOrder($vendor, $products[1], 2, 'CONFIRMED', 'DEMOTOKN', 'Efua Asante');

        $this->orderHistory($vendor);

        Ledger::updateOrCreate(['vendor_id' => $vendor->id], [
            'available_balance' => 150,
            'payout_amount' => 0,
            'status' => 'live',
        ]);

        $this->storeTraffic($vendor, $products->all());
    }

    /**
     * 30 days of synthetic storefront activity so the Insights page has something to show.
     * Seeded RNG keeps it identical between runs.
     */
    private function storeTraffic(User $vendor, array $products): void
    {
        StoreEvent::where('vendor_id', $vendor->id)->where('visitor_id', 'like', 'demo-%')->delete();
        mt_srand(2026);
        $sources = ['whatsapp', 'whatsapp', 'whatsapp', 'instagram', 'instagram', 'direct', 'facebook', 'tiktok'];
        $rows = [];

        for ($daysAgo = 29; $daysAgo >= 0; $daysAgo--) {
            $day = now()->subDays($daysAgo)->startOfDay();
            // Saturdays are busier, and traffic grows over the month.
            $visitors = mt_rand(2, 6) + intdiv(30 - $daysAgo, 6) + ($day->isSaturday() ? 6 : 0);

            for ($v = 0; $v < $visitors; $v++) {
                $visitor = "demo-{$daysAgo}-{$v}";
                $at = $day->copy()->addMinutes(mt_rand(8 * 60, 21 * 60));
                $source = $sources[mt_rand(0, count($sources) - 1)];
                $rows[] = $this->eventRow($vendor, null, 'store_view', $visitor, $source, $at);

                // Most visitors open the scarf; many also look at the out-of-stock bracelet.
                foreach ([[0, 70, 35], [1, 40, 25], [2, 45, 0]] as [$index, $viewChance, $cartChance]) {
                    if (mt_rand(1, 100) <= $viewChance) {
                        $rows[] = $this->eventRow($vendor, $products[$index]->id, 'product_view', $visitor, $source, $at->addMinute());
                        if (mt_rand(1, 100) <= $cartChance) {
                            $rows[] = $this->eventRow($vendor, $products[$index]->id, 'add_to_cart', $visitor, $source, $at->addMinutes(2));
                            if (mt_rand(1, 100) <= 45) {
                                $rows[] = $this->eventRow($vendor, null, 'checkout_started', $visitor, $source, $at->addMinutes(4));
                            }
                        }
                    }
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            StoreEvent::insert($chunk);
        }
    }

    private function eventRow(User $vendor, ?int $productId, string $type, string $visitor, string $source, $at): array
    {
        return [
            'vendor_id' => $vendor->id,
            'product_id' => $productId,
            'event_type' => $type,
            'visitor_id' => $visitor,
            'source' => $source,
            'created_at' => $at,
        ];
    }

    /**
     * Two months of paid orders in every status, some with several items, for the Orders page.
     */
    private function orderHistory(User $vendor): void
    {
        $catalogue = Product::where('vendor_id', $vendor->id)->get()->values();
        $customers = ['Akosua Owusu', 'Yaw Darko', 'Abena Ofori', 'Kwame Asare', 'Adwoa Mensah', 'Kojo Antwi', 'Esi Quaye', 'Kofi Annan Jr', 'Ama Serwaa', 'Nana Yeboah'];
        $places = ['Osu, Accra', 'Adum, Kumasi', 'Spintex, Accra', 'Madina, Accra', 'Tema Comm. 25', 'Kasoa', 'Takoradi Market Circle'];
        $statuses = ['PENDING', 'PENDING', 'CONFIRMED', 'CONFIRMED', 'DELIVERED', 'DELIVERED', 'DELIVERED', 'CANCELLED'];
        $reviews = [
            [5, 'Beautiful quality and it arrived the next day. Will buy again!'],
            [4, 'Good product, delivery took a little longer than expected.'],
            [5, null],
            [3, 'Item was fine but the seller was slow to reply on WhatsApp.'],
        ];
        mt_srand(77);

        for ($i = 1; $i <= 16; $i++) {
            $token = sprintf('DEMOH%03d', $i);
            $createdAt = now()->subDays(mt_rand(0, 60))->setTime(mt_rand(8, 20), mt_rand(0, 59));
            $lines = collect(range(1, mt_rand(1, 3)))
                ->map(fn () => [$catalogue[mt_rand(0, $catalogue->count() - 1)], mt_rand(1, 3)])
                ->unique(fn ($line) => $line[0]->id);
            $subtotal = round($lines->sum(fn ($line) => (float) $line[0]->price * $line[1]), 2);
            $commission = min(round($subtotal * 0.02, 2), 5.00);

            $order = Order::updateOrCreate(['order_confirmation_token' => $token], [
                'vendor_id' => $vendor->id,
                'customer_name' => $customers[$i % count($customers)],
                'phone_number' => '02'.mt_rand(40000000, 59999999),
                'delivery_to' => $places[$i % count($places)],
                'additional_notes' => 'Demo order',
                'payment_method' => 'MOMO',
                'status' => $statuses[$i % count($statuses)],
                'subtotal_amount' => $subtotal,
                'commission_amount' => $commission,
                'total_amount' => $subtotal + $commission,
            ]);
            $order->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();

            OrderItem::where('order_id', $order->id)->delete();
            foreach ($lines as [$product, $qty]) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'unit_price' => $product->price,
                    'quantity' => $qty,
                    'subtotal' => round((float) $product->price * $qty, 2),
                ]);
            }

            Payment::updateOrCreate(['reference' => 'BS-DEMO-'.$token], [
                'order_id' => $order->id,
                'vendor_id' => $vendor->id,
                'amount' => $subtotal + $commission,
                'payment_status' => 'PAID',
            ]);

            // Most delivered orders leave a rating; one is left unrated to test the rating form.
            if ($order->status === 'DELIVERED' && $i % 5 !== 0) {
                $review = $reviews[$i % count($reviews)];
                StoreReview::updateOrCreate(['order_id' => $order->id], [
                    'vendor_id' => $vendor->id,
                    'rating' => $review[0],
                    'comment' => $review[1],
                    'reviewer_name' => StoreReview::displayName($order->customer_name),
                ]);
            }
        }
    }

    private function paidOrder(User $vendor, Product $product, int $qty, string $status, string $token, string $customer): void
    {
        $subtotal = round((float) $product->price * $qty, 2);
        $commission = min(round($subtotal * 0.02, 2), 5.00);

        $order = Order::updateOrCreate(['order_confirmation_token' => $token], [
            'vendor_id' => $vendor->id,
            'customer_name' => $customer,
            'phone_number' => '0240000099',
            'delivery_to' => 'East Legon, Accra',
            'additional_notes' => 'Call on arrival',
            'payment_method' => 'MOMO',
            'status' => $status,
            'subtotal_amount' => $subtotal,
            'commission_amount' => $commission,
            'total_amount' => $subtotal + $commission,
        ]);

        OrderItem::updateOrCreate(['order_id' => $order->id, 'product_id' => $product->id], [
            'unit_price' => $product->price,
            'quantity' => $qty,
            'subtotal' => $subtotal,
        ]);

        Payment::updateOrCreate(['reference' => 'BS-DEMO-'.$token], [
            'order_id' => $order->id,
            'vendor_id' => $vendor->id,
            'amount' => $subtotal + $commission,
            'payment_status' => 'PAID',
        ]);
    }
}
