{{--
    Upload feedback for the post create / edit forms (any <form data-ajax-post-form>).

    Why: with a plain form post a 40-100 MB video gives NO feedback for minutes on a slow connection, the
    button can be clicked twice (duplicate posts), a server-side rejection reloads the form empty with no
    message, and a gateway timeout just shows an error page. Here the form is sent with XMLHttpRequest instead:
      - progress bar (percent, MB sent, speed, time left), the page is covered so it can't be clicked twice
      - "keep this page open" warning, and the browser asks before the tab is closed mid-upload
      - the files stay selected if anything fails, so one click retries
      - every failure is explained in plain words (validation 422 list, too large, timeout, session expired, ...)
      - server validation messages (incl. media errors) are shown inline + in a summary above the buttons
    The controller answers {redirect: url} for these requests (PostController::store/update, expectsJson()).

    Also exposes window.PostMedia.checkVideo(file) and checkImage(file), used by the video / image dropzones to reject unsupported / oversize
    files immediately with a clear message (instead of silently ignoring them), and blocks sending a video post
    with no video selected (create form; the controller enforces the same with a `required` rule).

    All styling is inline on purpose: public/build is committed, so new Tailwind classes would need a rebuild.
    NOTE: do not write the Alpine shorthand for the error event in this file or in the views, Blade treats it as
    its own directive (see the project notes); use x-on:error.
--}}
<style>
@keyframes pf-spin { to { transform: rotate(360deg); } }
[data-form-errors] ul { margin: 6px 0 0 20px; list-style: disc; }
</style>

