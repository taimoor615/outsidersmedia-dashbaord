<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\Client;
use App\Models\PostMedia;
use App\Notifications\PostActivityNotification;
use App\Services\ThumbnailOptimizer;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PostController extends Controller
{
    /**
     * Validation for the optional video thumbnail (cover image):
     * JPG / PNG / WebP, max 5 MB, at least 300 x 300 px. Recommended: 1080 x 1920 px (9:16).
     * Big uploads are shrunk on the server (see ThumbnailOptimizer), so the limit only guards the upload itself.
     */
    private const THUMBNAIL_RULES = [
        'bail', 'nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=300,min_height=300',
    ];

    public function index(Request $request)
    {
        $query = Post::with(['client', 'creator', 'media', 'feedback']);

        // Filter by status
        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        // Filter by client
        if ($request->filled('client_id')) {
            $query->where('client_id', $request->client_id);
        }

        // Date filter: last 5 days, last week, this month
        if ($request->filled('date_filter') && $request->date_filter !== 'all') {
            $now = now();
            match ($request->date_filter) {
                'last_5_days' => $query->where('created_at', '>=', $now->copy()->subDays(5)),
                'last_week' => $query->where('created_at', '>=', $now->copy()->subWeek()),
                'this_month' => $query->whereMonth('created_at', $now->month)->whereYear('created_at', $now->year),
                default => null,
            };
        }

        // Search
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('facebook_message', 'like', "%{$search}%")
                    ->orWhere('instagram_message', 'like', "%{$search}%")
                    ->orWhere('caption', 'like', "%{$search}%");
            });
        }

        // Sort: by client name, created_at, scheduled_at; order asc/desc
        $sortBy = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');
        if (!in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'desc';
        }
        if ($sortBy === 'client') {
            $query->join('clients', 'posts.client_id', '=', 'clients.id')
                ->whereNull('clients.deleted_at')
                ->orderBy('clients.name', $sortOrder)
                ->select('posts.*');
        } else {
            $sortColumn = in_array($sortBy, ['created_at', 'scheduled_at']) ? $sortBy : 'created_at';
            $query->orderBy($sortColumn, $sortOrder);
        }

        // 21 per page = 7 full rows in the 3-column grid (no half-empty last row)
        $posts = $query->paginate(21)->withQueryString();
        $clients = Client::where('status', 'active')->orderBy('name')->get();

        return view('posts.index', compact('posts', 'clients'));
    }

    public function create()
    {
        $clients = Client::active()->orderBy('name')->get();
        $networkLabelToValue = [
            'Facebook' => 'facebook',
            'Instagram' => 'instagram',
            'LinkedIn' => 'linkedin',
            'Twitter/X' => 'twitter',
            'TikTok' => 'tiktok',
            'YouTube' => 'youtube',
            'Google Business' => 'google',
        ];
        $clientNetworks = $clients->keyBy('id')->map(fn ($c) => array_values(array_filter(
            array_map(fn ($n) => $networkLabelToValue[$n] ?? null, $c->networks ?? [])
        )));
        return view('posts.create', compact('clients', 'clientNetworks'));
    }

    public function store(Request $request)
    {
        // --- DEBUGGING START ---
    // if ($request->hasFile('media')) {
    //     foreach ($request->file('media') as $file) {
    //         if (!$file->isValid()) {
    //             dd([
    //                 'File Error Code' => $file->getError(),
    //                 'Error Message' => $file->getErrorMessage(),
    //                 'post_max_size' => ini_get('post_max_size'),
    //                 'upload_max_filesize' => ini_get('upload_max_filesize'),
    //             ]);
    //         }
    //     }
    // }
    // --- DEBUGGING END ---
        $postType = $request->input('post_type');

        $validated = $request->validate([
            'client_id'         => 'required|exists:clients,id',
            'post_type'         => 'required|in:standard,carousel,video',
            'caption'           => 'nullable|string|max:5000',
            'webpage_url'       => 'nullable|url|max:500',
            'facebook_message'  => 'nullable|string|max:63206',
            'instagram_message' => 'nullable|string|max:2200',
            'linkedin_message'  => 'nullable|string|max:3000',
            'twitter_message'   => 'nullable|string|max:280',
            'tiktok_message'    => 'nullable|string|max:2200',
            'youtube_message'   => 'nullable|string|max:5000',
            'google_post_type'  => 'nullable|in:whats_new,offer,event',
            'google_title'      => 'nullable|string|max:300',
            'google_button'     => 'nullable|in:none,book,order,buy,learn_more,sign_up',
            'google_button_link'=> 'nullable|url|max:500',
            'platforms'         => 'required|array|min:1',
            'platforms.*'       => 'required|string|in:facebook,instagram,linkedin,twitter,tiktok,youtube,google',
            'scheduled_at'      => 'nullable|date|after_or_equal:today',
            'media'             => [
                // a video post without a video makes no sense (and happens when a rejected file was cleared and the form re-sent)
                $postType === 'video' ? 'required' : 'nullable', 'array',
                $postType === 'carousel' ? 'min:2' : 'min:1',
                $postType === 'carousel' ? 'max:10' : 'max:1',
            ],
            'media.*'           => [
                'bail', 'required', 'file',
                $postType === 'video' ? 'max:102400' : 'max:10240',
                $postType === 'video'
                    ? 'mimes:mp4,mov'
                    : 'mimes:jpg,jpeg,png,gif,webp',
            ],
            // Optional cover image, only used for video posts (see storeThumbnail()).
            'thumbnail'         => self::THUMBNAIL_RULES,
        ], [
            'thumbnail.mimes'      => 'Thumbnail must be a JPG, PNG, or WebP image.',
            'thumbnail.max'        => 'Thumbnail must be 5 MB or smaller.',
            'thumbnail.dimensions' => 'Thumbnail must be at least 300 × 300 px (recommended 1080 × 1920 px).',
            'client_id.required' => 'Please choose a client.',
            'platforms.required' => 'Please choose at least one platform.',
            'platforms.min'   => 'Please choose at least one platform.',
            'platforms.*.in'  => 'One or more selected platforms are invalid.',
            'media.required'  => 'Please choose a video file for this post.',
            'media.min'       => $postType === 'carousel' ? 'Carousel posts require at least 2 images.' : 'Please upload a file.',
            'media.max'       => $postType === 'carousel' ? 'Carousel posts allow a maximum of 10 images.' : 'Only one file is allowed for this post type.',
            'media.*.max'     => $postType === 'video' ? 'Video must be 100 MB or smaller.' : 'Images must be 10 MB or smaller.',
            'media.*.mimes'   => $postType === 'video' ? 'Video must be an MP4 or MOV file.' : 'Images must be JPG, PNG, GIF, or WebP.',
            'media.*.uploaded' => 'The file could not be uploaded. The connection may have dropped, or the file is too large for the server. Please try again.',
            'scheduled_at.after_or_equal' => 'Schedule date cannot be in the past.',
        ]);

        // Verify client exists and is active (defence against inspect-element bypass)
        $client = \App\Models\Client::where('id', $validated['client_id'])->where('status', 'active')->first();
        if (!$client) {
            throw ValidationException::withMessages(['client_id' => 'The selected client is inactive or does not exist.']);
        }

        // Require at least one platform message
        $messageFields = ['facebook_message','instagram_message','linkedin_message','twitter_message','tiktok_message','youtube_message'];
        $hasMessage = collect($messageFields)->contains(fn($f) => !empty($request->input($f)));
        if (!$hasMessage) {
            throw ValidationException::withMessages(['facebook_message' => 'Please enter a caption for at least one platform.']);
        }

        $validated['created_by'] = auth()->id();
        $validated['status'] = 'draft';

        // The thumbnail is stored separately (not a mass-assignable column).
        $thumbnail = $request->file('thumbnail');
        unset($validated['thumbnail']);

        // dd($validated);
        // exit;

        $post = Post::create($validated);

        // Handle media uploads
        if ($request->hasFile('media')) {
            $this->handleMediaUploads($post, $request->file('media'));
        }

        // Optional cover image: video posts only (silently ignored for other types)
        if ($post->post_type === 'video' && $thumbnail) {
            $this->storeThumbnail($post, $thumbnail);
        }


        // The post forms submit through XHR (upload progress). Tell the page where to go; the success
        // banner is flashed so the post page shows it, exactly like the normal redirect does.
        if ($request->expectsJson()) {
            session()->flash('success', 'Post created successfully');
            return response()->json(['redirect' => route('posts.show', $post)]);
        }

        return redirect()
            ->route('posts.show', $post)
            ->with('success', 'Post created successfully');
    }

    public function show(Post $post)
    {
        $post->load(['client', 'creator', 'media', 'feedback.user']);
        return view('posts.show', compact('post'));
    }

    public function edit(Post $post)
    {
        if (!$post->canEdit()) {
            return redirect()
                ->route('posts.show', $post)
                ->with('error', 'This post cannot be edited in its current state');
        }

        $clients = Client::active()->orderBy('name')->get();
        $networkLabelToValue = [
            'Facebook' => 'facebook', 'Instagram' => 'instagram', 'LinkedIn' => 'linkedin',
            'Twitter/X' => 'twitter', 'TikTok' => 'tiktok', 'YouTube' => 'youtube', 'Google Business' => 'google',
        ];
        $allowedPlatforms = array_values(array_filter(
            array_map(fn ($n) => $networkLabelToValue[$n] ?? null, $post->client->networks ?? [])
        ));
        if (empty($allowedPlatforms)) {
            $allowedPlatforms = ['facebook', 'instagram', 'tiktok', 'youtube', 'google'];
        }
        return view('posts.edit', compact('post', 'clients', 'allowedPlatforms'));
    }

    public function update(Request $request, Post $post)
    {
        if (!$post->canEdit()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'This post cannot be edited in its current state.'], 403);
            }

            return redirect()
                ->route('posts.show', $post)
                ->with('error', 'This post cannot be edited');
        }

        // The edit form shows the post type read-only: a post keeps the type it was created with. Locking it
        // here also guarantees the replace-on-upload rule below can't be triggered by a request claiming another type.
        $request->merge(['post_type' => $post->post_type]);
        $postType = $post->post_type;

        $validated = $request->validate([
            'client_id'         => 'required|exists:clients,id',
            'post_type'         => 'required|in:standard,carousel,video',
            'caption'           => 'nullable|string|max:5000',
            'webpage_url'       => 'nullable|url|max:500',
            'facebook_message'  => 'nullable|string|max:63206',
            'instagram_message' => 'nullable|string|max:2200',
            'linkedin_message'  => 'nullable|string|max:3000',
            'twitter_message'   => 'nullable|string|max:280',
            'tiktok_message'    => 'nullable|string|max:2200',
            'youtube_message'   => 'nullable|string|max:5000',
            'platforms'         => 'required|array|min:1',
            'platforms.*'       => 'required|string|in:facebook,instagram,linkedin,twitter,tiktok,youtube,google',
            'scheduled_at'      => 'nullable|date',
            // Google Business Profile fields
            'google_post_type'  => 'nullable|in:whats_new,offer,event',
            'google_title'      => 'nullable|string|max:300',
            'google_button'     => 'nullable|in:none,book,order,buy,learn_more,sign_up',
            'google_button_link'=> 'nullable|url|max:500',
            'offer_code'        => 'nullable|string|max:100',
            'offer_link'        => 'nullable|url|max:500',
            'offer_terms'       => 'nullable|string|max:2000',
            'offer_start_date'  => 'nullable|date',
            'offer_end_date'    => 'nullable|date|after_or_equal:offer_start_date',
            'offer_start_time'  => 'nullable|string|max:10',
            'offer_end_time'    => 'nullable|string|max:10',
            'event_start_date'  => 'nullable|date',
            'event_end_date'    => 'nullable|date|after_or_equal:event_start_date',
            'event_start_time'  => 'nullable|string|max:10',
            'event_end_time'    => 'nullable|string|max:10',
            // new files only: video / standard posts hold exactly one file (a new upload replaces it), carousels add up to 10
            'media'             => ['nullable', 'array', $postType === 'carousel' ? 'max:10' : 'max:1'],
            'media.*'           => [
                'bail', 'nullable', 'file',
                $postType === 'video' ? 'max:102400' : 'max:10240',
                $postType === 'video'
                    ? 'mimes:mp4,mov'
                    : 'mimes:jpg,jpeg,png,gif,webp',
            ],
            // Optional cover image for video posts + "remove current thumbnail" flag
            'thumbnail'         => self::THUMBNAIL_RULES,
            'remove_thumbnail'  => 'nullable|boolean',
        ], [
            'thumbnail.mimes'      => 'Thumbnail must be a JPG, PNG, or WebP image.',
            'thumbnail.max'        => 'Thumbnail must be 5 MB or smaller.',
            'thumbnail.dimensions' => 'Thumbnail must be at least 300 × 300 px (recommended 1080 × 1920 px).',
            'platforms.required' => 'Please choose at least one platform.',
            'platforms.min'  => 'Please choose at least one platform.',
            'platforms.*.in' => 'One or more selected platforms are invalid.',
            'media.max'      => $postType === 'carousel' ? 'You can add up to 10 images at a time.' : 'Only one file is allowed for this post type.',
            'media.*.max'    => $postType === 'video' ? 'Video must be 100 MB or smaller.' : 'Images must be 10 MB or smaller.',
            'media.*.mimes'  => $postType === 'video' ? 'Video must be an MP4 or MOV file.' : 'Images must be JPG, PNG, GIF, or WebP.',
            'media.*.uploaded' => 'The file could not be uploaded. The connection may have dropped, or the file is too large for the server. Please try again.',
        ]);

        $thumbnail = $request->file('thumbnail');
        unset($validated['thumbnail'], $validated['remove_thumbnail']);

        $post->update($validated);

        // Handle new media uploads. Video and standard (single image) posts hold exactly one file, so a new upload
        // REPLACES the current one (the old file is deleted); a carousel keeps adding images.
        if ($request->hasFile('media')) {
            $this->handleMediaUploads($post, $request->file('media'), $post->post_type !== 'carousel');
        }

        // Cover image (video posts only): a new upload replaces the old one,
        // otherwise "remove" clears it. Non-video posts never keep a thumbnail.
        if ($post->post_type !== 'video') {
            $this->clearThumbnail($post);
        } elseif ($thumbnail) {
            $this->storeThumbnail($post, $thumbnail);
        } elseif ($request->boolean('remove_thumbnail')) {
            $this->clearThumbnail($post);
        }

        if ($request->expectsJson()) {
            session()->flash('success', 'Post updated successfully');
            return response()->json(['redirect' => route('posts.show', $post)]);
        }

        return redirect()
            ->route('posts.show', $post)
            ->with('success', 'Post updated successfully');
    }

    public function destroy(Post $post)
    {
        // Only admins can delete
        if (!auth()->user()->isAdmin()) {
            abort(403, 'Only administrators can delete posts');
        }

        if (!$post->canDelete()) {
            return redirect()
                ->route('posts.index')
                ->with('error', 'This post cannot be deleted in its current state');
        }

        // Delete media files (they live on the "public" disk under storage/app/public,
        // NOT under public_path() - the old unlink(public_path(...)) never matched anything)
        foreach ($post->media as $media) {
            Storage::disk('public')->delete($media->file_path);
        }

        $this->clearThumbnail($post);

        $post->delete();

        return redirect()
            ->route('posts.index')
            ->with('success', 'Post deleted successfully');
    }

    /**
     * Team submits post to client for review (not admin). Client will approve or request changes.
     */
    public function submitForApproval(Post $post)
    {
        if ($post->status !== 'draft') {
            return back()->with('error', 'Only draft posts can be submitted to client.');
        }

        $post->update([
            'status' => 'pending_client',
            'approval_status' => 'pending',
        ]);

        return redirect()
            ->route('posts.show', $post)
            ->with('success', 'Post sent to client for review. Client can approve or request changes.');
    }

    /**
     * Team resubmits post to client after implementing changes. Admin is not involved.
     */
    public function resubmitToClient(Post $post)
    {
        if ($post->status !== 'changes_requested') {
            return back()->with('error', 'Only posts with changes requested can be resubmitted.');
        }

        $post->update([
            'status' => 'pending_client',
            'approval_status' => 'pending',
        ]);

        return redirect()
            ->route('posts.show', $post)
            ->with('success', 'Post resubmitted to client for review.');
    }

    /**
     * Approve post – admin only. Sets status to approved so admin can then schedule.
     */
    public function approve(Post $post)
    {
        if (!auth()->user()->isAdmin()) {
            abort(403, 'Only administrators can approve posts.');
        }

        // Demo Mode: the public demo's posts never move toward publishing
        if ($post->isDemo()) {
            return back()->with('error', "Demo posts can't be approved, scheduled or published.");
        }

        if ($post->status !== 'pending_approval') {
            return back()->with('error', 'Only posts pending approval can be approved.');
        }

        $post->update([
            'status' => 'approved',
            'approval_status' => 'approved',
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);

        if ($post->creator) {
            $post->creator->notify(new PostActivityNotification(
                $post,
                'admin_approved',
                'Admin approved your post for ' . ($post->client?->name ?? 'Unknown Client') . '. You can schedule it from the post page.'
            ));
        }

        return back()->with('success', 'Post approved. You can now schedule it for publishing.');
    }

    /**
     * Schedule an approved post for publishing at a specific date/time – admin only.
     */
    public function schedule(Request $request, Post $post)
    {
        if (!auth()->user()->isAdmin()) {
            abort(403, 'Only administrators can schedule posts.');
        }

        // Demo Mode: the public demo's posts never move toward publishing
        if ($post->isDemo()) {
            return back()->with('error', "Demo posts can't be approved, scheduled or published.");
        }

        if ($post->status !== 'approved') {
            return back()->with('error', 'Only approved posts can be scheduled.');
        }

        $validated = $request->validate([
            'scheduled_at' => 'required|date|after:now',
        ], [
            'scheduled_at.after' => 'Scheduled time must be in the future.',
        ]);

        $post->update([
            'scheduled_at' => $validated['scheduled_at'],
            'status' => 'scheduled',
        ]);

        if ($post->creator) {
            $post->creator->notify(new PostActivityNotification(
                $post,
                'admin_scheduled',
                'Post for ' . ($post->client?->name ?? 'Unknown Client') . ' is scheduled for ' . \Carbon\Carbon::parse($validated['scheduled_at'])->format('M d, Y g:i A')
            ));
        }

        return back()->with('success', 'Post scheduled for ' . \Carbon\Carbon::parse($validated['scheduled_at'])->format('M d, Y g:i A'));
    }

    /**
     * Admin can return a post to client for re-review (e.g. needs client sign-off again).
     */
    public function returnToClient(Request $request, Post $post)
    {
        if (!auth()->user()->isAdmin()) {
            abort(403, 'Only administrators can return posts to client.');
        }

        // Demo Mode: the public demo's posts stay exactly as the team left them
        if ($post->isDemo()) {
            return back()->with('error', "Demo posts can't be approved, scheduled or published.");
        }

        $request->validate([
            'feedback' => 'nullable|string',
        ]);

        if ($post->status !== 'pending_approval') {
            return back()->with('error', 'Only posts pending admin approval can be returned to client.');
        }

        $post->update([
            'status' => 'pending_client',
            'approval_status' => 'pending',
        ]);

        if ($request->filled('feedback')) {
            $post->feedback()->create([
                'user_id' => auth()->id(),
                'feedback' => $request->feedback,
                'action' => 'request_changes',
            ]);
        }

        return back()->with('success', 'Post returned to client for review.');
    }

    /**
     * Store uploaded media for a post and return the PostMedia records that were created.
     *
     * $replaceExisting (edit page, single-file post types): the files the post had before are deleted from disk
     * and the database, but only AFTER at least one new file is safely stored and recorded - a failed upload can
     * never leave the post without its media.
     */
    protected function handleMediaUploads(Post $post, array $files, bool $replaceExisting = false): array
    {
        // snapshot taken before anything new is added
        $previous = $replaceExisting ? $post->media()->get() : collect();
        $created  = [];

        // new files go AFTER what the post already has (carousel "add more"); a brand-new post or a replace starts at 0
        $firstOrder = ($replaceExisting || !$post->media()->exists())
            ? 0
            : (int) PostMedia::where('post_id', $post->id)->max('order') + 1;

        foreach ($files as $index => $file) {

            // 1. SAFETY CHECK: Stop if file failed to upload
            if (!$file->isValid()) {
                continue;
            }

            // 2. Define path (e.g., public/uploads/posts/15)
            $folder = 'uploads/posts/' . $post->id;

            // 3. Store file using Laravel Storage (auto-generates unique name)
            // ensure you ran: php artisan storage:link
            $path = $file->store($folder, 'public');

            // 4. Create Database Record
            $created[] = $post->media()->create([
                'type'      => str_starts_with($file->getMimeType(), 'video') ? 'video' : 'image',
                'file_path' => $path, // Saves as "uploads/posts/1/filename.jpg"
                'file_name' => basename($path),
                'file_size' => round($file->getSize() / 1024), // KB
                'mime_type' => $file->getMimeType(),
                'order'     => $firstOrder + $index,
            ]);
        }

        // 5. Replace: the new file is in place, now remove the old one(s)
        if ($created) {
            foreach ($previous as $old) {
                Storage::disk('public')->delete($old->file_path);
                $old->delete();
            }
        }

        return $created;
    }

    /**
     * Save the optional video cover image on the public disk and point the post at it.
     * The previous file (if any) is removed only after the new one is stored.
     */
    protected function storeThumbnail(Post $post, UploadedFile $file): void
    {
        if (!$file->isValid()) {
            return;
        }

        $old = $post->thumbnail_path;
        $dir = 'uploads/posts/' . $post->id;

        // Shrink big uploads (best effort). If that isn't possible, the original file is stored as-is.
        $path = null;
        $optimized = app(ThumbnailOptimizer::class)->optimize($file);
        if ($optimized) {
            $candidate = $dir . '/' . Str::random(40) . '.' . $optimized['extension'];
            if (Storage::disk('public')->put($candidate, $optimized['contents'])) {
                $path = $candidate;
            }
        }
        $path = $path ?: $file->store($dir, 'public');

        if (!$path) {
            return;
        }

        $post->forceFill(['thumbnail_path' => $path])->save();

        if ($old && $old !== $path) {
            Storage::disk('public')->delete($old);
        }
    }

    /** Remove the cover image file and clear the column (no-op when none is set). */
    protected function clearThumbnail(Post $post): void
    {
        if (!$post->thumbnail_path) {
            return;
        }

        Storage::disk('public')->delete($post->thumbnail_path);
        $post->forceFill(['thumbnail_path' => null])->save();
    }

    public function deleteMedia(PostMedia $media)
    {
        $post = $media->post;

        if (!$post->canEdit()) {
            return back()->with('error', 'Cannot delete media from this post');
        }

        Storage::disk('public')->delete($media->file_path);

        $media->delete();

        return back()->with('success', 'Media deleted successfully');
    }
}
