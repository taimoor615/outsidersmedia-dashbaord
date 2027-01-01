<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientNote;
use App\Models\Post;
use App\Models\PostFeedback;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Demo Mode simulator.
 *
 * Answers the client-portal actions for the demo client WITHOUT touching the database: every click
 * is kept as an "overlay" in the visitor's own session and laid over the real posts, feedback and
 * notes when the page is rendered. Nothing is written to posts / post_feedback / client_notes, and no
 * email or notification is sent.
 *
 * Reset on refresh: an action stores its effect and flashes a marker for exactly ONE request (the
 * redirect back to /demo). A page load that finds the marker shows the overlay; a page load without it
 * (a refresh, the Reset link, a fresh visit) clears the overlay and shows the original content.
 * Several actions in a row add up, because every action merges into the same overlay and every
 * redirect carries a fresh marker.
 *
 * Overlay layout (all plain arrays, so it serialises into the session):
 *   posts[postId] = [status, approval_status, scheduled_at, captions[field => text], feedback[ [client_name, feedback, action, at] ]]
 *   notes[]       = [id (negative), text, at]        notes written during this visit
 *   note_edits[id] = text                            edits of stored client notes
 *   seq           = counter for the negative note ids
 */
class DemoSimulator
{
    public const OVERLAY_KEY = 'demo.overlay';

    public const MARKER_KEY = 'demo.acted';

    /** Keeps one visitor's session small, whatever they click. */
    private const MAX_FEEDBACK_PER_POST = 25;

    private const MAX_NOTES = 25;

    /**
     * Keep the overlay for the next page load. Called at the start of every demo action, so even a
     * failed validation (which redirects back) does not wipe what the visitor already clicked.
     */
    public function keepOverlay(): void
    {
        session()->flash(self::MARKER_KEY, true);
    }

    /** Status of the post as THIS visitor sees it: the stored value plus their simulated clicks. */
    public function statusOf(Post $post): string
    {
        return $this->overlay()['posts'][$post->id]['status'] ?? $post->status;
    }

    // ── The simulated portal actions ────────────────────────────────────────────

    public function approve(Post $post, Client $client): void
    {
        $this->changePost($post, function (array $changes) use ($client) {
            $changes['status'] = 'pending_approval';
            $changes['approval_status'] = 'approved';

            return $this->withFeedback($changes, $client->name, 'Post approved by client – sent to admin for scheduling', 'approve');
        });
    }

    public function requestChanges(Post $post, string $clientName, string $feedback, string $action): void
    {
        $this->changePost($post, function (array $changes) use ($clientName, $feedback, $action) {
            $changes['status'] = 'changes_requested';
            $changes['approval_status'] = 'changes_requested';

            return $this->withFeedback($changes, $clientName, $feedback, $action);
        });
    }

    public function suggestDate(Post $post, string $clientName, Carbon $scheduledAt, string $dateLabel): void
    {
        $this->changePost($post, function (array $changes) use ($clientName, $scheduledAt, $dateLabel) {
            $changes['scheduled_at'] = $scheduledAt->toDateTimeString();

            return $this->withFeedback($changes, $clientName, "Suggested publish date: {$dateLabel}", 'suggest_date');
        });
    }

    public function leaveFeedback(Post $post, string $clientName, string $feedback): void
    {
        $this->changePost($post, fn (array $changes) => $this->withFeedback($changes, $clientName, $feedback, null));
    }

    /** @param  array<string, string>  $captions  field => new text (only the platform caption fields) */
    public function updateCaptions(Post $post, string $clientName, array $captions): void
    {
        $this->changePost($post, function (array $changes) use ($clientName, $captions) {
            $changes['captions'] = array_merge($changes['captions'] ?? [], $captions);

            return $this->withFeedback($changes, $clientName, 'Client updated post content.', null);
        });
    }

    public function addNote(string $text): void
    {
        $overlay = $this->overlay();
        $overlay['seq']++;
        $overlay['notes'][] = ['id' => -$overlay['seq'], 'text' => $text, 'at' => now()->toDateTimeString()];
        $overlay['notes'] = array_slice($overlay['notes'], -self::MAX_NOTES);
        $this->save($overlay);
    }

