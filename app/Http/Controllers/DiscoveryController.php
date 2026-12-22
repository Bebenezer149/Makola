<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Response;

class DiscoveryController extends Controller
{
    public function robots(): Response
    {
        $sitemapUrl = rtrim((string) config('app.url'), '/').'/sitemap.xml';

        return response("User-agent: *\nAllow: /\nDisallow: /api/\n\nSitemap: {$sitemapUrl}\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function sitemap(): Response
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');
        $urls = [
            ['loc' => $frontend.'/marketplace', 'lastmod' => null],
        ];

        User::query()
            ->where('role', 'SELLER')
            ->whereNotNull('link')
            ->where('link', '<>', '')
            ->whereNull('suspended_at')
            ->whereHas('products', fn ($query) => $query
                ->where('status', 'AVAILABLE')
                ->where('quantity', '>', 0))
            ->select(['id', 'link', 'updated_at'])
            ->orderBy('id')
            ->chunk(500, function ($sellers) use (&$urls, $frontend) {
                foreach ($sellers as $seller) {
                    $urls[] = [
                        'loc' => $frontend.'/store/'.rawurlencode($seller->link),
                        'lastmod' => $seller->updated_at?->toAtomString(),
                    ];
                }
            });

        $entries = collect($urls)->map(function (array $url) {
            $loc = htmlspecialchars($url['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $lastmod = $url['lastmod']
                ? '<lastmod>'.htmlspecialchars($url['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8').'</lastmod>'
                : '';

            return "  <url><loc>{$loc}</loc>{$lastmod}</url>";
        })->implode("\n");

        return response("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            ."<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n{$entries}\n</urlset>\n", 200, [
                'Content-Type' => 'application/xml; charset=UTF-8',
                'Cache-Control' => 'public, max-age=3600',
            ]);
    }

    public function llms(): Response
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');
        $content = "# Blue Space\n\n"
            ."Blue Space is an online marketplace in Ghana where shoppers discover local sellers and products.\n\n"
            ."## Public pages\n\n"
            ."- Marketplace: {$frontend}/marketplace\n"
            ."- Seller storefronts: {$frontend}/store/{store-slug}\n\n"
            ."Only public marketplace and storefront information is intended for discovery. Account, order, payment, and admin routes are private.\n";

        return response($content, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
