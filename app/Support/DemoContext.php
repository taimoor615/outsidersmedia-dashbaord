<?php

namespace App\Support;

use App\Models\Client;
use Illuminate\Database\QueryException;

/**
 * Request-scoped switch for hiding Demo Mode data from statistics screens.
 *
 * The demo client's posts, feedback and notes live in the normal tables (the social media manager builds
 * the demo with the normal tools), so every screen that shows NUMBERS has to leave them out. The
 * `demo.exclude` route middleware turns hiding on for those screens; App\Models\Scopes\HideDemoScope
 * (always registered on the models, inert while this flag is off) then filters every Client, Post,
 * PostFeedback and ClientNote query of the request, eager loads and sub-queries included.
 *
 * It is bound as a singleton and the middleware switches it off again when the request ends, so the flag
 * can never leak into another request (or another test).
 */
class DemoContext
{
    private bool $hiding = false;

    /** @var int[]|null */
    private ?array $demoClientIds = null;

    public function hideDemo(bool $hide = true): void
    {
        $this->hiding = $hide;
    }

    public function isHiding(): bool
    {
        return $this->hiding;
    }

    /**
     * Ids of every demo client, soft-deleted ones included (their posts must stay out of the numbers too).
     *
     * @return int[]
     */
    public function demoClientIds(): array
    {
        if ($this->demoClientIds !== null) {
            return $this->demoClientIds;
        }

        try {
            return $this->demoClientIds = Client::withoutGlobalScopes()
                ->where('is_demo', true)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } catch (QueryException $e) {
            // The new code is live but the migration has not run yet (1054 = unknown column): there is no
            // demo client, so there is nothing to hide. Staff pages and the scheduler keep working meanwhile.
            if (($e->errorInfo[1] ?? null) === 1054) {
                return $this->demoClientIds = [];
            }

            throw $e;
        }
    }

    /** Call after creating, deleting or switching a demo client within the same request. */
    public function forgetDemoClientIds(): void
    {
        $this->demoClientIds = null;
    }
}
