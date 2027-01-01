<?php

namespace App\Models\Scopes;

use App\Models\Client;
use App\Models\ClientNote;
use App\Models\Post;
use App\Models\PostFeedback;
use App\Support\DemoContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Keeps Demo Mode data out of statistics.
 *
 * Registered on Client, Post, PostFeedback and ClientNote, but it only filters while the request's
 * DemoContext is hiding demo data (see the `demo.exclude` middleware). The same filter is available
 * explicitly as the `real()` local scope on those models (used where the request flag cannot be
 * relied on, e.g. the sidebar counters and the publish scheduler).
 */
class HideDemoScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (app(DemoContext::class)->isHiding()) {
            static::constrain($builder, $model);
        }
    }

    /** Excludes the demo client, and everything that belongs to it, from the query. */
    public static function constrain(Builder $builder, Model $model): void
    {
        $demoIds = app(DemoContext::class)->demoClientIds();

        if ($demoIds === []) {
            return;
        }

        if ($model instanceof Client) {
            $builder->whereNotIn($model->qualifyColumn('id'), $demoIds);
        } elseif ($model instanceof Post || $model instanceof ClientNote) {
            $builder->whereNotIn($model->qualifyColumn('client_id'), $demoIds);
        } elseif ($model instanceof PostFeedback) {
            $builder->whereNotIn(
                $model->qualifyColumn('post_id'),
                Post::withoutGlobalScopes()->whereIn('client_id', $demoIds)->select('id')
            );
        }
    }
}
