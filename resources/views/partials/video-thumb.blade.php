{{--
    Thumbnail for a video post in list / grid views.

    - With 'vtSrc' (the uploaded cover image): shows that image (+ a small play badge).
    - Without it, or if the image fails to load: shows a dark "Video" placeholder.

    Deliberately NOT a <video> element: even with preload="metadata" the browser downloads the
    start of every full video file (20-70 MB each) just to paint a preview, and a Posts page with
    ~15 video posts pulled tens of MB (and held ~15 connections open) on every load.

    Usage (card = fills its sized parent, thumb = small square thumbnail; vtSrc is optional):
      include 'partials.video-thumb' with ['vtVariant' => 'card', 'vtSrc' => $post->thumbnail_url]
      include 'partials.video-thumb' with ['vtVariant' => 'thumb', 'vtClass' => 'w-16 h-16 rounded-lg', 'vtSrc' => $post->thumbnail_url]

    Styling is inline on purpose: public/build is committed, so new Tailwind classes would need an asset rebuild.
--}}
@php
    $vtVariant = $vtVariant ?? 'card';
    $vtClass   = $vtClass ?? '';
    $vtSrc     = $vtSrc ?? null;
    $vtBg      = 'background:linear-gradient(135deg,#374151 0%,#111827 100%);color:#fff;';
    // If the cover image can't be loaded, drop the image layers so the placeholder underneath shows.
    $vtOnError = "this.parentNode.querySelectorAll('[data-vt-layer]').forEach(function(e){e.remove();});";
@endphp
@if($vtVariant === 'thumb')
<div class="{{ $vtClass }} flex-shrink-0" role="img" aria-label="Video post"
     style="{{ $vtBg }}position:relative;overflow:hidden;display:flex;align-items:center;justify-content:center;">
    <svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor" style="margin-left:2px;opacity:.92;"><path d="M8 5v14l11-7z"/></svg>
    @if($vtSrc)
    <img data-vt-layer src="{{ $vtSrc }}" alt="" loading="lazy" decoding="async" onerror="{{ $vtOnError }}"
         style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;background:#111827;">
    <span data-vt-layer aria-hidden="true"
          style="position:absolute;right:4px;bottom:4px;width:18px;height:18px;border-radius:9999px;background:rgba(0,0,0,.6);display:flex;align-items:center;justify-content:center;pointer-events:none;">
        <svg width="10" height="10" viewBox="0 0 24 24" fill="#fff" style="margin-left:1px;"><path d="M8 5v14l11-7z"/></svg>
    </span>
    @endif
</div>
@else
<div role="img" aria-label="Video post"
     style="{{ $vtBg }}position:relative;overflow:hidden;width:100%;height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;">
    <div data-vt-play style="width:56px;height:56px;border-radius:9999px;background:rgba(255,255,255,.14);border:2px solid rgba(255,255,255,.35);display:flex;align-items:center;justify-content:center;transition:transform .15s ease;">
        <svg width="26" height="26" viewBox="0 0 24 24" fill="currentColor" style="margin-left:3px;"><path d="M8 5v14l11-7z"/></svg>
    </div>
    <span style="margin-top:8px;font-size:12px;font-weight:500;letter-spacing:.04em;opacity:.8;">Video</span>
    @if($vtSrc)
    {{-- Blurred copy fills the card; the sharp, uncropped cover (e.g. a 9:16 image) sits on top of it. --}}
    <div data-vt-layer aria-hidden="true" style="position:absolute;inset:0;background:#111827;"></div>
    <img data-vt-layer src="{{ $vtSrc }}" alt="" aria-hidden="true" loading="lazy" decoding="async"
         style="position:absolute;inset:-24px;width:calc(100% + 48px);height:calc(100% + 48px);object-fit:cover;filter:blur(18px) brightness(.55);">
    <img data-vt-layer src="{{ $vtSrc }}" alt="" loading="lazy" decoding="async" onerror="{{ $vtOnError }}"
         style="position:absolute;inset:0;width:100%;height:100%;object-fit:contain;">
    {{-- centred play button on top of the cover, so it is obvious the card can be played --}}
    <span data-vt-layer aria-hidden="true" style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;pointer-events:none;">
        <span data-vt-play style="width:52px;height:52px;border-radius:9999px;background:rgba(0,0,0,.55);border:2px solid rgba(255,255,255,.9);display:flex;align-items:center;justify-content:center;transition:transform .15s ease;">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="#fff" style="margin-left:3px;"><path d="M8 5v14l11-7z"/></svg>
        </span>
    </span>
    @endif
</div>
@endif
