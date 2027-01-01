<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientNote;
use App\Models\Post;
use App\Services\DemoSimulator;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public, simulated demo of the client portal (permanent address: /demo).
 *
 * It renders the SAME page a real client sees (resources/views/client/portal.blade.php) for the single
 * demo client, with a banner on top. The buttons on that page post to the normal client.* routes; for
 * the demo client those are answered by App\Services\DemoSimulator, which keeps every click in the
 * visitor's session and never writes to the database.
 */
class DemoPortalController extends Controller
{
    public function __construct(private DemoSimulator $demo)
    {
    }

    public function show(): Response
    {
        $client = Client::activeDemo();

        if (! $client) {
            return $this->noStore(response()->view('client.demo-offline', [], 404));
        }

        // Every post that was sent to the client; unlike a real client's portal there is no date window,
        // so the demo never goes empty when its example dates get old. Drafts stay private to the team.
        $posts = Post::where('client_id', $client->id)
            ->where('status', '!=', 'draft')
            ->with(['media', 'feedback'])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $notes = ClientNote::where('client_id', $client->id)
            ->orderBy('created_at', 'desc')
            ->get();

        [$posts, $notes] = $this->demo->applyOverlay($posts, $notes, $client);

        return $this->noStore(response()->view('client.portal', [
            'client' => $client,
            'posts' => $posts,
            'notes' => $notes,
            'isDemo' => true,
        ]));
    }

    /**
     * The page differs per visitor (their simulated clicks), so no cache (the Hostinger edge sits in
     * front of the app) may keep it, and search engines must not index it.
     */
    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
