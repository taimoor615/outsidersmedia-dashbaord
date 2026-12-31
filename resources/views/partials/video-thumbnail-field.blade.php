{{--
    Optional "Video Thumbnail" (cover image) upload, shown inside the VIDEO section of the
    post create / edit forms. Posted as `thumbnail`; on edit also `remove_thumbnail`.

    Params:
      vtfCurrentUrl  string|null  current thumbnail URL (edit page), null on create
      vtfGuard       bool         create page only: disable the input unless the form's postType is 'video'

    Rules (mirrored server-side in PostController::THUMBNAIL_RULES):
      JPG / PNG / WebP, max 5 MB, at least 300 x 300 px. Recommended 1080 x 1920 px (9:16).
      The server shrinks big uploads automatically (App\Services\ThumbnailOptimizer).
--}}
@php
    $vtfCurrentUrl = $vtfCurrentUrl ?? null;
    $vtfGuard      = $vtfGuard ?? false;
@endphp

<div class="mt-8"
     x-data="thumbnailField({{ $vtfCurrentUrl ? 'true' : 'false' }})"
     @dragover.prevent="dragging = true"
     @dragleave="dragging = false"
     @drop.prevent="dragging = false; pick($event.dataTransfer.files[0])">

    <label class="block text-sm font-semibold text-gray-700 mb-1">
        Video Thumbnail
        <span class="text-sm font-normal text-gray-500 ml-1">Optional</span>
    </label>
    <p class="text-sm text-gray-500 mb-3">
        Cover image for this video, used in the Posts list, the dashboards and as the video cover for the client.
        If you skip it, a placeholder is shown instead.
    </p>

    <!-- Dimension badges -->
    <div class="flex flex-wrap gap-2 mb-4">
        <span class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-purple-50 text-purple-700 text-xs font-semibold rounded-lg border border-purple-200">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4"/></svg>
            1080 × 1920 px (9:16, same shape as the video)
        </span>
        <span class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-purple-50 text-purple-700 text-xs font-medium rounded-lg border border-purple-200">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
            JPG · PNG · WebP
        </span>
        <span class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-purple-50 text-purple-700 text-xs font-medium rounded-lg border border-purple-200">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"/></svg>
            Max 5 MB (optimized automatically) · min 300 × 300 px
        </span>
    </div>

    <input type="file" name="thumbnail" x-ref="input" accept="image/jpeg,image/png,image/webp" hidden
           @change="pick($event.target.files[0])"
           @if($vtfGuard) :disabled="postType !== 'video'" @endif>
    @if($vtfCurrentUrl)
    {{-- Sent only while the user has chosen "Remove" on the current thumbnail --}}
    <input type="hidden" name="remove_thumbnail" value="1" :disabled="!removing">
    @endif

    @if($vtfCurrentUrl)
    <!-- Current thumbnail (edit page) -->
    <div x-show="!file && !removing" class="flex flex-wrap items-center gap-4 p-4 bg-purple-50 border border-purple-200 rounded-xl">
        <img src="{{ $vtfCurrentUrl }}" alt="Current thumbnail"
             style="width:54px;height:96px;object-fit:cover;border-radius:8px;flex-shrink:0;background:#111827;">
        <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-gray-900">Current thumbnail</p>
            <p class="text-xs text-gray-500 mt-0.5">Choose a new image to replace it, or remove it to show the placeholder.</p>
        </div>
        <button type="button" @click="$refs.input.click()"
                class="px-3 py-2 bg-purple-100 hover:bg-purple-200 text-purple-700 text-sm font-medium rounded-lg transition-colors flex-shrink-0">
            Replace
        </button>
        <button type="button" @click="removing = true"
                class="flex items-center gap-1.5 px-3 py-2 bg-red-100 hover:bg-red-200 text-red-700 text-sm font-medium rounded-lg transition-colors flex-shrink-0">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            Remove
        </button>
    </div>
    <div x-show="removing && !file" class="flex flex-wrap items-center justify-between gap-3 p-4 mb-3 bg-red-50 border border-red-200 rounded-xl" style="display:none;">
        <p class="text-sm text-red-700">The current thumbnail will be removed when you save. A placeholder will be shown instead.</p>
        <button type="button" @click="removing = false"
                class="px-3 py-2 bg-white hover:bg-gray-50 text-gray-700 text-sm font-medium rounded-lg border border-gray-300 transition-colors flex-shrink-0">
            Undo
        </button>
    </div>
    @endif

    <!-- Drop zone -->
    <div x-show="!file && (!hasCurrent || removing)"
         @click="$refs.input.click()"
         :class="dragging ? 'border-purple-500 bg-purple-50' : 'border-gray-300 hover:border-purple-400 hover:bg-gray-50'"
         class="border-2 border-dashed rounded-xl p-6 text-center cursor-pointer transition-all">
        <svg class="w-10 h-10 mx-auto mb-2 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
        <p class="text-base font-semibold text-gray-700 mb-1">Drop a thumbnail image here</p>
        <p class="text-sm text-gray-500">or <span class="text-purple-600 font-medium">click to browse</span></p>
        <p class="text-xs text-gray-400 mt-2">JPG · PNG · WebP · Max 5 MB</p>
    </div>

    <!-- Newly chosen image preview -->
    <div x-show="file" class="flex flex-wrap items-center gap-4 p-4 bg-purple-50 border border-purple-200 rounded-xl" style="display:none;">
        <img :src="file && file.preview" alt="Thumbnail preview"
             style="width:54px;height:96px;object-fit:cover;border-radius:8px;flex-shrink:0;background:#111827;">
        <div class="flex-1 min-w-0">
            <p class="text-sm font-semibold text-gray-900 truncate" x-text="file && file.name"></p>
            <p class="text-xs text-gray-500 mt-0.5" x-text="file && (file.size + ' · ' + file.dims)"></p>
            <p x-show="hasCurrent" class="text-xs text-purple-700 mt-0.5">This will replace the current thumbnail when you save.</p>
        </div>
        <button type="button" @click="clear()"
                class="flex items-center gap-1.5 px-3 py-2 bg-red-100 hover:bg-red-200 text-red-700 text-sm font-medium rounded-lg transition-colors flex-shrink-0">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            Remove
        </button>
    </div>

    <p x-show="error" x-text="error" class="mt-2 text-sm text-red-600" style="display:none;"></p>
    @error('thumbnail')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
    <p data-error-for="thumbnail" role="alert" style="display:none;margin-top:8px;padding:10px 12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:14px;"></p>
