<?php

namespace App\Http\Controllers;

use App\Models\AdminAccount;
use App\Models\AdminActivityLog;
use App\Models\CodDebtTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\PlatformVisit;
use App\Models\PlatformEvent;
use App\Models\StoreReport;
use App\Models\StoreEvent;
use App\Models\User;
use App\Services\MoolreService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AdminDashboardController extends Controller
{
    public function storePerformance(Request $request)
    {
        $validated = $request->validate(['days' => ['sometimes', 'integer', 'in:7,30,90']]);
        $days = (int) ($validated['days'] ?? 30);
        $from = now()->subDays($days - 1)->startOfDay();

        $clicks = StoreEvent::query()
            ->select('vendor_id')
            ->selectRaw("SUM(CASE WHEN event_type = 'store_view' THEN 1 ELSE 0 END) AS link_clicks")
            ->selectRaw("COUNT(DISTINCT CASE WHEN event_type = 'store_view' THEN visitor_id END) AS unique_visitors")
            ->where('created_at', '>=', $from)
            ->groupBy('vendor_id');

        $sales = Order::query()
            ->select('vendor_id')
            ->selectRaw('COUNT(*) AS sales_count')
            ->selectRaw('COALESCE(SUM(subtotal_amount), 0) AS sales_revenue')
            ->where('created_at', '>=', $from)
            ->where('status', '!=', 'CANCELLED')
            ->where(fn ($orders) => $orders
                ->where(fn ($momo) => $momo->where('payment_method', 'MOMO')
                    ->whereHas('payments', fn ($payments) => $payments->where('payment_status', 'PAID')))
                ->orWhere(fn ($cod) => $cod->where('payment_method', 'CASH')->whereNotNull('cod_completed_at')))
            ->groupBy('vendor_id');

        $stores = User::query()
            ->where('users.role', 'SELLER')
            ->whereNotNull('users.link')
            ->leftJoinSub($clicks, 'store_clicks', fn ($join) => $join->on('store_clicks.vendor_id', '=', 'users.id'))
            ->leftJoinSub($sales, 'store_sales', fn ($join) => $join->on('store_sales.vendor_id', '=', 'users.id'))
            ->select([
                'users.id', 'users.first_name', 'users.business_name', 'users.link', 'users.store_type',
                'users.profile_picture', 'users.banner', 'users.suspended_at',
            ])
            ->selectRaw('COALESCE(store_clicks.link_clicks, 0) AS link_clicks')
            ->selectRaw('COALESCE(store_clicks.unique_visitors, 0) AS unique_visitors')
            ->selectRaw('COALESCE(store_sales.sales_count, 0) AS sales_count')
            ->selectRaw('COALESCE(store_sales.sales_revenue, 0) AS sales_revenue')
            ->orderByDesc('sales_count')->orderByDesc('sales_revenue')->orderByDesc('link_clicks')
            ->limit(200)
            ->get()
            ->map(fn (User $store) => [
                'id' => $store->id,
                'name' => $store->business_name ?: trim($store->first_name),
                'slug' => $store->link,
                'store_type' => $store->store_type,
                'profile_picture' => $store->profile_picture,
                'banner' => $store->banner,
                'suspended' => $store->suspended_at !== null,
                'link_clicks' => (int) $store->link_clicks,
                'unique_visitors' => (int) $store->unique_visitors,
                'sales_count' => (int) $store->sales_count,
                'sales_revenue' => round((float) $store->sales_revenue, 2),
                'store_url' => rtrim((string) config('app.frontend_url'), '/').'/store/'.rawurlencode($store->link),
            ])->values();

        return response()->json([
            'period_days' => $days,
            'totals' => [
                'stores' => $stores->count(),
                'link_clicks' => $stores->sum('link_clicks'),
                'sales_count' => $stores->sum('sales_count'),
                'sales_revenue' => round((float) $stores->sum('sales_revenue'), 2),
            ],
            'stores' => $stores,
        ]);
    }

    public function broadcastSms(Request $request)
    {
        $actor = $request->attributes->get('adminAccount');
        if (! in_array($actor->role, ['OWNER', 'ADMIN'], true)) {
            return response()->json(['message' => 'Only owners and admins can send SMS broadcasts.'], 403);
        }

        if (is_string($request->input('phone_numbers'))) {
            $request->merge([
                'phone_numbers' => preg_split('/[,;\s]+/', trim($request->input('phone_numbers')), -1, PREG_SPLIT_NO_EMPTY),
            ]);
        }

        $validated = $request->validate([
            'phone_numbers' => ['required', 'array', 'min:1', 'max:500'],
            'phone_numbers.*' => ['required', 'string', 'max:32'],
            'message' => ['required', 'string', 'max:1000'],
        ]);
        if (trim($validated['message']) === '') {
            return response()->json(['message' => 'Enter a message to send.'], 422);
        }

        $phones = collect($validated['phone_numbers'])->map(function (string $phone) {
            return preg_replace('/\\D+/', '', $phone) ?? '';
        })->unique()->values();
        $invalid = $phones->filter(fn (string $phone) => ! preg_match('/^0[0-9]{9}$/', $phone));
        if ($invalid->isNotEmpty()) {
            return response()->json(['message' => 'Use Ghana numbers in 0XXXXXXXXX format.', 'invalid_count' => $invalid->count()], 422);
        }

        $sent = 0;
        $failed = 0;
        $providerHttpStatus = null;
        $providerResponse = null;
        try {
            $result = MoolreService::sendMessages($phones->map(fn (string $phone) => [
                'recipient' => $phone,
                'message' => trim($validated['message']),
            ])->all());
            $providerHttpStatus = $result->status();
            $providerResponse = $result->json() ?? $result->body();
            $sent = $result->successful() ? $phones->count() : 0;
            $failed = $phones->count() - $sent;
        } catch (ConnectionException $exception) {
            $failed = $phones->count();
            $providerResponse = ['error' => $exception->getMessage()];
            Log::warning('Admin SMS broadcast request failed.', ['admin_account_id' => $actor->id, 'exception' => $exception->getMessage()]);
        }
        if ($failed > 0) {
            Log::warning('Admin SMS broadcast had failed recipients.', ['admin_account_id' => $actor->id, 'failed_count' => $failed]);
        }

        AdminActivityLog::create([
            'admin_account_id' => $actor->id,
            'action' => 'sms_broadcast_sent',
            'subject_type' => 'sms_broadcast',
            'details' => ['recipients' => $phones->count(), 'sent' => $sent, 'failed' => $failed],
        ]);

        \Illuminate\Support\Facades\DB::table('admin_message_logs')->insert([
            'admin_account_id' => $actor->id,
            'message_type' => 'sms',
            'message' => trim($validated['message']),
            'recipient_count' => $phones->count(),
            'sent_count' => $sent,
            'failed_count' => $failed,
            'created_at' => now(),
        ]);

        return response()->json([
            'message' => 'SMS broadcast completed.',
            'recipient_count' => $phones->count(),
            'sent_count' => $sent,
            'failed_count' => $failed,
            'provider_http_status' => $providerHttpStatus,
            'provider_response' => $providerResponse,
        ]);
    }

    public function overview(Request $request)
    {
        $validated = $request->validate(['days' => ['sometimes', 'integer', 'in:7,30,90']]);
        $days = (int) ($validated['days'] ?? 30);
        $from = now()->subDays($days - 1)->startOfDay();

        $onlineFees = Order::where('payment_method', 'MOMO')
            ->where('created_at', '>=', $from)
            ->whereHas('payments', fn ($query) => $query
                ->where('payment_purpose', 'ORDER_TOTAL')
                ->where('payment_status', 'PAID'))
            ->sum('commission_amount');
        $codFees = CodDebtTransaction::where('transaction_type', 'COD_COMMISSION')
            ->where('created_at', '>=', $from)
            ->sum('amount');
        $payoutFees = Payout::where('payout_status', 'RELEASED')
            ->where('updated_at', '>=', $from)
            ->sum('service_fee');
        $allTimeOnlineFees = Order::where('payment_method', 'MOMO')
            ->whereHas('payments', fn ($query) => $query
                ->where('payment_purpose', 'ORDER_TOTAL')
                ->where('payment_status', 'PAID'))
            ->sum('commission_amount');
        $allTimeCodFees = CodDebtTransaction::where('transaction_type', 'COD_COMMISSION')->sum('amount');
        $allTimePayoutFees = Payout::where('payout_status', 'RELEASED')->sum('service_fee');
        $codDebtPayments = Payment::where('payment_purpose', 'COD_DEBT_PAYMENT')
            ->where('payment_status', 'PAID')
            ->where('updated_at', '>=', $from)
            ->sum('amount');

        $dailyVisitors = PlatformVisit::where('created_at', '>=', $from)
            ->selectRaw('DATE(created_at) as day, COUNT(DISTINCT visitor_id) as visitors')
            ->groupByRaw('DATE(created_at)')
            ->orderByRaw('DATE(created_at)')
            ->get()
            ->map(fn ($row) => ['date' => $row->day, 'visitors' => (int) $row->visitors]);

        return response()->json([
            'period_days' => $days,
            'visitors' => [
                'unique' => (int) PlatformVisit::where('created_at', '>=', $from)->distinct('visitor_id')->count('visitor_id'),
                'all_time_unique' => (int) PlatformVisit::distinct('visitor_id')->count('visitor_id'),
                'events' => (int) PlatformVisit::where('created_at', '>=', $from)->count(),
                'daily' => $dailyVisitors,
            ],
            'orders' => [
                'total' => (int) Order::where('created_at', '>=', $from)->count(),
                'all_time_total' => (int) Order::count(),
                'paid' => (int) Order::where('payment_method', 'MOMO')->where('created_at', '>=', $from)->whereHas('payments', fn ($query) => $query
                    ->where('payment_purpose', 'ORDER_TOTAL')
                    ->where('payment_status', 'PAID'))->count(),
                'cod_completed' => (int) Order::where('created_at', '>=', $from)->whereNotNull('cod_completed_at')->count(),
            ],
            'fees' => [
                'online_buyer_fees_collected' => round((float) $onlineFees, 2),
                'payment_on_delivery_commissions_accrued' => round((float) $codFees, 2),
                'payout_fees_collected' => round((float) $payoutFees, 2),
                'cod_debt_payments_collected' => round((float) $codDebtPayments, 2),
                'commission_revenue' => round((float) $onlineFees + (float) $codFees + (float) $payoutFees, 2),
                'all_time_commission_revenue' => round((float) $allTimeOnlineFees + (float) $allTimeCodFees + (float) $allTimePayoutFees, 2),
            ],
            'accounts' => [
                'total' => (int) User::count(),
                'sellers' => (int) User::where('role', 'SELLER')->count(),
                'buyers' => (int) User::where('role', 'BUYER')->count(),
                'suspended' => (int) User::whereNotNull('suspended_at')->count(),
                'verified_sellers' => (int) User::where('role', 'SELLER')->where('id_verified', true)->count(),
            ],
            'reports' => [
                'open' => (int) StoreReport::where('status', 'open')->count(),
                'in_review' => (int) StoreReport::where('status', 'in_review')->count(),
                'resolved' => (int) StoreReport::whereIn('status', ['resolved', 'closed'])->count(),
            ],
            'recent_activity' => AdminActivityLog::with('adminAccount.user:id,first_name,last_name,email')
                ->latest('created_at')
                ->limit(12)
                ->get()
                ->map(fn ($log) => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'subject_type' => $log->subject_type,
                    'subject_id' => $log->subject_id,
                    'details' => $log->details,
                    'created_at' => $log->created_at,
                    'admin' => $log->adminAccount ? [
                        'name' => trim($log->adminAccount->user->first_name.' '.$log->adminAccount->user->last_name),
                        'email' => $log->adminAccount->user->email,
                        'role' => $log->adminAccount->role,
                    ] : null,
                ]),
        ]);
    }

    public function trackPlatformEvent(Request $request)
    {
        $validated = $request->validate([
            'event' => ['required', 'string', \Illuminate\Validation\Rule::in([
                'landing_page_viewed', 'store_viewed', 'product_viewed', 'product_added_to_cart', 'store_shared',
                'seller_registration_started', 'seller_registered', 'reseller_registration_started', 'reseller_registered',
                'checkout_started', 'order_created', 'payment_successful', 'user_logged_in', 'returning_customer', 'repeat_order_created',
            ])],
            'visitor_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);
        PlatformEvent::create([
            'event_type' => $validated['event'],
            'visitor_id' => $validated['visitor_id'],
            'user_id' => $request->user()?->id,
        ]);
        return response()->noContent();
    }

    public function eventTracking(Request $request)
    {
        $validated = $request->validate(['days' => ['sometimes', 'integer', 'in:7,30,90']]);
        $days = (int) ($validated['days'] ?? 30);
        $types = ['landing_page_viewed', 'store_viewed', 'product_viewed', 'product_added_to_cart', 'store_shared', 'seller_registration_started', 'seller_registered', 'reseller_registration_started', 'reseller_registered', 'checkout_started', 'order_created', 'payment_successful', 'user_logged_in', 'returning_customer', 'repeat_order_created'];
        $counts = PlatformEvent::query()->where('created_at', '>=', now()->subDays($days))->selectRaw('event_type, COUNT(*) as total')->groupBy('event_type')->pluck('total', 'event_type');
        return response()->json(['period_days' => $days, 'events' => collect($types)->map(fn ($type) => ['event' => $type, 'count' => (int) ($counts[$type] ?? 0)])]);
    }

    public function messages()
    {
        $template = \Illuminate\Support\Facades\DB::table('admin_message_templates')->first();
        return response()->json(['template' => $template?->message ?? '', 'history' => \Illuminate\Support\Facades\DB::table('admin_message_logs')->orderByDesc('created_at')->limit(100)->get()]);
    }

    public function saveMessageTemplate(Request $request)
    {
        if (! in_array($request->attributes->get('adminAccount')->role, ['OWNER', 'ADMIN'], true)) {
            return response()->json(['message' => 'Only owners and admins can edit the message template.'], 403);
        }
        $validated = $request->validate(['message' => ['required', 'string', 'max:1000']]);
        $template = \Illuminate\Support\Facades\DB::table('admin_message_templates')->first();
        if ($template) {
            \Illuminate\Support\Facades\DB::table('admin_message_templates')->where('id', $template->id)->update(['message' => trim($validated['message']), 'updated_at' => now()]);
        } else {
            \Illuminate\Support\Facades\DB::table('admin_message_templates')->insert(['name' => 'Default SMS', 'message' => trim($validated['message']), 'created_at' => now(), 'updated_at' => now()]);
        }
        return response()->json(['message' => 'Template saved.']);
    }

    public function users(Request $request)
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'role' => ['sometimes', 'in:BUYER,SELLER'],
            'status' => ['sometimes', 'in:active,suspended'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $actor = $request->attributes->get('adminAccount');
        if (! \in_array($actor->role, ['OWNER', 'ADMIN'], true)) {
            return response()->json(['message' => 'You do not have permission to view account management.'], 403);
        }

        $users = $this->usersQuery($validated);

        return response()->json($users->paginate(25));
    }

    public function exportUsers(Request $request)
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'role' => ['sometimes', 'in:BUYER,SELLER'],
            'status' => ['sometimes', 'in:active,suspended'],
        ]);
        $actor = $request->attributes->get('adminAccount');
        if (! \in_array($actor->role, ['OWNER', 'ADMIN'], true)) {
            return response()->json(['message' => 'You do not have permission to export accounts.'], 403);
        }

        $users = $this->usersQuery($validated);
        $filename = 'bluespace-users-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($users) {
            $output = fopen('php://output', 'w');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['ID', 'First name', 'Last name', 'Email', 'Business name', 'Phone number', 'Role', 'Store URL']);

            $users->chunk(500, function ($batch) use ($output) {
                foreach ($batch as $user) {
                    $storeUrl = $user->role === 'SELLER' && $user->link
                        ? rtrim((string) config('app.frontend_url'), '/').'/store/'.rawurlencode($user->link)
                        : '';

                    fputcsv($output, array_map(
                        fn ($value) => $this->spreadsheetSafeValue((string) ($value ?? '')),
                        [
                            $user->id,
                            $user->first_name,
                            $user->last_name,
                            $user->email,
                            $user->business_name,
                            $user->phone_number,
                            $user->role,
                            $storeUrl,
                        ],
                    ));
                }
            });

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function usersQuery(array $filters): Builder
    {
        $users = User::query()
            ->select(['id', 'first_name', 'last_name', 'business_name', 'email', 'phone_number', 'role', 'link', 'id_verified', 'suspended_at', 'created_at'])
            ->with(['adminAccount:id,user_id'])
            ->withCount('orders')
            ->orderByDesc('created_at');
        if (! empty($filters['search'])) {
            $search = '%'.$filters['search'].'%';
            $users->where(fn ($query) => $query
                ->where('first_name', 'like', $search)
                ->orWhere('last_name', 'like', $search)
                ->orWhere('email', 'like', $search)
                ->orWhere('business_name', 'like', $search)
                ->orWhere('phone_number', 'like', $search));
        }
        if (! empty($filters['role'])) {
            $users->where('role', $filters['role']);
        }
        if (($filters['status'] ?? null) === 'suspended') {
            $users->whereNotNull('suspended_at');
        } elseif (($filters['status'] ?? null) === 'active') {
            $users->whereNull('suspended_at');
        }

        return $users;
    }

    private function spreadsheetSafeValue(string $value): string
    {
        return preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1 ? "'".$value : $value;
    }

    public function setSuspension(Request $request, User $user)
    {
        $actor = $request->attributes->get('adminAccount');
        if (! \in_array($actor->role, ['OWNER', 'ADMIN'], true)) {
            return response()->json(['message' => 'You do not have permission to change account status.'], 403);
        }

        $validated = $request->validate([
            'suspended' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($user->id === $request->user()->id || $user->adminAccount()->exists()) {
            return response()->json(['message' => 'Administrator accounts cannot be suspended here.'], 422);
        }
        if ($validated['suspended'] && trim((string) ($validated['reason'] ?? '')) === '') {
            return response()->json(['message' => 'Provide a reason when suspending an account.'], 422);
        }

        $user->forceFill([
            'suspended_at' => $validated['suspended'] ? now() : null,
            'suspension_reason' => $validated['suspended'] ? trim($validated['reason']) : null,
        ])->save();
        if ($validated['suspended']) {
            $user->tokens()->delete();
        }
        $this->audit($actor, $validated['suspended'] ? 'account_suspended' : 'account_reinstated', 'user', $user->id, [
            'reason' => $validated['suspended'] ? trim($validated['reason']) : null,
        ]);

        return response()->json(['message' => $validated['suspended'] ? 'Account suspended.' : 'Account reinstated.']);
    }

    public function setVerification(Request $request, User $user)
    {
        $actor = $request->attributes->get('adminAccount');
        if (! \in_array($actor->role, ['OWNER', 'ADMIN'], true)) {
            return response()->json(['message' => 'You do not have permission to verify accounts.'], 403);
        }
        $validated = $request->validate(['verified' => ['required', 'boolean']]);
        if ($user->role !== 'SELLER') {
            return response()->json(['message' => 'Only seller identity verification can be changed here.'], 422);
        }

        $user->forceFill(['id_verified' => $validated['verified']])->save();
        $this->audit($actor, $validated['verified'] ? 'seller_verified' : 'seller_verification_revoked', 'user', $user->id);

        return response()->json(['message' => $validated['verified'] ? 'Seller marked verified.' : 'Seller verification removed.']);
    }

    public function orders(Request $request)
    {
        if (! \in_array($request->attributes->get('adminAccount')->role, ['OWNER', 'ADMIN', 'SUPPORT'], true)) {
            return response()->json(['message' => 'You do not have permission to view orders.'], 403);
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', 'string', 'max:32'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $orders = Order::with([
            'buyer:id,first_name,last_name,email,phone_number',
            'vendor:id,business_name,email,phone_number',
            'Items.product:id,product_name',
            'payments:id,order_id,amount,payment_method,payment_purpose,payment_status,reference,created_at',
        ])->orderByDesc('created_at');
        if (! empty($validated['status'])) {
            $orders->where('status', $validated['status']);
        }
        if (! empty($validated['search'])) {
            $search = '%'.$validated['search'].'%';
            $orders->where(fn ($query) => $query
                ->where('customer_name', 'like', $search)
                ->orWhere('phone_number', 'like', $search)
                ->orWhere('id', 'like', $search)
                ->orWhereHas('buyer', fn ($buyer) => $buyer->where('email', 'like', $search))
                ->orWhereHas('vendor', fn ($seller) => $seller->where('business_name', 'like', $search)));
        }

        return response()->json($orders->paginate(25)->through(fn ($order) => [
            'id' => $order->id,
            'status' => $order->status,
            'customer_name' => $order->customer_name,
            'phone_number' => $order->phone_number,
            'delivery_to' => $order->delivery_to,
            'additional_notes' => $order->additional_notes,
            'subtotal_amount' => $order->subtotal_amount,
            'commission_amount' => $order->commission_amount,
            'total_amount' => $order->total_amount,
            'payment_method' => $order->payment_method,
            'created_at' => $order->created_at,
            'buyer' => $order->buyer ? [
                'id' => $order->buyer->id,
                'first_name' => $order->buyer->first_name,
                'last_name' => $order->buyer->last_name,
                'email' => $order->buyer->email,
                'phone_number' => $order->buyer->phone_number,
            ] : null,
            'vendor' => $order->vendor ? [
                'id' => $order->vendor->id,
                'business_name' => $order->vendor->business_name,
                'email' => $order->vendor->email,
                'phone_number' => $order->vendor->phone_number,
            ] : null,
            'items' => $order->Items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'subtotal' => $item->subtotal,
                'product' => $item->product ? [
                    'product_name' => $item->product->product_name,
                ] : null,
            ]),
            'payments' => $order->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'amount' => $payment->amount,
                'payment_method' => $payment->payment_method,
                'payment_purpose' => $payment->payment_purpose,
                'payment_status' => $payment->payment_status,
                'reference' => $payment->reference,
                'created_at' => $payment->created_at,
            ]),
        ]));
    }

    public function transactions(Request $request)
    {
        if (! \in_array($request->attributes->get('adminAccount')->role, ['OWNER', 'ADMIN'], true)) {
            return response()->json(['message' => 'You do not have permission to view transactions.'], 403);
        }

        $validated = $request->validate([
            'type' => ['sometimes', 'in:payments,payouts'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $type = $validated['type'] ?? 'payments';

        if ($type === 'payouts') {
            $query = Payout::with('user:id,business_name,email')
                ->select(['id', 'vendor_id', 'payout_amount', 'service_fee', 'transfer_amount', 'account_number', 'channel', 'payout_status', 'reference', 'created_at'])
                ->orderByDesc('created_at');

            return response()->json($query->paginate(25)->through(fn (Payout $payout) => [
                'id' => $payout->id,
                'type' => 'payout',
                'seller' => $payout->user ? $payout->user->business_name : null,
                'email' => $payout->user?->email,
                'amount' => $payout->payout_amount,
                'service_fee' => $payout->service_fee,
                'transfer_amount' => $payout->transfer_amount,
                'account_suffix' => substr((string) $payout->account_number, -4),
                'channel' => $payout->channel,
                'status' => $payout->payout_status,
                'reference' => $payout->reference,
                'created_at' => $payout->created_at,
            ]));
        }

        $query = Payment::with([
            'order:id,customer_name',
            'user:id,business_name,email',
        ])->select([
            'id', 'order_id', 'vendor_id', 'amount', 'payment_method',
            'payment_purpose', 'payment_status', 'reference', 'created_at',
        ])->orderByDesc('created_at');

        return response()->json($query->paginate(25)->through(fn (Payment $payment) => [
            'id' => $payment->id,
            'type' => 'payment',
            'seller' => $payment->user?->business_name,
            'email' => $payment->user?->email,
            'order' => $payment->order?->customer_name,
            'amount' => $payment->amount,
            'method' => $payment->payment_method,
            'purpose' => $payment->payment_purpose,
            'status' => $payment->payment_status,
            'reference' => $payment->reference,
            'created_at' => $payment->created_at,
        ]));
    }

    public function reports(Request $request)
    {
        if (! \in_array($request->attributes->get('adminAccount')->role, ['OWNER', 'ADMIN', 'SUPPORT'], true)) {
            return response()->json(['message' => 'You do not have permission to view reports.'], 403);
        }

        $validated = $request->validate([
            'status' => ['sometimes', 'in:open,in_review,resolved,closed'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $reports = StoreReport::with([
            'vendor:id,business_name,email,phone_number',
            'product:id,product_name',
        ])->orderByDesc('created_at');
        if (! empty($validated['status'])) {
            $reports->where('status', $validated['status']);
        }

        return response()->json($reports->paginate(25)->through(fn (StoreReport $report) => [
            'id' => $report->id,
            'reference' => $report->reference(),
            'type' => $report->type,
            'reason' => $report->reason,
            'message' => $report->message,
            'contact' => $report->contact,
            'status' => $report->status,
            'created_at' => $report->created_at,
            'vendor' => $report->vendor ? [
                'id' => $report->vendor->id,
                'business_name' => $report->vendor->business_name,
                'email' => $report->vendor->email,
                'phone_number' => $report->vendor->phone_number,
            ] : null,
            'product' => $report->product?->product_name,
        ]));
    }

    public function updateReport(Request $request, StoreReport $report)
    {
        $actor = $request->attributes->get('adminAccount');
        if (! \in_array($actor->role, ['OWNER', 'ADMIN', 'SUPPORT'], true)) {
            return response()->json(['message' => 'You do not have permission to update reports.'], 403);
        }
        $validated = $request->validate(['status' => ['required', 'in:open,in_review,resolved,closed']]);
        $oldStatus = $report->status;
        $report->update(['status' => $validated['status']]);
        $this->audit($actor, 'report_status_changed', 'store_report', $report->id, [
            'from' => $oldStatus,
            'to' => $report->status,
        ]);

        return response()->json(['message' => 'Report status updated.', 'status' => $report->status]);
    }

    public function admins(Request $request)
    {
        if ($request->attributes->get('adminAccount')->role !== 'OWNER') {
            return response()->json(['message' => 'Only the owner can manage administrators.'], 403);
        }

        $admins = AdminAccount::with('user:id,first_name,last_name,email,phone_number')
            ->orderBy('role')
            ->orderBy('id')
            ->get()
            ->map(fn ($admin) => [
                'id' => $admin->id,
                'role' => $admin->role,
                'is_active' => $admin->is_active,
                'created_at' => $admin->created_at,
                'user' => [
                    'id' => $admin->user->id,
                    'name' => trim($admin->user->first_name.' '.$admin->user->last_name),
                    'email' => $admin->user->email,
                    'phone_number' => $admin->user->phone_number,
                ],
            ]);

        return response()->json(['data' => $admins]);
    }

    public function setAdminStatus(Request $request, AdminAccount $adminAccount)
    {
        $actor = $request->attributes->get('adminAccount');
        if ($actor->role !== 'OWNER') {
            return response()->json(['message' => 'Only the owner can manage administrators.'], 403);
        }
        $validated = $request->validate(['active' => ['required', 'boolean']]);
        if ($adminAccount->role === 'OWNER' || $adminAccount->id === $actor->id) {
            return response()->json(['message' => 'The owner account cannot be disabled here.'], 422);
        }

        $adminAccount->update(['is_active' => $validated['active']]);
        $adminAccount->user->tokens()->delete();
        $this->audit($actor, $validated['active'] ? 'admin_activated' : 'admin_deactivated', 'admin_account', $adminAccount->id);

        return response()->json(['message' => $validated['active'] ? 'Administrator activated.' : 'Administrator deactivated.']);
    }

    public function setAdminRole(Request $request, AdminAccount $adminAccount)
    {
        $actor = $request->attributes->get('adminAccount');
        if ($actor->role !== 'OWNER') return response()->json(['message' => 'Only the owner can manage administrator roles.'], 403);
        $validated = $request->validate(['role' => ['required', 'in:ADMIN,SUPPORT,ANALYST']]);
        if ($adminAccount->role === 'OWNER' || $adminAccount->id === $actor->id) return response()->json(['message' => 'The owner role cannot be changed here.'], 422);
        $oldRole = $adminAccount->role;
        $adminAccount->update(['role' => $validated['role']]);
        $adminAccount->user->tokens()->delete();
        $this->audit($actor, 'admin_role_changed', 'admin_account', $adminAccount->id, ['from' => $oldRole, 'to' => $validated['role']]);
        return response()->json(['message' => 'Administrator role updated.']);
    }

    public function activity()
    {
        $logs = AdminActivityLog::with('adminAccount.user:id,first_name,last_name,email')
            ->orderByDesc('created_at')
            ->paginate(50);

        return response()->json($logs->through(fn ($log) => [
            'id' => $log->id,
            'action' => $log->action,
            'subject_type' => $log->subject_type,
            'subject_id' => $log->subject_id,
            'details' => $log->details,
            'created_at' => $log->created_at,
            'admin' => $log->adminAccount ? [
                'name' => trim($log->adminAccount->user->first_name.' '.$log->adminAccount->user->last_name),
                'email' => $log->adminAccount->user->email,
                'role' => $log->adminAccount->role,
            ] : null,
        ]));
    }

    private function audit(AdminAccount $actor, string $action, string $subjectType, int $subjectId, array $details = []): void
    {
        AdminActivityLog::create([
            'admin_account_id' => $actor->id,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'details' => $details ?: null,
        ]);
    }
}
