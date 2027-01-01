<?php

namespace App\Http\Middleware;

use App\Support\DemoContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `demo.exclude`: statistics screens (dashboards, analytics, calendar, feedback inbox)
 * must not count the public demo client. While the request runs, every Client/Post/PostFeedback/
 * ClientNote query ignores demo data (see App\Models\Scopes\HideDemoScope). The flag is switched off
 * again afterwards; views are rendered inside $next(), so they are covered too.
 */
class ExcludeDemoData
{
    public function handle(Request $request, Closure $next): Response
    {
        $context = app(DemoContext::class);
        $context->hideDemo();

        try {
            return $next($request);
        } finally {
            $context->hideDemo(false);
        }
    }
}
