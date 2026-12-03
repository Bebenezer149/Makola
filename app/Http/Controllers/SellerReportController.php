<?php

namespace App\Http\Controllers;

use App\Models\AdminAccount;
use App\Models\StoreReport;
use App\Models\User;
use App\Services\MoolreService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SellerReportController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', StoreReport::SELLER_REPORT_REASONS)],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        /** @var User $seller */
        $seller = $request->user();
        $report = StoreReport::create([
            'vendor_id' => $seller->id,
            'type' => 'seller_report',
            'reason' => $validated['reason'],
            'message' => trim($validated['message']),
            'contact' => $seller->phone_number,
        ]);

        $this->notifyAdministrators($report, $seller);

        return response()->json([
            'message' => 'Your report has been sent to the Blue Space team.',
            'reference' => $report->reference(),
        ], 201);
    }

    private function notifyAdministrators(StoreReport $report, User $seller): void
    {
        $administrators = AdminAccount::query()
            ->where('is_active', true)
            ->with('user:id,phone_number')
            ->get()
            ->filter(fn (AdminAccount $admin) => filled($admin->user?->phone_number));

        if ($administrators->isEmpty()) {
            Log::warning('Seller report received but no active administrator has a phone number.', [
                'reference' => $report->reference(),
            ]);

            return;
        }

        $message = 'New seller report '.$report->reference().' from '.$seller->business_name
            .' ('.$seller->first_name.' '.$seller->last_name.'). Reason: '.$report->reason
            .'. Please review it in the admin dashboard.';

        foreach ($administrators as $admin) {
            try {
                $response = MoolreService::sendMessage($admin->user->phone_number, $message);
                if (! $response instanceof Response || ! $response->successful()) {
                    Log::warning('Seller report administrator SMS failed.', [
                        'reference' => $report->reference(),
                        'admin_account_id' => $admin->id,
                    ]);
                }
            } catch (ConnectionException $exception) {
                Log::warning('Seller report administrator SMS failed.', [
                    'reference' => $report->reference(),
                    'admin_account_id' => $admin->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }
}
