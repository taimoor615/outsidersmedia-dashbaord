<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Fixes made after the Demo Mode QA round (2027-01-02): signed video links, real clock times for a
 * suggested date, the portal "Approved" tab, escaped calendar popups, the posts-list carousel, the portal
 * video spacing, and the client page rendering twice in one process.
 *
 * Needs the separate MySQL test database (see phpunit.mysql.xml); skipped everywhere else:
 *
 *     php vendor/phpunit/phpunit/phpunit --configuration phpunit.mysql.xml --filter PortalHardening
 */
class PortalHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $team;

    protected function setUp(): void
    {
        $connection = $_ENV['DB_CONNECTION'] ?? getenv('DB_CONNECTION') ?: '';
        $database = $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: '';

        if ($connection !== 'mysql' || ! str_ends_with((string) $database, '_test')) {
            $this->markTestSkipped('Needs the separate MySQL test database: phpunit --configuration phpunit.mysql.xml --filter PortalHardening');
        }

        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');

        $this->admin = $this->makeUser('admin');
        $this->team = $this->makeUser('team');
    }

    protected function beforeRefreshingDatabase(): void
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'mysql' || ! str_ends_with($connection->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Refusing to wipe "' . $connection->getDatabaseName() . '": it is not a dedicated MySQL *_test database.');
        }
    }

    private function makeUser(string $role): User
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

    private function makeClient(array $attributes = []): Client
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

    private function makePost(Client $client, array $attributes = []): Post
    {
        return Post::create($attributes + [
            'client_id' => $client->id,
            'created_by' => $this->team->id,
            'post_type' => 'standard',
            'facebook_message' => 'Caption ' . Str::random(8),
            'platforms' => ['facebook', 'instagram'],
            'status' => 'pending_client',
            'approval_status' => 'pending',
            'scheduled_at' => now()->addDays(3),
        ]);
    }

    private function addMedia(Post $post, string $type, int $order = 0): PostMedia
    {
        $path = 'uploads/posts/' . $post->id . '/' . Str::random(12) . ($type === 'video' ? '.mp4' : '.jpg');
        Storage::disk('public')->put($path, $type === 'video'
            ? hex2bin('000000186674797069736f6d0000020069736f6d6d703431') . str_repeat("\0", 4096)
            : 'not-really-an-image');

        return $post->media()->create([
            'type' => $type,
            'file_path' => $path,
            'file_name' => basename($path),
            'file_size' => 4,
            'mime_type' => $type === 'video' ? 'video/mp4' : 'image/jpeg',
            'order' => $order,
        ]);
    }

    // ── Signed video links ──────────────────────────────────────────────────────

    public function test_video_links_are_signed_and_a_bare_id_is_refused(): void
    {
        $post = $this->makePost($this->makeClient(), ['post_type' => 'video']);
        $video = $this->addMedia($post, 'video');
        $other = $this->addMedia($this->makePost($this->makeClient(), ['post_type' => 'video']), 'video');

        $this->assertStringContainsString('signature=', $video->stream_url);
        $this->assertStringStartsWith('/media/stream/' . $video->id . '?', $video->stream_url, 'relative, so the edge or http/https cannot break it');

        $this->get($video->stream_url)->assertOk();
        $this->get($video->stream_url, ['Range' => 'bytes=0-99'])->assertStatus(206);

        // counting ids no longer works
        $this->get(route('media.stream', $video))->assertForbidden();
        $this->get(route('media.stream', $other))->assertForbidden();

        // neither does reusing one video's signature for another, or a tampered signature
        $signature = Str::after($video->stream_url, 'signature=');
        $this->get('/media/stream/' . $other->id . '?signature=' . $signature)->assertForbidden();
        $this->get($video->stream_url . 'x')->assertForbidden();

        // images keep their plain storage URL
        $image = $this->addMedia($this->makePost($this->makeClient()), 'image');
        $this->assertStringNotContainsString('signature=', $image->stream_url);
    }

    public function test_every_page_that_plays_videos_prints_signed_links(): void
    {
        $client = $this->makeClient();
        $post = $this->makePost($client, ['post_type' => 'video']);
        $video = $this->addMedia($post, 'video');
        $signed = e($video->stream_url);

        $this->get(route('client.view', $client->share_token))->assertOk()->assertSee($signed, false);
        $this->actingAs($this->admin)->get(route('posts.show', $post))->assertOk()->assertSee($signed, false);
        $this->actingAs($this->admin)->get(route('posts.index'))->assertOk()->assertSee($signed, false);

        $demo = $this->makeClient(['name' => 'Demo Brand', 'is_demo' => true]);
        $demoPost = $this->makePost($demo, ['post_type' => 'video']);
        $demoVideo = $this->addMedia($demoPost, 'video');
        $this->get('/demo')->assertOk()->assertSee(e($demoVideo->stream_url), false);
    }

    // ── Portal ─────────────────────────────────────────────────────────────────

    public function test_a_suggested_time_must_be_a_real_clock_time(): void
    {
        $client = $this->makeClient();
        $post = $this->makePost($client);
        $day = now()->addDays(8)->format('Y-m-d');
        $before = $post->scheduled_at->copy();

        foreach (['99:99', '24:00', '12:60', '9:30', 'noon'] as $bad) {
            $this->post(route('client.suggest-date', [$client->share_token, $post]), ['suggested_date' => $day, 'suggested_time' => $bad])
                ->assertSessionHasErrors('suggested_time');
        }
        $this->assertTrue($post->fresh()->scheduled_at->equalTo($before), 'a rejected time must not move the post');

        $this->post(route('client.suggest-date', [$client->share_token, $post]), ['suggested_date' => $day, 'suggested_time' => '23:59'])
            ->assertSessionHasNoErrors();
        $this->assertSame($day . ' 23:59', $post->fresh()->scheduled_at->format('Y-m-d H:i'));

        // the demo follows the same rule
        $demo = $this->makeClient(['name' => 'Demo Brand', 'is_demo' => true]);
        $demoPost = $this->makePost($demo);
        $this->post(route('client.suggest-date', [$demo->share_token, $demoPost]), ['suggested_date' => $day, 'suggested_time' => '99:99'])
            ->assertSessionHasErrors('suggested_time');
    }

    public function test_the_portal_shows_refusals_and_validation_problems(): void
    {
        $client = $this->makeClient();
        $portal = route('client.view', $client->share_token);
        $approved = $this->makePost($client, ['status' => 'approved']);
        $pending = $this->makePost($client);

        // it used to print success messages only, so a refused click looked like nothing happened
        $this->from($portal)->followingRedirects()->post(route('client.approve', [$client->share_token, $approved]))
            ->assertOk()->assertSee('Only posts awaiting your review can be approved.');

        $this->from($portal)->followingRedirects()
            ->post(route('client.suggest-date', [$client->share_token, $pending]), ['suggested_date' => now()->subDays(2)->format('Y-m-d')])
            ->assertOk()->assertSee('Please choose today or a later date.');

        $this->from($portal)->followingRedirects()
            ->post(route('client.suggest-date', [$client->share_token, $pending]), ['suggested_date' => now()->addDays(2)->format('Y-m-d'), 'suggested_time' => '99:99'])
            ->assertOk()->assertSee('Please choose a valid time.');

        $this->from($portal)->followingRedirects()->post(route('client.note', $client->share_token), ['note' => ''])
            ->assertOk()->assertSee('The note field is required.');

        // the demo page shows them too (same page)
        $demo = $this->makeClient(['name' => 'Demo Brand', 'is_demo' => true]);
        $demoPost = $this->makePost($demo);
        $this->from('/demo')->followingRedirects()
            ->post(route('client.suggest-date', [$demo->share_token, $demoPost]), ['suggested_date' => now()->subDays(2)->format('Y-m-d')])
            ->assertOk()->assertSee('Demo mode.')->assertSee('Please choose today or a later date.');

        // and a normal page load shows no red banner
        $this->get($portal)->assertOk()->assertDontSee('role="alert"', false);
    }

    public function test_the_approved_tab_counts_what_the_client_approved(): void
    {
        $client = $this->makeClient();
        foreach (['pending_client', 'pending_approval', 'approved', 'scheduled', 'published', 'changes_requested'] as $status) {
            $this->makePost($client, ['status' => $status, 'scheduled_at' => now()->addDays(2)]);
        }

        $this->get(route('client.view', $client->share_token))
            ->assertOk()
            ->assertSee('Pending (1)')
            ->assertSee('Approved (3)')
            ->assertSee("['pending_approval', 'approved', 'scheduled'].includes(", false);
    }

    public function test_video_cards_in_the_portal_have_room_above_and_below_the_player(): void
    {
        $client = $this->makeClient();
        $video = $this->makePost($client, ['post_type' => 'video']);
        $this->addMedia($video, 'video');
        $image = $this->makePost($client);
        $this->addMedia($image, 'image');

        $html = $this->get(route('client.view', $client->share_token))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'w-full bg-gray-100 overflow-hidden py-4 rounded-t-2xl'), 'only the video card gets the padding');
    }

    public function test_calendar_popups_escape_what_they_show(): void
    {
        $client = $this->makeClient();
        $this->makePost($client, ['facebook_message' => '<img src=x onerror=alert(1)>', 'status' => 'scheduled', 'scheduled_at' => now()->addDays(2)]);

        $portal = $this->get(route('client.view', $client->share_token))->assertOk();
        $portal->assertSee('${escapeHtml(p.title.substring(0,80))}', false);
        $portal->assertDontSee('<img src=x onerror=alert(1)>', false);

        $team = $this->actingAs($this->team)->get(route('team.dashboard'))->assertOk();
        $team->assertSee('${escapeTeamHtml(p.title.substring(0,70))}', false);
        $team->assertSee('${escapeTeamHtml(p.client)}', false);
        $team->assertDontSee('<img src=x onerror=alert(1)>', false);
    }

    // ── Staff screens ───────────────────────────────────────────────────────────

    public function test_the_posts_list_shows_every_carousel_image_with_controls(): void
    {
        $client = $this->makeClient();
        $carousel = $this->makePost($client, ['post_type' => 'carousel']);
        $images = collect([0, 1, 2])->map(fn ($i) => $this->addMedia($carousel, 'image', $i));

        $html = $this->actingAs($this->admin)->get(route('posts.index'))->assertOk()->getContent();

        foreach ($images as $index => $image) {
            $this->assertSame(1, preg_match('/<img src="' . preg_quote(e($image->url), '/') . '"[^>]*>/s', $html, $tag), 'image ' . $index . ' is in the card');
            if ($index === 0) {
                $this->assertStringNotContainsString('loading="lazy"', $tag[0], 'the first image shows at once');
            } else {
                $this->assertStringContainsString('loading="lazy"', $tag[0], 'later images load only when shown');
                $this->assertStringContainsString('display:none', $tag[0]);
            }
        }
        $this->assertStringContainsString('aria-label="Next image"', $html);
        $this->assertStringContainsString('aria-label="Previous image"', $html);
        $this->assertSame(3, substr_count($html, 'aria-label="Show image '));
    }

    public function test_the_client_page_renders_more_than_once_in_one_process(): void
    {
        $client = $this->makeClient(['target_audience' => 'Bakers, see https://example.com']);

        // it declared a global helper without a guard: the second render used to be a fatal error
        $this->actingAs($this->admin)->get(route('clients.show', $client))->assertOk()->assertSee('https://example.com');
        $this->actingAs($this->team)->get(route('clients.show', $client))->assertOk()->assertSee('https://example.com');
    }
}