    /** Edit a note written during this visit (negative id). Returns false when it does not exist. */
    public function updateOwnNote(int $id, string $text): bool
    {
        $overlay = $this->overlay();

        foreach ($overlay['notes'] as $i => $note) {
            if ($note['id'] === $id) {
                $overlay['notes'][$i]['text'] = $text;
                $this->save($overlay);

                return true;
            }
        }

        return false;
    }

    /** Edit a note that is stored in the database (client notes only), for this visit only. */
    public function editStoredNote(ClientNote $note, string $text): void
    {
        $overlay = $this->overlay();
        $overlay['note_edits'][$note->id] = $text;
        $this->save($overlay);
    }

    // ── Rendering ───────────────────────────────────────────────────────────────

    /**
     * Lay this visitor's simulated clicks over the real posts and notes, in memory only.
     * Without the marker (refresh, Reset, first visit) the overlay is cleared instead.
     *
     * @return array{0: Collection, 1: Collection} [posts, notes]
     */
    public function applyOverlay(Collection $posts, Collection $notes, Client $client): array
    {
        if (! session()->has(self::MARKER_KEY)) {
            session()->forget(self::OVERLAY_KEY);

            return [$posts, $notes];
        }

        $overlay = $this->overlay();

        foreach ($posts as $post) {
            $changes = $overlay['posts'][$post->id] ?? null;

            if ($changes === null) {
                continue;
            }

            foreach (['status', 'approval_status'] as $field) {
                if (isset($changes[$field])) {
                    $post->{$field} = $changes[$field];
                }
            }

            if (isset($changes['scheduled_at'])) {
                $post->scheduled_at = Carbon::parse($changes['scheduled_at']);
            }

            foreach ($changes['captions'] ?? [] as $field => $text) {
                $post->{$field} = $text;
            }

            if (! empty($changes['feedback'])) {
                // newest first, like Post::feedback(); simulated rows are always newer than stored ones
                $simulated = collect(array_reverse($changes['feedback']))
                    ->map(fn (array $row) => $this->feedbackModel($post, $row));

                $post->setRelation('feedback', $simulated->concat($post->feedback)->values());
            }
        }

        $notes = $notes->map(function (ClientNote $note) use ($overlay) {
            if ($note->isFromClient() && isset($overlay['note_edits'][$note->id])) {
                $note->note = $overlay['note_edits'][$note->id];
            }

            return $note;
        });

        $written = collect(array_reverse($overlay['notes']))
            ->map(fn (array $row) => $this->noteModel($client, $row));

        return [$posts, $written->concat($notes)->values()];
    }

    // ── Internals ───────────────────────────────────────────────────────────────

    /** @return array{posts: array, notes: array, note_edits: array, seq: int} */
    private function overlay(): array
    {
        $stored = session()->get(self::OVERLAY_KEY);

        return (is_array($stored) ? $stored : []) + ['posts' => [], 'notes' => [], 'note_edits' => [], 'seq' => 0];
    }

    private function save(array $overlay): void
    {
        session()->put(self::OVERLAY_KEY, $overlay);
    }

    private function changePost(Post $post, callable $change): void
    {
        $overlay = $this->overlay();
        $overlay['posts'][$post->id] = $change($overlay['posts'][$post->id] ?? []);
        $this->save($overlay);
    }

    private function withFeedback(array $changes, string $clientName, string $feedback, ?string $action): array
    {
        $changes['feedback'][] = [
            'client_name' => $clientName,
            'feedback' => $feedback,
            'action' => $action,
            'at' => now()->toDateTimeString(),
        ];
        $changes['feedback'] = array_slice($changes['feedback'], -self::MAX_FEEDBACK_PER_POST);

        return $changes;
    }

    private function feedbackModel(Post $post, array $row): PostFeedback
    {
        $feedback = new PostFeedback([
            'post_id' => $post->id,
            'client_name' => $row['client_name'],
            'feedback' => $row['feedback'],
            'action' => $row['action'],
            'is_client_feedback' => true,
        ]);
        $feedback->created_at = Carbon::parse($row['at']);

        return $feedback;
    }

    private function noteModel(Client $client, array $row): ClientNote
    {
        $note = new ClientNote([
            'client_id' => $client->id,
            'added_by' => null,
            'author_name' => strip_tags($client->name),
            'note' => $row['text'],
        ]);
        $note->id = $row['id'];
        $note->created_at = Carbon::parse($row['at']);
        $note->exists = true;

        return $note;
    }
}
