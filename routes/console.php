<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\Post;
use App\Services\SocialPublishService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('posts:publish-scheduled', function () {
    // real(): the public demo client's posts are never published (Demo Mode)
    $due = Post::real()
        ->where('status', 'scheduled')
        ->whereNotNull('scheduled_at')
        ->where('scheduled_at', '<=', now())
        ->get();

    $service = app(SocialPublishService::class);
    $published = 0;

    foreach ($due as $post) {
        if ($service->publish($post)) {
            $published++;
        }
    }

    if ($published > 0) {
        $this->info("Published {$published} post(s).");
    }
})->purpose('Publish posts whose scheduled_at time has passed');

// Run the command IN-PROCESS via Schedule::call(). Schedule::command() spawns a child
// "php artisan ..." through Symfony Process (proc_open), and the shared host disables proc_open,
// so on live `schedule:run` failed every minute and posts were never published/logged.
Schedule::call(fn () => Artisan::call('posts:publish-scheduled'))
    ->name('posts:publish-scheduled')
    ->everyMinute();
