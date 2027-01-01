<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ClientWelcome;
use App\Mail\NewClientNotification;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClientController extends Controller
{
    /**
     * Display a listing of clients (with search and filter by team member)
     */
    public function index(Request $request)
    {
        $query = Client::with('creator');

        // Search: name or email
        if ($request->filled('search')) {
            $term = $request->search;
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%");
            });
        }

        // Filter by team member (created_by)
        if ($request->filled('created_by')) {
            $query->where('created_by', $request->created_by);
        }

        // Sort: default by created_at desc
        $sortBy = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');
        if (!in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'desc';
        }
        if ($sortBy === 'name') {
            $query->orderBy('name', $sortOrder);
        } else {
            $query->orderBy('created_at', $sortOrder);
        }

        $clients = $query->paginate(12)->withQueryString();
        $teamMembers = User::whereIn('role', ['admin', 'team'])->orderBy('name')->get(['id', 'name']);

        return view('admin.clients.index', compact('clients', 'teamMembers'));
    }

    /**
     * Show the form for creating a new client
     */
    public function create()
    {
        $timezones = timezone_identifiers_list();
        return view('admin.clients.create', compact('timezones'));
    }

    /**
     * Store a newly created client
     */
    public function store(Request $request)
    {
        // dd($request->all());
        $validated = $request->validate([
            'name'                       => 'required|string|min:2|max:255',
            'email'                      => ['required', 'email:rfc', 'max:254', Rule::unique('clients', 'email')->whereNull('deleted_at')],
            'website_url'                => 'nullable|url|max:500',
            'location'                   => 'nullable|string|max:500',
            'business_description'       => 'nullable|string|max:5000',
            'unique_value'               => 'nullable|string|max:5000',
            'target_audience'            => 'nullable|string|max:5000',
            'social_goals'               => 'nullable|array',
            'social_goals.*'             => 'string|max:100',
            'brand_tone'                 => 'nullable|array|max:3',
            'brand_tone.*'               => 'string|max:50',
            'content_types'              => 'nullable|array',
            'content_types.*'            => 'string|max:100',
            'content_to_avoid'           => 'nullable|string|max:5000',
            'preferred_cta'              => 'nullable|string|max:500',
            'share_third_party_content'  => 'nullable|boolean',
            'preferred_sources'          => 'nullable|string|max:2000',
            'keywords'                   => 'nullable|string|max:5000',
            'competitors'                => 'nullable|string|max:5000',
            'brand_assets_link'          => 'nullable|string|max:5000',
            'timezone'                   => ['required', 'string', 'in:' . implode(',', timezone_identifiers_list())],
            'posting_days'               => 'nullable|array',
            'posting_days.*'             => 'string|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday',
            'posting_times'              => 'nullable|array',
            'needs_approval'             => 'nullable|boolean',
            'approval_emails'            => 'nullable|string|max:1000',
            'additional_notes'           => 'nullable|string|max:5000',
            'plan_type'                  => 'required|in:starter,business,scale',
            'networks'                   => 'nullable|array',
            'networks.*'                 => 'string|in:Facebook,Instagram,LinkedIn,Twitter/X,TikTok,YouTube,Google Business',
            'network_links'              => 'nullable|array',
            'network_links.*'            => 'nullable|url|max:500',
        ]);

        // Set posts per month based on plan
        $postsPerMonth = [
            'starter' => 8,
            'business' => 12,
            'scale' => 16,
        ];
        $validated['posts_per_month'] = $postsPerMonth[$validated['plan_type']];

        // Remove empty network links
        if (!empty($validated['network_links'])) {
            $validated['network_links'] = array_filter($validated['network_links'], fn($v) => !empty($v));
        }

        // Set creator
        $validated['created_by'] = auth()->id();
        $validated['share_third_party_content'] = $request->input('share_third_party_content') === '1';
        $validated['needs_approval'] = $request->has('needs_approval');

        // Demo Mode (admin only): this client becomes the public, simulated demo at /demo.
        // Only written when switched on (the column defaults to off), so creating an ordinary client never
        // touches the column, which also keeps client creation working in the seconds before the migration runs.
        if ($request->boolean('is_demo')) {
            $this->guardDemoSwitchOn($request);
            $validated['is_demo'] = true;
        }

        $client = Client::create($validated);

        // The demo client has a dummy address and nobody needs an alert about it: no emails at all
        if (! $client->is_demo) {
            // Send welcome email to client
            try {
                Mail::to($client->email)->send(new ClientWelcome($client));
            } catch (\Exception $e) {
                // Non-fatal: log but don't block the redirect
                \Log::error('Client welcome email failed: ' . $e->getMessage());
            }

            // Notify all admins
            try {
                $admins = User::where('role', 'admin')->get();
                foreach ($admins as $admin) {
                    Mail::to($admin->email)->send(new NewClientNotification($client, auth()->user()));
                }
            } catch (\Exception $e) {
                \Log::error('Admin new-client notification email failed: ' . $e->getMessage());
            }
        }

        return redirect()
            ->route('clients.show', $client)
            ->with('success', "Client {$client->name} has been created successfully");
    }

    /**
     * Display the specified client
     */
    public function show(Client $client)
    {
        return view('admin.clients.show', compact('client'));
    }

    /**
     * Show the form for editing the specified client
     */
    public function edit(Client $client)
    {
        $timezones = timezone_identifiers_list();
        return view('admin.clients.edit', compact('client', 'timezones'));
    }

    /**
     * Update the specified client
     */
    public function update(Request $request, Client $client)
    {
        $validated = $request->validate([
            'name'                       => 'required|string|min:2|max:255',
            'email'                      => ['required', 'email:rfc', 'max:254', Rule::unique('clients', 'email')->ignore($client->id)->whereNull('deleted_at')],
            'website_url'                => 'nullable|url|max:500',
            'location'                   => 'nullable|string|max:500',
            'business_description'       => 'nullable|string|max:5000',
            'unique_value'               => 'nullable|string|max:5000',
            'target_audience'            => 'nullable|string|max:5000',
            'social_goals'               => 'nullable|array',
            'social_goals.*'             => 'string|max:100',
            'brand_tone'                 => 'nullable|array|max:3',
            'brand_tone.*'               => 'string|max:50',
            'content_types'              => 'nullable|array',
            'content_types.*'            => 'string|max:100',
            'content_to_avoid'           => 'nullable|string|max:5000',
            'preferred_cta'              => 'nullable|string|max:500',
            'share_third_party_content'  => 'nullable|boolean',
            'preferred_sources'          => 'nullable|string|max:2000',
            'keywords'                   => 'nullable|string|max:5000',
            'competitors'                => 'nullable|string|max:5000',
            'brand_assets_link'          => 'nullable|string|max:5000',
            'timezone'                   => ['required', 'string', 'in:' . implode(',', timezone_identifiers_list())],
            'posting_days'               => 'nullable|array',
            'posting_days.*'             => 'string|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday',
            'posting_times'              => 'nullable|array',
            'needs_approval'             => 'nullable|boolean',
            'approval_emails'            => 'nullable|string|max:1000',
            'additional_notes'           => 'nullable|string|max:5000',
            'plan_type'                  => 'required|in:starter,business,scale',
            'networks'                   => 'nullable|array',
            'networks.*'                 => 'string|in:Facebook,Instagram,LinkedIn,Twitter/X,TikTok,YouTube,Google Business',
            'network_links'              => 'nullable|array',
            'network_links.*'            => 'nullable|url|max:500',
            'status'                     => 'required|in:active,inactive,suspended',
        ]);

        // Update posts per month based on plan
        $postsPerMonth = [
            'starter' => 8,
            'business' => 12,
            'scale' => 16,
        ];
        $validated['posts_per_month'] = $postsPerMonth[$validated['plan_type']];

        // Remove empty network links
        if (!empty($validated['network_links'])) {
            $validated['network_links'] = array_filter($validated['network_links'], fn($v) => !empty($v));
        }

        $validated['share_third_party_content'] = $request->input('share_third_party_content') === '1';
        $validated['needs_approval'] = $request->has('needs_approval');

        // Demo Mode (admin only). Only admins' forms send the field; anything else leaves the flag alone.
        if ($request->has('is_demo')) {
            $wantsDemo = $request->boolean('is_demo');

            if ($wantsDemo !== (bool) $client->is_demo) {
                if ($wantsDemo) {
                    $this->guardDemoSwitchOn($request, $client);
                } elseif (! auth()->user()->isAdmin()) {
                    throw ValidationException::withMessages(['is_demo' => 'Only administrators can switch Demo Mode off.']);
                }

                $validated['is_demo'] = $wantsDemo;

                // The demo page prints the client's token in every form of a public page. Whichever way the
                // switch goes, the old token must stop working: a demo token must never become a live portal
                // key, and the token of a real client (mailed to them) must not stay valid for the public demo.
                $validated['share_token'] = Str::random(16);
            }
        }

        $client->update($validated);

        return redirect()
            ->route('clients.show', $client)
            ->with('success', "Client {$client->name} has been updated successfully");
    }

    /**
     * Remove the specified client
     */
    public function destroy(Client $client)
    {
        // Authorization check - only admins can delete
        if (!auth()->user()->isAdmin()) {
            abort(403, 'Unauthorized. Only administrators can delete clients.');
        }
        $name = $client->name;
        $client->delete();

        return redirect()
            ->route('clients.index')
            ->with('success', "Client {$name} has been deleted successfully");
    }

    /**
     * Update content mix for a client (AJAX-friendly, returns back with flash).
     */
    public function updateContentMix(Request $request, Client $client)
    {
        $validated = $request->validate([
            'content_mix'              => 'required|array',
            'content_mix.static'       => 'nullable|integer|min:0',
            'content_mix.carousel'     => 'nullable|integer|min:0',
            'content_mix.video'        => 'nullable|integer|min:0',
            'content_mix.stories'      => 'nullable|integer|min:0',
        ]);

        $client->update(['content_mix' => $validated['content_mix']]);

        return back()->with('success', 'Content mix updated.');
    }

    /**
     * Demo Mode may only be switched on by an admin, for one client at a time, and never for a client that
     * already has scheduled or published posts. Everything the demo shows is public at /demo (every post
     * except drafts, and every note), so an existing client that has any of that must be confirmed explicitly
     * (the edit form's "I understand" box); a brand-new client has nothing to expose.
     */
    private function guardDemoSwitchOn(Request $request, ?Client $client = null): void
    {
        if (! auth()->user()->isAdmin()) {
            throw ValidationException::withMessages(['is_demo' => 'Only administrators can switch Demo Mode on.']);
        }

        $otherDemoExists = Client::demo()
            ->when($client, fn ($query) => $query->where('id', '!=', $client->id))
            ->exists();

        if ($otherDemoExists) {
            throw ValidationException::withMessages(['is_demo' => 'Only one demo client is allowed. Switch Demo Mode off on the current demo client first.']);
        }

        if (! $client) {
            return;
        }

        if ($client->hasLivePosts()) {
            throw ValidationException::withMessages(['is_demo' => 'This client has scheduled or published posts, so it cannot become the public demo. Create a new client for the demo instead.']);
        }

        $posts = $client->posts()->where('status', '!=', 'draft')->count();
        $notes = $client->notes()->count();

        if ($posts + $notes > 0 && ! $request->boolean('confirm_public')) {
            throw ValidationException::withMessages(['is_demo' => "This client already has {$posts} post(s) sent to the client and {$notes} note(s). They would all become public at " . url('/demo') . '. Tick the confirmation box under Demo Mode to continue, or create a new client for the demo instead.']);
        }
    }

    /**
     * Toggle client status
     */
    public function toggleStatus(Client $client)
    {
        $newStatus = $client->status === 'active' ? 'inactive' : 'active';
        $client->update(['status' => $newStatus]);

        return redirect()
            ->route('clients.index')
            ->with('success', "Client {$client->name} is now {$newStatus}");
    }

}
