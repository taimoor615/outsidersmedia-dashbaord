<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\ClientNote;
use App\Models\Post;
use App\Models\PostFeedback;
use Illuminate\Support\Str;

/**
 * Runs every test of NormalFlowRegressionTest again while a demo client, with posts in every status, notes and
 * feedback, sits in the same database. All the results must stay exactly the same: the presence of the demo
 * must not change anything a real client, a real post, a dashboard number or a scheduler run sees.
 *
 *     php vendor/phpunit/phpunit/phpunit --configuration phpunit.mysql.xml --filter NormalFlow
 */
class NormalFlowWithDemoPresentTest extends NormalFlowRegressionTest
{
    private Client $demo;

    /** @var array<string, Post> */
    private array $demoPosts = [];

    protected function seedNoise(): void
    {
        $this->demo = Client::create([
            'name' => 'Noise Demo Brand',
            'email' => Str::random(8) . '@example.test',
            'timezone' => 'America/New_York',
            'plan_type' => 'business',
            'status' => 'active',
            'networks' => ['Facebook', 'Instagram'],
            'is_demo' => true,
        ]);

        foreach (['draft', 'pending_client', 'changes_requested', 'pending_approval', 'approved', 'published'] as $status) {
            $this->demoPosts[$status] = Post::create([
                'client_id' => $this->demo->id,
                'created_by' => $this->team->id,
                'post_type' => 'standard',
                'facebook_message' => 'NOISE-' . $status,
                'platforms' => ['facebook'],
                'status' => $status,
                'approval_status' => 'pending',
                'scheduled_at' => now()->addDays(2),
                'published_at' => $status === 'published' ? now()->subDay() : null,
            ]);
        }

        // a demo post that is due right now: the one thing a scheduler must never pick up
        $this->demoPosts['scheduled_due'] = Post::create([
            'client_id' => $this->demo->id,
            'created_by' => $this->team->id,
            'post_type' => 'standard',
            'facebook_message' => 'NOISE-scheduled-due',
            'platforms' => ['facebook'],
            'status' => 'scheduled',
            'approval_status' => 'approved',
            'scheduled_at' => now()->subMinutes(10),
        ]);

        PostFeedback::create([
            'post_id' => $this->demoPosts['changes_requested']->id,
            'client_name' => 'Noise',
            'feedback' => 'Noise feedback asking for changes',
            'action' => 'request_changes',
            'is_client_feedback' => true,
        ]);

        ClientNote::create([
            'client_id' => $this->demo->id,
            'added_by' => $this->admin->id,
            'author_name' => 'Admin',
            'note' => 'Noise team note',
        ]);
    }

    public function test_the_demo_clients_due_post_is_never_offered_to_the_publisher(): void
    {
        $realClient = $this->makeClient();
        $realDue = $this->makePost($realClient, ['status' => 'scheduled', 'scheduled_at' => now()->subMinutes(3)]);

        $publisher = $this->fakePublisher();
        $this->artisan('posts:publish-scheduled')->expectsOutputToContain('Published 1 post(s).')->assertSuccessful();

        $this->assertSame([$realDue->id], $publisher->asked, 'only the real client post may be published');
        $this->assertSame('scheduled', $this->demoPosts['scheduled_due']->fresh()->status);
        $this->assertNull($this->demoPosts['scheduled_due']->fresh()->published_at);
    }

    public function test_the_noise_really_is_in_the_database(): void
    {
        // guards the guard: if this fails, the "with demo present" run would prove nothing
        $this->assertTrue((bool) $this->demo->fresh()->is_demo);
        $this->assertSame(7, Post::where('client_id', $this->demo->id)->count());
        $this->assertSame(1, ClientNote::where('client_id', $this->demo->id)->count());
    }
}