</div>

@once
<script>
/* Alpine component for the optional video thumbnail field (see partials/video-thumbnail-field). */
function thumbnailField(hasCurrent) {
    return {
        dragging: false,
        file: null,            // newly chosen image: { name, size, dims, preview }
        error: '',
        hasCurrent: hasCurrent,
        removing: false,       // edit page: user chose to remove the current thumbnail

        fmt(b) {
            return b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB';
        },
        resetInput() {
            this.$refs.input.files = new DataTransfer().files;
        },
        fail(msg) {
            this.error = msg;
            this.file = null;
            this.resetInput();
        },
        clear() {
            this.error = '';
            this.file = null;
            this.resetInput();
        },
        pick(f) {
            this.error = '';
            if (!f) return;

            if (!['image/jpeg', 'image/png', 'image/webp'].includes(f.type)) {
                return this.fail('Thumbnail must be a JPG, PNG or WebP image.');
            }
            if (f.size > 5 * 1024 * 1024) {
                return this.fail('Thumbnail must be 5 MB or smaller (this one is ' + this.fmt(f.size) + ').');
            }

            const url = URL.createObjectURL(f);
            const img = new Image();
            img.onload = () => {
                if (img.naturalWidth < 300 || img.naturalHeight < 300) {
                    URL.revokeObjectURL(url);
                    return this.fail('Thumbnail is too small (' + img.naturalWidth + ' × ' + img.naturalHeight + ' px). Minimum is 300 × 300 px; recommended 1080 × 1920 px.');
                }
                const dt = new DataTransfer();
                dt.items.add(f);
                this.$refs.input.files = dt.files;
                this.file = { name: f.name, size: this.fmt(f.size), dims: img.naturalWidth + ' × ' + img.naturalHeight + ' px', preview: url };
                this.removing = false;
            };
            img.onerror = () => {
                URL.revokeObjectURL(url);
                this.fail('This file could not be read as an image. Please choose another one.');
            };
            img.src = url;
        }
    };
}
</script>
@endonce
