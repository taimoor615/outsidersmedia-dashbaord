<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\ClientNote;
use App\Models\Post;
use App\Models\PostFeedback;
use App\Models\User;
use App\Notifications\PostActivityNotification;
use App\Services\DemoSimulator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The public client portal (token link, no login).
 *
 * Demo Mode: when the token belongs to the demo client, every action below is answered by
 * App\Services\DemoSimulator instead of saving (see startDemoAction()): same validation, same messages,
 * but nothing is written to the database and nobody is notified. Real clients take the unchanged path.
 */
class ClientPortalController extends Controller
{
    /** Demo actions per visitor (address + browser) per minute: a flood guard, deliberately generous. */
    private const DEMO_ACTIONS_PER_MINUTE = 200;

    public function __construct(private DemoSimulator $demo)
    {
    }

    /**
     * Show client portal with all posts (any status – show once created).
     */
    public function show($token)
    {
        $client = Client::where('share_token', $token)->firstOrFail();

        // The demo has one permanent public address; its token link only forwards there.
        if ($client->is_demo) {
            return redirect()->route('demo.show');
        }

        $visibilityCutoff = now()->addWeeks(4);

        $posts = Post::where('client_id', $client->id)
            ->where(function ($query) use ($visibilityCutoff) {
                $query->where('status', 'published')
                    ->orWhere(function ($q) use ($visibilityCutoff) {
                        $q->whereNotNull('scheduled_at')
                            ->where('scheduled_at', '<=', $visibilityCutoff);
                    });
            })
            ->with(['media', 'feedback'])
            ->orderBy('created_at', 'desc')
            ->get();

        $notes = ClientNote::where('client_id', $client->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return view('client.portal', compact('client', 'posts', 'notes'));
    }

    /**
     * Store a general note from the client
     */
    public function storeNote(Request $request, $token)
    {
        $client = Client::where('share_token', $token)->firstOrFail();
        $demo = $this->startDemoAction($request, $client);

        $request->validate(['note' => 'required|string|min:1|max:2000']);

        if ($demo) {
            $this->demo->addNote($request->note);

            return $this->demoResponse('Your note has been sent to the team!');
        }

        ClientNote::create([
            'client_id'   => $client->id,
            'added_by'    => null,
            'author_name' => strip_tags($client->name),
            'note'        => $request->note,
        ]);

        return back()->with('success', 'Your note has been sent to the team!');
    }

    /**
     * Submit general feedback
     */
    public function submitFeedback(Request $request, $token)
    {
        $client = Client::where('share_token', $token)->firstOrFail();
        $demo = $this->startDemoAction($request, $client);

        $validated = $request->validate([
            'post_id'       => 'required|integer|exists:posts,id',
            'feedback'      => 'required|string|max:5000',
            'feedback_name' => 'nullable|string|max:100',
        ]);

        $post = Post::where('id', $validated['post_id'])
            ->where('client_id', $client->id)
            ->firstOrFail();

        if ($demo) {
            $this->demo->leaveFeedback($post, $validated['feedback_name'] ?? $client->name, $validated['feedback']);

            return $this->demoResponse('Your feedback has been submitted successfully');
        }

        PostFeedback::create([
            'post_id'            => $post->id,
            'client_name'        => $validated['feedback_name'] ?? $client->name,
            'feedback'           => $validated['feedback'],
            'is_client_feedback' => true,
        ]);

        return back()->with('success', 'Your feedback has been submitted successfully');
    }

    /**
     * Client approves (finalizes) a post – sends to admin for approval and scheduling.
     */
    public function approvePost(Request $request, $token, Post $post)
    {
        $client = Client::where('share_token', $token)->firstOrFail();

        if ($post->client_id !== $client->id) {
            abort(403);
        }

        $demo = $this->startDemoAction($request, $client);

        if (($demo ? $this->demo->statusOf($post) : $post->status) !== 'pending_client') {
            return back()->with('error', 'Only posts awaiting your review can be approved.');
        }

        if ($demo) {
            $this->demo->approve($post, $client);

            return $this->demoResponse('Post approved! It has been sent to admin for final approval and scheduling.');
        }

        $post->update([
            'status' => 'pending_approval',
            'approval_status' => 'approved',
        ]);

        PostFeedback::create([
            'post_id' => $post->id,
            'client_name' => $client->name,
            'feedback' => 'Post approved by client – sent to admin for scheduling',
            'action' => 'approve',
            'is_client_feedback' => true,
        ]);

        // Notify all admins
        User::where('role', 'admin')->get()->each(function (User $admin) use ($post, $client) {
            $admin->notify(new PostActivityNotification(
                $post,
                'client_approved',
                "{$client->name} approved a post. Ready for you to approve and schedule."
            ));
        });

        return back()->with('success', 'Post approved! It has been sent to admin for final approval and scheduling.');
    }

    /**
     * Client requests changes – goes to team member (not admin). Team implements changes.
     */
    public function rejectPost(Request $request, $token, Post $post)
    {
        $client = Client::where('share_token', $token)->firstOrFail();

        if ($post->client_id !== $client->id) {
            abort(403);
        }

        $demo = $this->startDemoAction($request, $client);

        $validated = $request->validate([
            'feedback'      => 'required|string|max:5000',
            'action'        => 'required|in:request_changes,reject',
            'feedback_name' => 'nullable|string|max:100',
        ]);

        if (($demo ? $this->demo->statusOf($post) : $post->status) !== 'pending_client') {
            return back()->with('error', 'Only posts awaiting your review can have changes requested.');
        }

        $message = $validated['action'] === 'reject'
            ? 'Post rejected. Your feedback has been sent to the team.'
            : 'Changes requested. Your feedback has been sent to the team member.';

        if ($demo) {
            $clientName = !empty($validated['feedback_name']) ? $validated['feedback_name'] : $client->name;
            $this->demo->requestChanges($post, $clientName, $validated['feedback'], $validated['action']);

            return $this->demoResponse($message);
        }

        $post->update([
            'status' => 'changes_requested',
            'approval_status' => 'changes_requested',
        ]);

        PostFeedback::create([
            'post_id'            => $post->id,
            'client_name'        => !empty($validated['feedback_name']) ? $validated['feedback_name'] : $client->name,
            'feedback'           => $validated['feedback'],
            'action'             => $validated['action'],
            'is_client_feedback' => true,
        ]);

        // Notify the team member who created the post
        if ($post->creator) {
            $post->creator->notify(new PostActivityNotification(
                $post,
                'client_requested_changes',
                "{$client->name} requested changes: " . \Str::limit($validated['feedback'], 60)
            ));
        }

        return back()->with('success', $message);
    }

    /**
     * Client suggests a preferred publish date for a post.
     */
    public function suggestDate(Request $request, $token, Post $post)
    {
        $client = Client::where('share_token', $token)->firstOrFail();

        if ($post->client_id !== $client->id) {
            abort(403);
        }

        $demo = $this->startDemoAction($request, $client);

        $validated = $request->validate([
            'suggested_date' => 'required|date|after_or_equal:today',
            'suggested_time' => ['nullable', 'date_format:H:i'],
        ], [
            'suggested_date.required'       => 'Please choose a date.',
            'suggested_date.date'           => 'Please choose a valid date.',
            'suggested_date.after_or_equal' => 'Please choose today or a later date.',
            'suggested_time.date_format'    => 'Please choose a valid time.',
        ]);

        [$scheduledAt, $dateLabel] = $this->resolveSuggestedDate($validated);

        if ($demo) {
            $this->demo->suggestDate($post, $client->name, $scheduledAt, $dateLabel);

            return $this->demoResponse('Publish date suggestion sent to the team!');
        }

        $post->update(['scheduled_at' => $scheduledAt]);

        PostFeedback::create([
            'post_id'            => $post->id,
            'client_name'        => $client->name,
            'feedback'           => "Suggested publish date: {$dateLabel}",
            'action'             => 'suggest_date',
            'is_client_feedback' => true,
        ]);

        return back()->with('success', "Publish date suggestion sent to the team!");
    }

    /**
     * Client updates one of their own notes.
     *
     * The note arrives as a plain id (not a bound model): a demo visitor's own notes exist only in their
     * session (negative ids) and have no database row to bind.
     */
    public function updateNote(Request $request, $token, $note)
    {
        $client = Client::where('share_token', $token)->firstOrFail();
        $demo = $this->startDemoAction($request, $client);

        if ($demo && (int) $note < 0) {
            $request->validate(['note' => 'required|string|max:2000']);

            abort_unless($this->demo->updateOwnNote((int) $note, $request->note), 404);

            return $this->demoResponse('Note updated successfully.');
        }

        $note = ClientNote::findOrFail($note);

        if ($note->client_id !== $client->id || !is_null($note->added_by)) {
            abort(403);
        }

        $request->validate(['note' => 'required|string|max:2000']);

        if ($demo) {
            $this->demo->editStoredNote($note, $request->note);

            return $this->demoResponse('Note updated successfully.');
        }

        $note->update(['note' => $request->note]);

        return back()->with('success', 'Note updated successfully.');
    }

    /**
     * Client edits post content (captions per platform).
     */
    public function updatePost(Request $request, $token, Post $post)
    {
        $client = Client::where('share_token', $token)->firstOrFail();

        if ($post->client_id !== $client->id) {
            abort(403);
        }

        $demo = $this->startDemoAction($request, $client);

        $validated = $request->validate([
            'facebook_message'  => 'nullable|string|max:63206',
            'instagram_message' => 'nullable|string|max:2200',
            'tiktok_message'    => 'nullable|string|max:2200',
            'youtube_message'   => 'nullable|string|max:5000',
        ]);

        if ($demo) {
            $this->demo->updateCaptions($post, $client->name, array_filter($validated, fn($v) => $v !== null));

            return $this->demoResponse('Post content updated successfully.');
        }

        $post->update(array_filter($validated, fn($v) => $v !== null));

        PostFeedback::create([
            'post_id'            => $post->id,
            'client_name'        => $client->name,
            'feedback'           => 'Client updated post content.',
            'is_client_feedback' => true,
        ]);

        return back()->with('success', 'Post content updated successfully.');
    }

    /**
     * Turn the validated date/time fields into the publish date and its label for the feedback line.
     *
     * @return array{0: \Carbon\Carbon, 1: string}
     */
    private function resolveSuggestedDate(array $validated): array
    {
        $timeLabel = '';
        $scheduledAt = \Carbon\Carbon::parse($validated['suggested_date']);

        if (!empty($validated['suggested_time'])) {
            $timeLabel = ' at ' . date('g:i A', strtotime($validated['suggested_time']));
            [$h, $m] = explode(':', $validated['suggested_time']);
            $scheduledAt->setHour((int)$h)->setMinute((int)$m)->setSecond(0);
        }

        return [$scheduledAt, $scheduledAt->format('M d, Y') . $timeLabel];
    }

    /**
     * Demo Mode gate, called at the top of every portal action.
     *
     * For the demo client it rate-limits the public endpoint and keeps the visitor's simulated clicks for
     * the next page (before validation, so a failed validation does not wipe them), and returns true:
     * the action must then go to the simulator and never write anything. For a real client it returns false.
     */
    private function startDemoAction(Request $request, Client $client): bool
    {
        if (! $client->is_demo) {
            return false;
        }

        $key = 'demo-actions:' . $request->ip() . '|' . sha1((string) $request->userAgent());
        abort_if(RateLimiter::tooManyAttempts($key, self::DEMO_ACTIONS_PER_MINUTE), 429, 'Too many demo actions. Please wait a minute and try again.');
        RateLimiter::hit($key, 60);

        $this->demo->keepOverlay();

        return true;
    }

    private function demoResponse(string $message): RedirectResponse
    {
        return redirect()->route('demo.show')->with('success', $message);
    }
}
