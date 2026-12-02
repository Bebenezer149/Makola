<?php

namespace App\Http\Controllers;

use App\Models\PlatformVisit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlatformVisitController extends Controller
{
    private const SAFE_PATHS = [
        '/',
        '/marketplace',
        '/login',
        '/register',
        '/dashboard',
        '/products',
        '/add-products',
        '/order-manager',
        '/insights',
        '/transactions',
        '/preview-order',
        '/forgot-password',
        '/reset-password',
        '/terms',
        '/privacy',
        '/profile',
        '/success',
        '/store/:slug',
        '/buy-for-me/:token',
        '/confirm-order/:token',
        '/other',
    ];

    public function store(Request $request)
    {
        $validated = $request->validate([
            'visitor_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'path' => ['required', 'string', 'max:255', Rule::in(self::SAFE_PATHS)],
        ]);

        $isDuplicate = PlatformVisit::where('visitor_id', $validated['visitor_id'])
            ->where('path', $validated['path'])
            ->where('created_at', '>=', now()->subSeconds(30))
            ->exists();

        if (! $isDuplicate) {
            PlatformVisit::create($validated);
        }

        return response()->noContent();
    }
}