<div id="pf-overlay" role="dialog" aria-modal="true" aria-labelledby="pf-title"
     style="display:none;position:fixed;inset:0;z-index:9998;background:rgba(17,24,39,.62);align-items:center;justify-content:center;padding:16px;">
    <div style="background:#fff;border-radius:16px;max-width:480px;width:100%;padding:24px;box-shadow:0 20px 50px rgba(0,0,0,.35);max-height:90vh;overflow:auto;">
        <h3 id="pf-title" style="margin:0 0 14px;font-size:18px;font-weight:700;color:#111827;">Uploading your post…</h3>

        <div id="pf-progress">
            <div style="height:12px;background:#e5e7eb;border-radius:9999px;overflow:hidden;">
                <div id="pf-bar" style="height:100%;width:0%;background:#CD571B;border-radius:9999px;transition:width .2s ease;"></div>
            </div>
            <div style="display:flex;justify-content:space-between;gap:12px;margin-top:8px;font-size:13px;color:#374151;">
                <span><strong id="pf-pct">0%</strong> <span id="pf-sent" style="color:#6b7280;"></span></span>
                <span id="pf-speed" style="color:#6b7280;"></span>
            </div>
            <p id="pf-eta" style="margin:4px 0 0;font-size:13px;color:#6b7280;min-height:18px;"></p>
            <p style="margin:12px 0 0;font-size:13px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:8px 12px;">
                Please keep this page open until the upload finishes. Closing it or clicking again can cancel the upload or create a duplicate post.
            </p>
            <button type="button" id="pf-cancel"
                    style="margin-top:14px;padding:8px 16px;border-radius:10px;border:1px solid #d1d5db;background:#f9fafb;color:#374151;font-weight:600;cursor:pointer;">
                Cancel upload
            </button>
        </div>

        <div id="pf-saving" style="display:none;align-items:center;gap:12px;">
            <div style="width:28px;height:28px;border:4px solid #e5e7eb;border-top-color:#CD571B;border-radius:9999px;animation:pf-spin .8s linear infinite;flex-shrink:0;"></div>
            <p style="margin:0;font-size:14px;color:#374151;">Upload finished. Saving your post…</p>
        </div>

        <div id="pf-error" style="display:none;">
            <p id="pf-error-msg" style="margin:0;font-size:14px;line-height:1.45;color:#991b1b;background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:10px 12px;"></p>
            <ul id="pf-error-list" style="margin:10px 0 0 20px;padding:0;list-style:disc;font-size:14px;color:#991b1b;"></ul>
            <p id="pf-error-check" style="display:none;margin:10px 0 0;font-size:13px;color:#374151;background:#f3f4f6;border-radius:10px;padding:8px 12px;">
                Before you try again, check whether the post was saved: <a id="pf-error-link" href="#" target="_blank" rel="noopener" style="color:#CD571B;font-weight:600;text-decoration:underline;">open the Posts list in a new tab</a>.
                If it is there, do not upload it again.
            </p>
            <button type="button" id="pf-close"
                    style="margin-top:14px;padding:10px 18px;border-radius:10px;border:0;background:#CD571B;color:#fff;font-weight:700;cursor:pointer;">
                Back to the form
            </button>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';

    var MB = 1048576;
    var MAX_VIDEO_MB = 100;
    var VIDEO_EXT = ['mp4', 'mov'];
    // post images (standard / carousel): keep in sync with the server rule mimes:jpg,jpeg,png,gif,webp in PostController
    // (HEIC / AVIF / BMP / SVG are NOT accepted), with the dropzone labels and with their accept="..." attributes
    var IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    var IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    function fmtBytes(b) { return b >= MB ? (b / MB).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
    function fmtTime(sec) {
        if (!isFinite(sec) || sec < 0) return '';
        if (sec < 60) return Math.max(1, Math.round(sec)) + ' s';
        return Math.floor(sec / 60) + ' min ' + Math.round(sec % 60) + ' s';
    }
    function el(id) { return document.getElementById(id); }

    /* ---------- file checks shared with the video dropzones ---------- */
    var PostMedia = {
        maxVideoMb: MAX_VIDEO_MB,
        // hides the message the server gave about the media field once the user changes / removes the file
        clearServerError: function () {
            [].forEach.call(document.querySelectorAll('[data-error-for="media"]'), function (n) { n.style.display = 'none'; n.textContent = ''; });
        },
        // Post images must be JPG, PNG, GIF or WebP: that is all the server accepts. Only the type is checked here (the
        // dropzones check the 10 MB limit themselves); anything else gets a clear message at once instead of being
        // uploaded and rejected afterwards. Returns { ok, message }.
        checkImage: function (file) {
            if (!file) return { ok: false, message: '' };
            var name = file.name || 'this file';
            var dot = name.lastIndexOf('.');
            var ext = dot > -1 ? name.slice(dot + 1).toLowerCase() : '';
            // the browser derives file.type from the extension; fall back to the extension only when the type is empty
            if (IMAGE_TYPES.indexOf(file.type) > -1 || (!file.type && IMAGE_EXT.indexOf(ext) > -1)) {
                return { ok: true, message: '' };
            }
            return { ok: false, message: '“' + name + '” is ' + (ext ? 'a .' + ext + ' file' : 'not a recognised image file') +
                '. Only JPG, PNG, GIF or WebP images are supported. Re-save or export it as a JPG or PNG and try again.' };
        },
        checkVideo: function (file) {
            if (!file) return { ok: false, message: '' };
            var name = file.name || 'this file';
            var dot = name.lastIndexOf('.');
            var ext = dot > -1 ? name.slice(dot + 1).toLowerCase() : '';
            if (file.size === 0) {
                return { ok: false, message: '“' + name + '” is empty (0 KB). Please choose the video again.' };
            }
            if (VIDEO_EXT.indexOf(ext) === -1) {
                return { ok: false, message: '“' + name + '” is ' + (ext ? 'a .' + ext + ' file' : 'not a recognised video file') +
                    '. Only MP4 or MOV videos are supported. Export or convert it to MP4 (H.264) and try again.' };
            }
            if (file.type && file.type.indexOf('video/') !== 0) {
                return { ok: false, message: '“' + name + '” does not look like a video file. Please choose an MP4 or MOV video.' };
            }
            if (file.size > MAX_VIDEO_MB * MB) {
                return { ok: false, message: '“' + name + '” is ' + fmtBytes(file.size) + ' but the limit is ' + MAX_VIDEO_MB +
                    ' MB. Compress it (MP4, H.264, 1080×1920, around 8 Mbps is roughly 1 MB per second of video) and try again.' };
            }
            return {
                ok: true,
                warning: file.size > 60 * MB
                    ? 'Large video (' + fmtBytes(file.size) + '): the upload can take a few minutes on a slow connection. Keep this page open until it finishes.'
                    : ''
            };
        }
    };
    window.PostMedia = PostMedia;

    /* ---------- turning a failed response into plain words ---------- */
    function flatten(errors) {
        var out = [], seen = {};
        Object.keys(errors || {}).forEach(function (key) {
            [].concat(errors[key]).forEach(function (msg) {
                var id = key.replace(/\.\d+$/, '') + '|' + msg;
                if (!seen[id]) { seen[id] = 1; out.push({ key: key, message: msg }); }
            });
        });
        return out;
    }

    function describeFailure(status, rawText) {
        var data = null;
        try { data = JSON.parse(rawText); } catch (e) { data = null; }
        var serverMsg = data && data.message ? String(data.message) : '';

        if (status === 422 && data && data.errors) {
            return { message: 'Please fix the following and try again:', errors: flatten(data.errors) };
        }
        if (status === 0) {
            return { message: 'The connection dropped before the upload finished. Check your internet connection and try again. ' +
                'Your files are still selected in the form, so you can simply press the button again.', checkList: true };
        }
        if (status === 413) {
            return { message: 'The file is larger than the server accepts. Use a smaller or more compressed video (up to ' + MAX_VIDEO_MB +
                ' MB; around 40 MB uploads fastest).' };
        }
        if (status === 401 || status === 419) {
            return { message: 'Your login session expired (long uploads on a slow connection can run past the session time). ' +
                'Reload this page and sign in again, then retry.' };
        }
        if (status === 403) { return { message: serverMsg || 'You do not have permission to do this.' }; }
        if (status === 429) { return { message: 'Too many attempts in a short time. Wait a minute and try again.' }; }
        if (status === 408 || status === 502 || status === 504 || status === 524) {
            return { message: 'The server took too long to receive the file (error ' + status + '). This usually means the upload connection is too slow ' +
                'for this file size. Try a smaller (compressed) video, a faster or wired connection, or try again later.', checkList: true };
        }
        if (status >= 500) {
            return { message: 'The server had a problem while saving your post (error ' + status + '). Your files are still selected in the form. ' +
                'Try once more, and if it keeps happening tell the team.', checkList: true };
        }
        return { message: serverMsg || ('Something went wrong (error ' + status + '). Please try again.') };
    }

    /* ---------- the uploader ---------- */
    var st = { busy: false, xhr: null, started: 0, form: null, total: 0, overlayShown: false, overlayTimer: null, scrollTo: null };

    function guard(e) { e.preventDefault(); e.returnValue = ''; return ''; }

    function setSubmitDisabled(form, disabled) {
        [].forEach.call(form.querySelectorAll('button[type=submit], input[type=submit]'), function (b) {
            b.disabled = disabled;
            b.style.opacity = disabled ? '.6' : '';
            b.style.cursor = disabled ? 'not-allowed' : '';
        });
    }

    function show(view, errorTitle) {
        el('pf-overlay').style.display = 'flex';
        el('pf-progress').style.display = view === 'progress' ? 'block' : 'none';
        el('pf-saving').style.display = view === 'saving' ? 'flex' : 'none';
        el('pf-error').style.display = view === 'error' ? 'block' : 'none';
        el('pf-title').textContent = view === 'error' ? (errorTitle || 'Your post was not saved') : (view === 'saving' ? 'Almost done…' : 'Uploading your post…');
    }
    function hideOverlay() { el('pf-overlay').style.display = 'none'; }

    function updateProgress(loaded, total) {
        var pct = total ? Math.min(100, Math.floor(loaded / total * 100)) : 0;
        var secs = (Date.now() - st.started) / 1000;
        var speed = secs > 0.5 ? loaded / secs : 0;
        el('pf-bar').style.width = pct + '%';
        el('pf-pct').textContent = pct + '%';
        el('pf-sent').textContent = fmtBytes(loaded) + ' of ' + fmtBytes(total);
        el('pf-speed').textContent = speed ? fmtBytes(speed) + '/s' : '';
        el('pf-eta').textContent = speed && loaded < total ? 'About ' + fmtTime((total - loaded) / speed) + ' left' : '';
    }

    function clearErrors(form) {
        var box = form.querySelector('[data-form-errors]');
        if (box) { box.style.display = 'none'; box.textContent = ''; }
        [].forEach.call(form.querySelectorAll('[data-error-for]'), function (n) { n.style.display = 'none'; n.textContent = ''; });
    }

    function renderInline(form, result) {
        var box = form.querySelector('[data-form-errors]');
        var fieldTarget = null;
        if (box) {
            box.textContent = '';
            var strong = document.createElement('strong');
            strong.textContent = (result.checkList ? 'The upload did not complete (the post may or may not have been saved). ' : 'Your post was not saved. ') + result.message;
            box.appendChild(strong);
            if (result.errors && result.errors.length) {
                var ul = document.createElement('ul');
                result.errors.forEach(function (e) { var li = document.createElement('li'); li.textContent = e.message; ul.appendChild(li); });
                box.appendChild(ul);
            }
            box.style.display = 'block';
        }
        if (result.errors && result.errors.length) {
            [].forEach.call(form.querySelectorAll('[data-error-for]'), function (n) {
                var key = n.getAttribute('data-error-for');
                var msgs = result.errors.filter(function (e) { return e.key === key || e.key.indexOf(key + '.') === 0; })
                                        .map(function (e) { return e.message; });
                if (msgs.length) {
                    n.textContent = msgs.join(' ');
                    n.style.display = 'block';
                    if (!fieldTarget && n.offsetParent !== null) { fieldTarget = n; }   // the one the user can actually see
                }
            });
        }
        return fieldTarget || box;
    }

    function finish(form) {
        st.busy = false;
        st.xhr = null;
        clearTimeout(st.overlayTimer);
        window.removeEventListener('beforeunload', guard);
        setSubmitDisabled(form, false);
    }

    function fail(form, status, rawText) {
        var result = describeFailure(status, rawText);
        finish(form);
        var target = renderInline(form, result);
        el('pf-error-msg').textContent = result.message;
        var list = el('pf-error-list');
        list.textContent = '';
        (result.errors || []).forEach(function (e) { var li = document.createElement('li'); li.textContent = e.message; list.appendChild(li); });
        list.style.display = (result.errors || []).length ? 'block' : 'none';
        el('pf-error-check').style.display = result.checkList ? 'block' : 'none';
        el('pf-error-link').setAttribute('href', form.getAttribute('data-posts-url') || '/posts');
        show('error', result.checkList ? 'The upload did not complete' : 'Your post was not saved');
        st.scrollTo = target;
        el('pf-close').focus();
    }

    // A video post without a video is never what anyone wants (happens when a rejected file was cleared and the
    // form is sent again without noticing). Create form only: #vidFileInput does not exist on the edit form.
    function missingVideo(form) {
        var type = form.querySelector('select[name="post_type"]');
        var vid = document.getElementById('vidFileInput');
        return !!(type && type.value === 'video' && vid && !vid.disabled && !(vid.files && vid.files.length));
    }

    function run(form) {
        if (st.busy) return;
        clearErrors(form);

        if (missingVideo(form)) {
            var slot = form.querySelector('[data-error-for="media"]');
            if (slot) {
                slot.textContent = 'Please choose a video before creating this post.';
                slot.style.display = 'block';
                if (slot.scrollIntoView) { slot.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
            }
            return;
        }

        var fd = new FormData(form);
        var total = 0;
        fd.forEach(function (v) { if (typeof File !== 'undefined' && v instanceof File) total += v.size; });

        var xhr = new XMLHttpRequest();
        st = { busy: true, xhr: xhr, started: Date.now(), form: form, total: total, overlayShown: false, overlayTimer: null, scrollTo: null };

        setSubmitDisabled(form, true);            // no double clicks, immediately
        updateProgress(0, total || 1);
        el('pf-bar').style.width = '0%';
        // tiny posts finish in well under a second: only cover the page if it is actually taking a while
        st.overlayTimer = setTimeout(function () {
            if (st.busy) { st.overlayShown = true; show('progress'); el('pf-cancel').focus(); }
        }, 400);
        window.addEventListener('beforeunload', guard);

        xhr.open('POST', form.getAttribute('action'), true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

        xhr.upload.onprogress = function (e) { if (e.lengthComputable) { updateProgress(e.loaded, e.total); } };
        xhr.upload.onload = function () { updateProgress(1, 1); if (st.overlayShown) { show('saving'); } };

        xhr.onload = function () {
            var text = xhr.responseText || '';
            var data = null;
            try { data = JSON.parse(text); } catch (e) { data = null; }

            if (xhr.status >= 200 && xhr.status < 300) {
                if (data && data.redirect) {
                    window.removeEventListener('beforeunload', guard);
                    window.location.href = data.redirect;
                    return;
                }
                if (/\/login/.test(xhr.responseURL || '')) { fail(form, 419, text); return; }
                // unexpected non-JSON success: follow wherever the server ended up
                if (xhr.responseURL) { window.removeEventListener('beforeunload', guard); window.location.href = xhr.responseURL; return; }
            }
            fail(form, xhr.status, text);
        };
        xhr.onerror = function () { fail(form, 0, ''); };
        xhr.onabort = function () {
            finish(form);
            hideOverlay();
            var box = form.querySelector('[data-form-errors]');
            if (box) {
                box.textContent = 'Upload cancelled. Nothing was saved. Your files are still selected below.';
                box.style.display = 'block';
            }
        };

        xhr.send(fd);
    }

    function attach(form) {
        form.addEventListener('submit', function (e) {
            if (e.defaultPrevented) { return; }
            if (typeof XMLHttpRequest === 'undefined' || typeof FormData === 'undefined') { return; } // old browser: normal submit
            e.preventDefault();
            run(form);
        });
    }

    function init() {
        [].forEach.call(document.querySelectorAll('form[data-ajax-post-form]'), attach);
        // page sent back by the server (no-JS fallback) with errors already rendered: bring them into view
        var pre = document.querySelector('form[data-ajax-post-form] [data-form-errors]');
        if (pre && pre.style.display !== 'none' && pre.textContent.trim() && pre.scrollIntoView) { pre.scrollIntoView({ block: 'center' }); }
        el('pf-cancel').addEventListener('click', function () { if (st.xhr) { st.xhr.abort(); } });
        el('pf-close').addEventListener('click', function () {
            hideOverlay();
            var t = st.scrollTo;
            if (t && t.scrollIntoView) { t.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
            if (st.form) { var b = st.form.querySelector('button[type=submit]'); if (b) { b.focus({ preventScroll: true }); } }
        });
    }

    window.PostFormUploader = { describeFailure: describeFailure, fmtBytes: fmtBytes };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
</script>
