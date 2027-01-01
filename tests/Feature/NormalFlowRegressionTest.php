<?php

namespace Tests\Feature;

use App\Mail\ClientWelcome;
use App\Mail\NewClientNotification;
use App\Models\Client;
use App\Models\ClientNote;
use App\Models\Post;
use App\Models\PostFeedback;
use App\Models\User;
use App\Notifications\PostActivityNotification;
use App\Services\SocialPublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression net for the everyday (non-demo) app: real clients, standard / carousel / video posts, the
 * approval chain, the public client portal, the scheduler, dashboards and page rendering.
 *
 * It deliberately mentions nothing about Demo Mode, so the SAME file runs unchanged on the code base from
 * before Demo Mode existed (a clean checkout of the previous release) and on the working tree. Identical
 * results on both prove the new feature did not change how the rest of the app behaves.
 * NormalFlowWithDemoPresentTest runs every test here once more while a demo client with posts in every
 * status sits in the same database.
 *
 * Needs the separate MySQL test database (see phpunit.mysql.xml); skipped everywhere else:
 *
 *     php vendor/phpunit/phpunit/phpunit --configuration phpunit.mysql.xml --filter NormalFlow
 */
class NormalFlowRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $team;

    protected function setUp(): void
    {
        // Safety net: never wipe a development or live database.
        $connection = $_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION') ?: '';
        $database = $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: '';

        if ($connection !== 'mysql' || ! str_ends_with((string) $database, '_test')) {
            $this->markTestSkipped('Needs the separate MySQL test database: phpunit --configuration phpunit.mysql.xml --filter NormalFlow');
        }

        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');

        $this->admin = $this->makeUser('admin');
        $this->team = $this->makeUser('team');

        $this->seedNoise();
    }

    /** Second safety net, on the connection Laravel actually uses. */
    protected function beforeRefreshingDatabase(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'mysql' || ! str_ends_with($connection->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Refusing to wipe "' . $connection->getDatabaseName() . '": it is not a dedicated MySQL *_test database.');
        }
    }

    /** Hook for NormalFlowWithDemoPresentTest: extra data that must not change a single result below. */
    protected function seedNoise(): void
    {
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    protected function makeUser(string $role): User
    {
        return User::create([
            'name' => ucfirst($role) . ' Tester',
            'email' => $role . '-' . Str::random(6) . '@example.test',
            'password' => 'secret-pass',
            'role' => $role,
            'status' => 'active',
            'timezone' => 'America/New_York',
        ]);
    }

    protected function makeClient(array $attributes = []): Client
    {
        return Client::create($attributes + [
            'name' => 'Client ' . Str::random(5),
            'email' => Str::random(8) . '@example.test',
            'timezone' => 'America/New_York',
            'plan_type' => 'starter',
            'status' => 'active',
            'networks' => ['Facebook', 'Instagram'],
        ]);
    }

    protected function makePost(Client $client, array $attributes = []): Post
    {
        return Post::create($attributes + [
            'client_id' => $client->id,
            'created_by' => $this->team->id,
            'post_type' => 'standard',
            'facebook_message' => 'Caption ' . Str::random(8),
            'instagram_message' => 'Insta ' . Str::random(8),
            'platforms' => ['facebook', 'instagram'],
            'status' => 'pending_client',
            'approval_status' => 'pending',
            'scheduled_at' => now()->addDays(3),
        ]);
    }

    protected function clientForm(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Form Client',
            'email' => Str::random(8) . '@example.test',
            'timezone' => 'America/New_York',
            'plan_type' => 'starter',
            'status' => 'active',
        ];
    }

    /** Stands in for the social networks: marks the post published and remembers it was asked. */
    protected function fakePublisher(): object
    {
        $fake = new class extends SocialPublishService {
            public array $asked = [];

            public function publish(Post $post): bool
            {
                $this->asked[] = $post->id;
                $post->update(['status' => 'published', 'published_at' => now()]);

                return true;
            }
        };
        $this->app->instance(SocialPublishService::class, $fake);

        return $fake;
    }

    /** A valid, tiny MP4 header: enough for the upload validation to recognise a video. */
    protected function fakeVideo(string $name = 'clip.mp4'): UploadedFile
    {
        $bytes = hex2bin('000000186674797069736f6d0000020069736f6d6d703431') . str_repeat("\0", 2048);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    protected function postForm(Client $client, string $type, array $media, array $extra = []): array
    {
        return $extra + [
            'client_id' => $client->id,
            'post_type' => $type,
            'facebook_message' => 'Facebook caption for a ' . $type . ' post',
            'instagram_message' => 'Instagram caption #' . $type,
            'platforms' => ['facebook', 'instagram'],
            'scheduled_at' => now()->addDays(5)->format('Y-m-d H:i:s'),
            'media' => $media,
        ];
    }

    // ── Clients ─────────────────────────────────────────────────────────────────

    public function test_admin_creates_updates_and_deletes_a_client_the_usual_way(): void
    {
        Mail::fake();

        $this->actingAs($this->admin)
            ->post(route('clients.store'), $this->clientForm(['name' => 'Regression Client']))
            ->assertRedirect();

        $client = Client::where('name', 'Regression Client')->firstOrFail();
        $this->assertNotEmpty($client->share_token);
        $this->assertSame('active', $client->status);
        Mail::assertSent(ClientWelcome::class);
        Mail::assertSent(NewClientNotification::class);

        $token = $client->share_token;

        $this->actingAs($this->admin)
            ->put(route('clients.update', $client), $this->clientForm(['name' => 'Regression Client Renamed', 'email' => $client->email, 'plan_type' => 'business']))
            ->assertRedirect(route('clients.show', $client));

        $client->refresh();
        $this->assertSame('Regression Client Renamed', $client->name);
        $this->assertSame('business', $client->plan_type);
        $this->assertSame(12, (int) $client->posts_per_month);
        $this->assertSame($token, $client->share_token, 'an ordinary edit must not change the portal link');

        $this->actingAs($this->admin)
            ->delete(route('clients.destroy', $client))
            ->assertRedirect(route('clients.index'));
        $this->assertSoftDeleted('clients', ['id' => $client->id]);
    }

    public function test_team_members_create_clients_and_cannot_delete_them(): void
    {
        Mail::fake();

        $this->actingAs($this->team)
            ->post(route('clients.store'), $this->clientForm(['name' => 'Team Made Client']))
            ->assertRedirect();

        $client = Client::where('name', 'Team Made Client')->firstOrFail();

        $this->actingAs($this->team)->delete(route('clients.destroy', $client))->assertForbidden();
        $this->assertNotSoftDeleted('clients', ['id' => $client->id]);
    }

    // ── Posts: standard, carousel, video ────────────────────────────────────────

    public function test_standard_carousel_and_video_posts_are_created_with_their_media(): void
    {
        $client = $this->makeClient();

        // standard: one image
        $this->actingAs($this->team)
            ->post(route('posts.store'), $this->postForm($client, 'standard', [UploadedFile::fake()->image('one.jpg', 640, 640)]))
            ->assertRedirect();
        $standard = Post::where('client_id', $client->id)->where('post_type', 'standard')->latest('id')->firstOrFail();
        $this->assertSame('draft', $standard->status);
        $this->assertSame($this->team->id, (int) $standard->created_by);
        $this->assertSame(1, $standard->media()->count());
        $this->assertSame('image', $standard->media()->first()->type);
        Storage::disk('public')->assertExists($standard->media()->first()->file_path);

        // carousel: three images keep their order
        $this->actingAs($this->team)
            ->post(route('posts.store'), $this->postForm($client, 'carousel', [
                UploadedFile::fake()->image('a.png', 600, 600),
                UploadedFile::fake()->image('b.jpg', 600, 600),
                UploadedFile::fake()->image('c.webp', 600, 600),
            ]))
            ->assertRedirect();
        $carousel = Post::where('client_id', $client->id)->where('post_type', 'carousel')->latest('id')->firstOrFail();
        $this->assertSame([0, 1, 2], $carousel->media()->orderBy('order')->pluck('order')->map(fn ($o) => (int) $o)->all());
        $this->assertSame(3, $carousel->media()->count());

        // video with its own cover image
        $this->actingAs($this->team)
            ->post(route('posts.store'), $this->postForm($client, 'video', [$this->fakeVideo()], ['thumbnail' => UploadedFile::fake()->image('cover.jpg', 720, 1280)]))
            ->assertRedirect();
        $video = Post::where('client_id', $client->id)->where('post_type', 'video')->latest('id')->firstOrFail();
        $this->assertSame('video', $video->media()->first()->type);
        $this->assertNotEmpty($video->thumbnail_path);
        Storage::disk('public')->assertExists($video->thumbnail_path);

        // the three show pages render for staff
        foreach ([$standard, $carousel, $video] as $post) {
            $this->actingAs($this->team)->get(route('posts.show', $post))->assertOk();
            $this->actingAs($this->admin)->get(route('posts.edit', $post))->assertOk();
        }
    }

    public function test_post_form_rules_are_unchanged(): void
    {
        $client = $this->makeClient();
        $inactive = $this->makeClient(['status' => 'inactive']);
        $postsBefore = Post::count();
        $this->actingAs($this->team);

        // carousel needs at least two images
        $this->post(route('posts.store'), $this->postForm($client, 'carousel', [UploadedFile::fake()->image('a.jpg', 600, 600)]))
            ->assertSessionHasErrors('media');

        // a video post needs a video
        $this->post(route('posts.store'), $this->postForm($client, 'video', []))
            ->assertSessionHasErrors('media');

        // a video must be a video
        $this->post(route('posts.store'), $this->postForm($client, 'video', [UploadedFile::fake()->image('not-a-video.jpg', 600, 600)]))
            ->assertSessionHasErrors('media.0');

        // at least one caption
        $this->post(route('posts.store'), $this->postForm($client, 'standard', [UploadedFile::fake()->image('a.jpg', 600, 600)], ['facebook_message' => '', 'instagram_message' => '']))
            ->assertSessionHasErrors('facebook_message');

        // no dates in the past
        $this->post(route('posts.store'), $this->postForm($client, 'standard', [UploadedFile::fake()->image('a.jpg', 600, 600)], ['scheduled_at' => now()->subDays(3)->format('Y-m-d H:i:s')]))
            ->assertSessionHasErrors('scheduled_at');

        // inactive clients are refused
        $this->post(route('posts.store'), $this->postForm($inactive, 'standard', [UploadedFile::fake()->image('a.jpg', 600, 600)]))
            ->assertSessionHasErrors('client_id');

        $this->assertSame($postsBefore, Post::count(), 'no rejected form may leave a post behind');
    }

    public function test_editing_a_post_replaces_media_and_cleans_up_the_old_file(): void
    {
        $client = $this->makeClient();
        $this->actingAs($this->team)->post(route('posts.store'), $this->postForm($client, 'standard', [UploadedFile::fake()->image('old.jpg', 640, 640)]));
        $post = Post::where('client_id', $client->id)->firstOrFail();
        $oldPath = $post->media()->first()->file_path;
        Storage::disk('public')->assertExists($oldPath);

        $this->actingAs($this->team)
            ->put(route('posts.update', $post), [
                'client_id' => $client->id,
                'post_type' => 'standard',
                'facebook_message' => 'Edited caption',
                'platforms' => ['facebook'],
                'scheduled_at' => now()->addDays(6)->format('Y-m-d H:i:s'),
                'media' => [UploadedFile::fake()->image('new.png', 640, 640)],
            ])
            ->assertRedirect();

        $post->refresh();
        $this->assertSame('Edited caption', $post->facebook_message);
        $this->assertSame(1, $post->media()->count());
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($post->media()->first()->file_path);
    }

    public function test_deleting_a_draft_post_removes_its_files_and_only_admins_may(): void
    {
        $client = $this->makeClient();
        $this->actingAs($this->team)->post(route('posts.store'), $this->postForm($client, 'standard', [UploadedFile::fake()->image('a.jpg', 640, 640)]));
        $post = Post::where('client_id', $client->id)->firstOrFail();
        $path = $post->media()->first()->file_path;

        $this->actingAs($this->team)->delete(route('posts.destroy', $post))->assertForbidden();
        $this->assertNotSoftDeleted('posts', ['id' => $post->id]);
        Storage::disk('public')->assertExists($path);

        $this->actingAs($this->admin)->delete(route('posts.destroy', $post))->assertRedirect();

        $this->assertSoftDeleted('posts', ['id' => $post->id]);
        Storage::disk('public')->assertMissing($path);
    }

    // ── The approval chain ──────────────────────────────────────────────────────

    public function test_a_real_post_travels_from_draft_to_published(): void
    {
        Notification::fake();
        $client = $this->makeClient();
        $post = $this->makePost($client, ['status' => 'draft', 'scheduled_at' => null]);

        // team sends it to the client
        $this->actingAs($this->team)->post(route('posts.submit-approval', $post))->assertRedirect(route('posts.show', $post));
        $this->assertSame('pending_client', $post->fresh()->status);

        // the client approves on the public portal
        $this->post(route('client.approve', [$client->share_token, $post]))->assertRedirect();
        $this->assertSame('pending_approval', $post->fresh()->status);
        $this->assertDatabaseHas('post_feedback', ['post_id' => $post->id, 'action' => 'approve', 'is_client_feedback' => 1]);
        Notification::assertSentTo($this->admin, PostActivityNotification::class);

        // the admin approves, then schedules
        $this->actingAs($this->admin)->post(route('posts.approve', $post))->assertRedirect();
        $this->assertSame('approved', $post->fresh()->status);
        Notification::assertSentTo($this->team, PostActivityNotification::class);

        $when = now()->addDay()->startOfHour();
        $this->actingAs($this->admin)->post(route('posts.schedule', $post), ['scheduled_at' => $when->format('Y-m-d H:i:s')])->assertRedirect();
        $this->assertSame('scheduled', $post->fresh()->status);
        $this->assertTrue($post->fresh()->scheduled_at->equalTo($when));

        // not due yet: the scheduler leaves it alone; once due it publishes it
        $publisher = $this->fakePublisher();
        Artisan::call('posts:publish-scheduled');
        $this->assertSame([], $publisher->asked);
        $this->assertSame('scheduled', $post->fresh()->status);

        $post->update(['scheduled_at' => now()->subMinute()]);
        Artisan::call('posts:publish-scheduled');
        $this->assertSame([$post->id], $publisher->asked);
        $this->assertSame('published', $post->fresh()->status);
    }

    public function test_changes_requested_resubmit_and_return_to_client(): void
    {
        Notification::fake();
        $client = $this->makeClient();
        $post = $this->makePost($client);

        $this->post(route('client.reject', [$client->share_token, $post]), ['feedback' => 'Please use warmer colours', 'action' => 'request_changes', 'feedback_name' => 'Dana'])->assertRedirect();
        $this->assertSame('changes_requested', $post->fresh()->status);
        $this->assertDatabaseHas('post_feedback', ['post_id' => $post->id, 'client_name' => 'Dana', 'feedback' => 'Please use warmer colours', 'action' => 'request_changes']);
        Notification::assertSentTo($this->team, PostActivityNotification::class);

        $this->actingAs($this->team)->post(route('posts.resubmit-to-client', $post))->assertRedirect();
        $this->assertSame('pending_client', $post->fresh()->status);

        $this->post(route('client.approve', [$client->share_token, $post]))->assertRedirect();
        $this->assertSame('pending_approval', $post->fresh()->status);

        $this->actingAs($this->admin)->post(route('posts.return-to-client', $post), ['feedback' => 'Client should see the new intro'])->assertRedirect();
        $this->assertSame('pending_client', $post->fresh()->status);
        $this->assertDatabaseHas('post_feedback', ['post_id' => $post->id, 'user_id' => $this->admin->id, 'feedback' => 'Client should see the new intro']);

        // wrong-state actions are refused with a message, not applied
        $this->actingAs($this->admin)->post(route('posts.approve', $post))->assertSessionHas('error');
        $this->actingAs($this->admin)->post(route('posts.schedule', $post), ['scheduled_at' => now()->addDay()->format('Y-m-d H:i:s')])->assertSessionHas('error');
        $this->assertSame('pending_client', $post->fresh()->status);
    }

    public function test_only_admins_approve_schedule_and_return_posts(): void
    {
        $client = $this->makeClient();
        $post = $this->makePost($client, ['status' => 'pending_approval']);

        $this->actingAs($this->team)->post(route('posts.approve', $post))->assertForbidden();
        $this->actingAs($this->team)->post(route('posts.return-to-client', $post))->assertForbidden();
        $this->actingAs($this->team)->post(route('posts.schedule', $post), ['scheduled_at' => now()->addDay()->format('Y-m-d H:i:s')])->assertForbidden();
        $this->assertSame('pending_approval', $post->fresh()->status);
    }

    // ── The public client portal ────────────────────────────────────────────────

    public function test_the_client_portal_shows_the_four_week_window(): void
    {
        $client = $this->makeClient();
        $soon = $this->makePost($client, ['facebook_message' => 'SOON-CAPTION', 'scheduled_at' => now()->addDays(10)]);
        $far = $this->makePost($client, ['facebook_message' => 'FAR-CAPTION', 'scheduled_at' => now()->addWeeks(6)]);
        $published = $this->makePost($client, ['facebook_message' => 'PUBLISHED-CAPTION', 'status' => 'published', 'scheduled_at' => now()->subDays(2), 'published_at' => now()->subDay()]);

        $response = $this->get(route('client.view', $client->share_token))->assertOk();
        $response->assertSee('SOON-CAPTION');
        $response->assertSee('PUBLISHED-CAPTION');
        $response->assertDontSee('FAR-CAPTION');
        $response->assertDontSee('Demo mode.');
        $response->assertDontSee('noindex');

        $this->get(route('client.view', 'no-such-token'))->assertNotFound();
    }

    public function test_every_portal_action_of_a_real_client_is_saved_and_attributed(): void
    {
        Notification::fake();
        $client = $this->makeClient(['name' => 'Acme Bakery']);
        $post = $this->makePost($client);
        $token = $client->share_token;

        // feedback with and without a typed name
        $this->post(route('client.feedback', $token), ['post_id' => $post->id, 'feedback' => 'Love it', 'feedback_name' => 'Sam'])->assertRedirect();
        $this->post(route('client.feedback', $token), ['post_id' => $post->id, 'feedback' => 'Anonymous thought'])->assertRedirect();
        $this->assertDatabaseHas('post_feedback', ['post_id' => $post->id, 'client_name' => 'Sam', 'feedback' => 'Love it', 'is_client_feedback' => 1]);
        $this->assertDatabaseHas('post_feedback', ['post_id' => $post->id, 'client_name' => 'Acme Bakery', 'feedback' => 'Anonymous thought']);

        // suggested edits change the captions and leave a trace
        $this->post(route('client.update-post', [$token, $post]), ['facebook_message' => 'New facebook text', 'instagram_message' => 'New insta text'])->assertRedirect();
        $post->refresh();
        $this->assertSame('New facebook text', $post->facebook_message);
        $this->assertSame('New insta text', $post->instagram_message);
        $this->assertDatabaseHas('post_feedback', ['post_id' => $post->id, 'feedback' => 'Client updated post content.']);

        // suggested date moves the post and leaves a trace
        $day = now()->addDays(12)->startOfDay();
        $this->post(route('client.suggest-date', [$token, $post]), ['suggested_date' => $day->format('Y-m-d'), 'suggested_time' => '09:30'])->assertRedirect();
        $this->assertTrue($post->fresh()->scheduled_at->equalTo($day->copy()->setTime(9, 30)));
        $this->assertDatabaseHas('post_feedback', ['post_id' => $post->id, 'action' => 'suggest_date']);
        $this->post(route('client.suggest-date', [$token, $post]), ['suggested_date' => now()->subDays(2)->format('Y-m-d')])->assertSessionHasErrors('suggested_date');

        // notes: add, edit own, cannot touch a team note or another client's note
        $this->post(route('client.note', $token), ['note' => 'Please call me'])->assertRedirect();
        $own = ClientNote::where('client_id', $client->id)->firstOrFail();
        $this->assertNull($own->added_by);
        $this->assertSame('Acme Bakery', $own->author_name);

        $this->put(route('client.note.update', [$token, $own->id]), ['note' => 'Please call me tomorrow'])->assertRedirect();
        $this->assertSame('Please call me tomorrow', $own->fresh()->note);

        $teamNote = ClientNote::create(['client_id' => $client->id, 'added_by' => $this->admin->id, 'author_name' => 'Admin', 'note' => 'From the team']);
        $this->put(route('client.note.update', [$token, $teamNote->id]), ['note' => 'hijack'])->assertForbidden();
        $this->assertSame('From the team', $teamNote->fresh()->note);

        $otherClient = $this->makeClient();
        $otherNote = ClientNote::create(['client_id' => $otherClient->id, 'added_by' => null, 'author_name' => 'Other', 'note' => 'theirs']);
        $this->put(route('client.note.update', [$token, $otherNote->id]), ['note' => 'hijack'])->assertForbidden();
        $this->put(route('client.note.update', [$token, 99999999]), ['note' => 'x'])->assertNotFound();

        // validation
        $this->post(route('client.note', $token), ['note' => ''])->assertSessionHasErrors('note');
        $this->post(route('client.note', $token), ['note' => str_repeat('x', 2001)])->assertSessionHasErrors('note');
        $this->post(route('client.feedback', $token), ['post_id' => $post->id, 'feedback' => ''])->assertSessionHasErrors('feedback');
    }

    public function test_a_client_cannot_touch_another_clients_posts(): void
    {
        $mine = $this->makeClient();
        $other = $this->makeClient();
        $theirPost = $this->makePost($other);
        $feedbackBefore = PostFeedback::count();

        $this->post(route('client.approve', [$mine->share_token, $theirPost]))->assertForbidden();
        $this->post(route('client.reject', [$mine->share_token, $theirPost]), ['feedback' => 'x', 'action' => 'reject'])->assertForbidden();
        $this->post(route('client.update-post', [$mine->share_token, $theirPost]), ['facebook_message' => 'x'])->assertForbidden();
        $this->post(route('client.suggest-date', [$mine->share_token, $theirPost]), ['suggested_date' => now()->addDays(2)->format('Y-m-d')])->assertForbidden();
        $this->post(route('client.feedback', $mine->share_token), ['post_id' => $theirPost->id, 'feedback' => 'x'])->assertNotFound();

        $this->assertSame('pending_client', $theirPost->fresh()->status);
        $this->assertSame($feedbackBefore, PostFeedback::count());
    }

    public function test_client_can_only_approve_posts_that_await_their_review(): void
    {
        $client = $this->makeClient();
        $post = $this->makePost($client, ['status' => 'approved']);

        $this->post(route('client.approve', [$client->share_token, $post]))->assertSessionHas('error');
        $this->post(route('client.reject', [$client->share_token, $post]), ['feedback' => 'x', 'action' => 'reject'])->assertSessionHas('error');
        $this->assertSame('approved', $post->fresh()->status);
    }

    // ── Scheduler ───────────────────────────────────────────────────────────────

    public function test_the_scheduler_publishes_exactly_the_due_scheduled_posts(): void
    {
        $client = $this->makeClient();
        $due = $this->makePost($client, ['status' => 'scheduled', 'scheduled_at' => now()->subMinutes(5)]);
        $dueToo = $this->makePost($client, ['status' => 'scheduled', 'scheduled_at' => now()->subDay()]);
        $future = $this->makePost($client, ['status' => 'scheduled', 'scheduled_at' => now()->addHour()]);
        $draft = $this->makePost($client, ['status' => 'draft', 'scheduled_at' => now()->subHour()]);
        $approved = $this->makePost($client, ['status' => 'approved', 'scheduled_at' => now()->subHour()]);

        $publisher = $this->fakePublisher();
        $this->artisan('posts:publish-scheduled')->expectsOutputToContain('Published 2 post(s).')->assertSuccessful();

        $asked = $publisher->asked;
        sort($asked);
        $expected = [$due->id, $dueToo->id];
        sort($expected);
        $this->assertSame($expected, $asked);
        $this->assertSame('published', $due->fresh()->status);
        $this->assertSame('scheduled', $future->fresh()->status);
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertSame('approved', $approved->fresh()->status);
    }

    // ── Dashboards, lists and pages ─────────────────────────────────────────────

    public function test_the_admin_dashboard_counts_the_real_clients_and_posts(): void
    {
        $client = $this->makeClient();
        $this->makePost($client, ['status' => 'pending_approval']);
        $this->makePost($client, ['status' => 'pending_approval']);
        $this->makePost($client, ['status' => 'scheduled', 'scheduled_at' => now()->addDays(2)]);
        $this->makePost($client, ['status' => 'published', 'published_at' => now()]);
        $this->makePost($client, ['status' => 'draft', 'scheduled_at' => null]);

        $response = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();
        $stats = $response->viewData('stats');

        $this->assertSame(2, $stats['pending_approvals']);
        $this->assertSame(1, $stats['scheduled_posts']);
        $this->assertSame(1, $stats['published_posts']);
        $this->assertSame(5, $stats['total_posts_this_month']);

        // independent oracle: the clients that are not (soft-)deleted, and that are not the demo client when the column exists
        $expectedClients = DB::table('clients')->whereNull('deleted_at')
            ->when(Schema::hasColumn('clients', 'is_demo'), fn ($q) => $q->where('is_demo', false))
            ->count();
        $this->assertSame($expectedClients, $stats['total_clients']);

        $perClient = collect($response->viewData('postsPerClient'))->firstWhere('client_name', $client->name);
        $this->assertSame(5, (int) $perClient['total']);

        $this->actingAs($this->admin)->get(route('admin.analytics.index'))->assertOk();
        $this->actingAs($this->team)->get(route('team.dashboard'))->assertOk();
        $this->actingAs($this->admin)->get(route('calendar.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('calendar.events', ['start' => now()->startOfMonth()->toIso8601String(), 'end' => now()->endOfMonth()->toIso8601String()]))->assertOk();
        $this->actingAs($this->admin)->get(route('feedback.index'))->assertOk();
    }

    public function test_the_posts_list_filters_by_status_and_client(): void
    {
        $a = $this->makeClient(['name' => 'Alpha Co']);
        $b = $this->makeClient(['name' => 'Beta Co']);
        $this->makePost($a, ['facebook_message' => 'ALPHA-PENDING', 'status' => 'pending_client']);
        $this->makePost($a, ['facebook_message' => 'ALPHA-DRAFT', 'status' => 'draft']);
        $this->makePost($b, ['facebook_message' => 'BETA-PENDING', 'status' => 'pending_client']);

        $this->actingAs($this->admin);
        $this->get(route('posts.index'))->assertOk()->assertSee('ALPHA-PENDING')->assertSee('ALPHA-DRAFT')->assertSee('BETA-PENDING');
        $this->get(route('posts.index', ['status' => 'pending_client']))->assertSee('ALPHA-PENDING')->assertSee('BETA-PENDING')->assertDontSee('ALPHA-DRAFT');
        $this->get(route('posts.index', ['client_id' => $b->id]))->assertSee('BETA-PENDING')->assertDontSee('ALPHA-PENDING');
        $this->get(route('posts.index', ['client_id' => $a->id, 'status' => 'draft']))->assertSee('ALPHA-DRAFT')->assertDontSee('ALPHA-PENDING')->assertDontSee('BETA-PENDING');
    }

    public function test_every_staff_page_renders(): void
    {
        $client = $this->makeClient();
        $post = $this->makePost($client);
        $note = ClientNote::create(['client_id' => $client->id, 'added_by' => $this->admin->id, 'author_name' => 'Admin', 'note' => 'n']);

        $shared = [
            route('clients.index'), route('clients.create'), route('clients.show', $client), route('clients.edit', $client),
            route('posts.index'), route('posts.create'), route('posts.show', $post), route('posts.edit', $post),
            route('calendar.index'), route('feedback.index'), route('client-notes.index'), route('profile.edit'),
        ];

        foreach ($shared as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
            $this->actingAs($this->team)->get($url)->assertOk();
        }

        foreach ([route('admin.dashboard'), route('admin.analytics.index'), route('admin.team.index'), route('admin.team.create')] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
            $this->actingAs($this->team)->get($url)->assertForbidden();
        }

    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        foreach ([route('posts.index'), route('clients.index'), route('admin.dashboard'), route('calendar.index'), route('feedback.index'), route('client-notes.index')] as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }

        $this->post(route('posts.store'), [])->assertRedirect(route('login'));
    }

    public function test_client_notes_page_add_edit_delete(): void
    {
        $client = $this->makeClient();
        $this->actingAs($this->admin)->post(route('client-notes.store'), ['client_id' => $client->id, 'note' => 'Team note'])->assertRedirect();
        $note = ClientNote::where('client_id', $client->id)->firstOrFail();
        $this->assertSame($this->admin->id, (int) $note->added_by);

        $this->actingAs($this->admin)->put(route('client-notes.update', $note), ['note' => 'Team note, edited'])->assertRedirect();
        $this->assertSame('Team note, edited', $note->fresh()->note);

        $this->actingAs($this->admin)->delete(route('client-notes.destroy', $note))->assertRedirect();
        $this->assertDatabaseMissing('client_notes', ['id' => $note->id]);
    }

    public function test_video_streaming_serves_ranges(): void
    {
        $client = $this->makeClient();
        $this->actingAs($this->team)->post(route('posts.store'), $this->postForm($client, 'video', [$this->fakeVideo()]));
        $media = Post::where('client_id', $client->id)->firstOrFail()->media()->firstOrFail();

        // the link the pages print (PostMedia::stream_url) is the one that must work
        $this->get($media->stream_url)->assertStatus(200);
        $this->get($media->stream_url, ['Range' => 'bytes=0-99'])->assertStatus(206)->assertHeader('Content-Range');
        $this->get(route('media.stream', 999999))->assertNotFound();
    }
}
