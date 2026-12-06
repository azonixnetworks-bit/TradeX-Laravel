{{-- TradeX Admin — ADMIN-03A Video Upload + HLS --}}
@extends('admin.layouts.app')
@section('title', 'Upload Video | TradeX Education')
@section('page-title', 'Education')

@push('styles')
<style>
    .form-wrap{max-width:1100px;margin:0 auto}.context{padding:18px 21px;margin-bottom:20px}.context h2{margin:5px 0;font-size:18px}.context p{margin:0;opacity:.58;font-size:12px}
    .form-panel{padding:24px}.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.field.full{grid-column:1/-1}
    .field label{display:block;margin-bottom:7px;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.05em;opacity:.7}.field input,.field textarea,.field select{width:100%;box-sizing:border-box;border:1px solid rgba(255,255,255,.09);border-radius:10px;background:rgba(255,255,255,.025);color:inherit;padding:11px 12px;font:inherit;outline:none}.field textarea{min-height:105px;resize:vertical}.field textarea.long{min-height:170px}.field select option{color:#111}
    .help{display:block;margin-top:6px;font-size:10px;opacity:.48;line-height:1.45}.notice{grid-column:1/-1;padding:13px 14px;border:1px solid rgba(218,178,88,.18);border-radius:11px;background:rgba(218,178,88,.05);font-size:11px;line-height:1.6;opacity:.88}
    .upload-box{position:relative;padding:25px;border:1px dashed rgba(218,178,88,.32);border-radius:14px;background:rgba(218,178,88,.035)}.upload-box input[type=file]{padding:14px;background:rgba(0,0,0,.15);border-style:solid}.upload-title{display:block;margin-bottom:7px;font-size:13px;font-weight:800}.upload-sub{display:block;margin-bottom:14px;font-size:11px;line-height:1.55;opacity:.58}
    .pipeline{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:8px;grid-column:1/-1}.pipeline-step{padding:11px 9px;border:1px solid rgba(255,255,255,.07);border-radius:10px;text-align:center;font-size:9px;font-weight:800;letter-spacing:.04em;opacity:.75}.pipeline-arrow{display:none}
    .check{display:flex;gap:9px;align-items:flex-start;padding:12px;border:1px solid rgba(255,255,255,.07);border-radius:10px}.check input{width:auto;margin-top:2px}
    .actions{display:flex;justify-content:flex-end;gap:10px;margin-top:22px;padding-top:19px;border-top:1px solid rgba(255,255,255,.06)}.errors{margin-bottom:17px;padding:13px 15px;border:1px solid rgba(255,91,91,.22);border-radius:10px;background:rgba(255,91,91,.05)}.errors ul{margin:7px 0 0;padding-left:18px;font-size:11px}
    .upload-progress{display:none;margin-top:17px;padding:16px;border:1px solid rgba(218,178,88,.25);border-radius:12px;background:rgba(218,178,88,.045)}.upload-progress.is-visible{display:block}.upload-progress-head{display:flex;align-items:baseline;justify-content:space-between;gap:16px}.upload-progress-head strong{font-size:12px}.upload-percent{color:#e4bd61;font-size:22px;font-weight:900;letter-spacing:-.04em}.upload-progress-track{height:9px;margin:11px 0 10px;overflow:hidden;border-radius:999px;background:rgba(255,255,255,.08)}.upload-progress-fill{width:0;height:100%;border-radius:inherit;background:linear-gradient(90deg,#bd851f,#f2ce72);transition:width .2s ease}.upload-progress-meta{display:flex;flex-wrap:wrap;gap:5px 15px;color:rgba(235,240,249,.62);font-size:10px}.upload-progress-status{margin-top:10px;color:rgba(235,240,249,.76);font-size:11px;line-height:1.45}.upload-cancel{display:none;margin-top:12px;padding:7px 10px;border:1px solid rgba(255,119,119,.34);border-radius:8px;background:rgba(255,86,86,.06);color:#ffc0c0;font:inherit;font-size:10px;font-weight:800;cursor:pointer}.upload-cancel.is-visible{display:inline-flex}
    @media(max-width:760px){.grid{grid-template-columns:1fr}.field.full,.notice,.pipeline{grid-column:auto}.pipeline{grid-template-columns:1fr}.actions{flex-direction:column-reverse}.actions a,.actions button{width:100%;box-sizing:border-box;text-align:center}}
</style>
@endpush

@section('content')
<div class="page-header">
    <div>
        <div class="page-eyebrow">EDUCATION MANAGEMENT · ADMIN-03A</div>
        <h1>Upload <span>Video</span></h1>
        <p>Upload a protected lesson video. TradeX will queue HLS processing automatically.</p>
    </div>
    <div>
        <a class="secondary-btn" href="{{ route('admin.education.courses.modules.lessons.videos.index', ['course'=>$course,'module'=>$module,'lesson'=>$lesson]) }}">← Back to Videos</a>
    </div>
</div>

<div class="form-wrap">
    <section class="panel context">
        <div class="panel-eyebrow">{{ $module->code }} · {{ $lesson->code }}</div>
        <h2>{{ $lesson->title }}</h2>
        <p>{{ $lesson->short_description ?: 'No lesson summary has been added.' }}</p>
    </section>

    @if($errors->any())
        <div class="errors">
            <strong>Please correct the following fields.</strong>
            <ul>
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @php
        $maxUploadGb = round(
            ((int) config('tradex.media.max_upload_kb', 4194304)) / 1024 / 1024,
            2
        );
    @endphp

    <form id="video-upload-form"
        method="POST"
        enctype="multipart/form-data"
        action="{{ route('admin.education.courses.modules.lessons.videos.store', ['course'=>$course,'module'=>$module,'lesson'=>$lesson]) }}"
        data-chunk-url="{{ route('admin.education.courses.modules.lessons.videos.chunks', ['course'=>$course,'module'=>$module,'lesson'=>$lesson]) }}"
    >
        @csrf

        <section class="panel form-panel">
            <div class="panel-header">
                <div>
                    <div class="panel-eyebrow">PROTECTED VIDEO PIPELINE</div>
                    <h2>Video Upload</h2>
                </div>
            </div>

            <div class="grid">
                <div class="notice">
                    Source video is saved to protected storage. HLS paths, duration, file size, MIME metadata and thumbnail are worker-controlled. No public/signed playback URL is stored by this form.
                </div>

                <div class="field full">
                    <label>Title</label>
                    <input name="title" maxlength="200" required value="{{ old('title') }}">
                </div>

                <div class="field full">
                    <label>Short Description</label>
                    <textarea name="short_description" maxlength="500">{{ old('short_description') }}</textarea>
                </div>

                <div class="field full">
                    <label>Description</label>
                    <textarea class="long" name="description">{{ old('description') }}</textarea>
                </div>

                <div class="field full">
                    <label>Source Video</label>
                    <div class="upload-box">
                        <span class="upload-title">Choose lesson video</span>
                        <span class="upload-sub">
                            Accepted: MP4, MOV, M4V, WebM, MKV · TradeX configured limit: {{ $maxUploadGb }} GiB.
                            Private Local Storage supports resumable uploads. If interrupted, select the same file to continue.
                        </span>
                        <input
                            id="video-file-input"
                            type="file"
                            name="video_file"
                            accept=".mp4,.mov,.m4v,.webm,.mkv,video/mp4,video/quicktime,video/webm"
                        >
                        <div class="notice" style="margin-top:16px">
                            <strong>Import a file already on the server</strong><br>
                            Enter its relative path from the private import inbox, for example <code>video-imports/lesson-01.mp4</code>.
                        </div>
                        <label for="video-import-source" style="margin-top:16px">Private cPanel import path</label>
                        <input id="video-import-source" type="text" name="import_source_path" maxlength="500" value="{{ old('import_source_path') }}" placeholder="video-imports/lesson-01.mp4" autocomplete="off">
                        <span class="help">Use either browser upload or one cPanel import path. Only files inside the private <code>video-imports/</code> inbox are accepted.</span>
                        <div id="video-upload-progress" class="upload-progress" role="status" aria-live="polite">
                            <div class="upload-progress-head">
                                <strong id="upload-progress-label">Preparing secure upload</strong>
                                <span id="upload-progress-percent" class="upload-percent">0%</span>
                            </div>
                            <div class="upload-progress-track"><div id="upload-progress-fill" class="upload-progress-fill"></div></div>
                            <div class="upload-progress-meta">
                                <span id="upload-progress-size">0 B / 0 B</span>
                                <span id="upload-progress-speed">Measuring speed…</span>
                                <span id="upload-progress-eta">Calculating ETA…</span>
                            </div>
                            <div id="upload-progress-status" class="upload-progress-status">The page can stay open while the file transfers.</div>
                            <button id="cancel-video-upload" class="upload-cancel" type="button">Cancel upload</button>
                        </div>
                    </div>
                </div>

                <div class="field">
                    <label>Protected Storage</label>
                    <select name="storage_disk" required>
                        <option value="private" @selected(old('storage_disk','private') === 'private')>Private Local Storage</option>
                        <option value="s3-private" @selected(old('storage_disk') === 's3-private')>Private S3 Storage</option>
                    </select>
                    <span class="help">Use s3-private only after AWS/S3 credentials are configured.</span>
                </div>

                <div class="field">
                    <label>Display Order</label>
                    <input type="number" min="0" max="4294967295" name="sort_order" value="{{ old('sort_order',0) }}">
                    <span class="help">Lower numbers are displayed first.</span>
                </div>

                <div class="field full">
                    <label for="video-is-downloadable">Download Policy</label>
                    <div class="check">
                        <input type="hidden" name="is_downloadable" value="0">
                        <input id="video-is-downloadable" type="checkbox" name="is_downloadable" value="1" @checked((bool)old('is_downloadable',false))>
                        <span>Allow download only when product policy explicitly permits it. Premium course videos should normally remain disabled.</span>
                    </div>
                </div>

                <div class="pipeline">
                    <div class="pipeline-step">1 · PRIVATE UPLOAD</div>
                    <div class="pipeline-step">2 · QUEUE</div>
                    <div class="pipeline-step">3 · FFPROBE</div>
                    <div class="pipeline-step">4 · HLS + THUMBNAIL</div>
                    <div class="pipeline-step">5 · READY</div>
                </div>
            </div>

            <div class="actions">
                <a class="secondary-btn" href="{{ route('admin.education.courses.modules.lessons.videos.index', ['course'=>$course,'module'=>$module,'lesson'=>$lesson]) }}">Cancel</a>
                <button class="primary-btn" type="submit">Upload & Queue HLS</button>
            </div>
        </section>
    </form>
</div>
<script>
(() => {
    const form = document.getElementById('video-upload-form');
    const fileInput = document.getElementById('video-file-input');
    const importSource = document.getElementById('video-import-source');
    const progress = document.getElementById('video-upload-progress');
    const fill = document.getElementById('upload-progress-fill');
    const percent = document.getElementById('upload-progress-percent');
    const label = document.getElementById('upload-progress-label');
    const size = document.getElementById('upload-progress-size');
    const speed = document.getElementById('upload-progress-speed');
    const eta = document.getElementById('upload-progress-eta');
    const status = document.getElementById('upload-progress-status');
    const cancel = document.getElementById('cancel-video-upload');
    const submit = form?.querySelector('button[type="submit"]');
    let activeRequest = null;

    if (!form || !fileInput || !window.fetch || !window.crypto?.subtle) return;

    fileInput.addEventListener('change', () => {
        if (fileInput.files?.[0] && importSource) importSource.value = '';
    });
    importSource?.addEventListener('input', () => {
        if (importSource.value.trim() !== '') fileInput.value = '';
    });

    const formatBytes = (bytes) => {
        if (!Number.isFinite(bytes) || bytes <= 0) return '0 B';
        const units = ['B', 'KB', 'MB', 'GB', 'TB'];
        const index = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
        return `${(bytes / (1024 ** index)).toFixed(index < 2 ? 0 : 2)} ${units[index]}`;
    };
    const formatDuration = (seconds) => {
        if (!Number.isFinite(seconds) || seconds < 1) return 'Less than 1 min remaining';
        const minutes = Math.floor(seconds / 60);
        return minutes >= 60
            ? `${Math.floor(minutes / 60)}h ${minutes % 60}m remaining`
            : `${minutes}m ${Math.max(1, Math.round(seconds % 60))}s remaining`;
    };
    const update = (loaded, total, startedAt) => {
        const ratio = total > 0 ? Math.min(1, loaded / total) : 0;
        const value = Math.round(ratio * 100);
        const elapsed = Math.max(.001, (performance.now() - startedAt) / 1000);
        const bytesPerSecond = loaded / elapsed;
        fill.style.width = `${value}%`;
        percent.textContent = `${value}%`;
        size.textContent = `${formatBytes(loaded)} / ${formatBytes(total)}`;
        speed.textContent = `${formatBytes(bytesPerSecond)}/s`;
        eta.textContent = bytesPerSecond > 0 ? formatDuration((total - loaded) / bytesPerSecond) : 'Calculating ETA…';
    };


    const chunkUrl = form.dataset.chunkUrl;
    const uploadOwner = @json(auth('admin')->id());
    const chunkSize = 8 * 1024 * 1024;
    let uploading = false;

    async function sendChunk(data, chunk, offset) {
        const body = new FormData();
        for (const [key, value] of Object.entries({...data, offset})) body.append(key, value);
        if (chunk) body.append('chunk', chunk, 'chunk.bin');
        activeRequest = new AbortController();
        const response = await fetch(chunkUrl, {
            method: 'POST',
            headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value},
            body,
            signal: activeRequest.signal,
        });
        const payload = await response.json().catch(() => null);
        if (!response.ok || !payload || !Number.isSafeInteger(payload.offset)) {
            const validation = Object.values(payload?.errors ?? {}).flat()[0];
            throw new Error(validation || (response.status === 419
                ? 'Session expired. Sign in and select the same file again.'
                : `Upload paused (HTTP ${response.status}).`));
        }
        return payload;
    }

    form.addEventListener('submit', async (event) => {
        if (uploading) {
            event.preventDefault();
            return;
        }
        const file = fileInput.files?.[0];
        if (!file || form.elements.storage_disk.value !== 'private') return;
        event.preventDefault();
        uploading = true;
        submit.disabled = true;
        fileInput.disabled = true;
        progress.classList.add('is-visible');
        cancel.classList.add('is-visible');
        label.textContent = 'Uploading protected video';
        status.textContent = 'Checking saved upload progress…';
        let completed = false;
        try {
            const sample = await new Blob([file.slice(0, 65536), file.slice(-65536)]).arrayBuffer();
            const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', sample)),
                byte => byte.toString(16).padStart(2, '0')).join('');
            const key = JSON.stringify(['tradex-video-v1', uploadOwner, chunkUrl, file.name, file.size, file.lastModified, digest]);
            let id = localStorage.getItem(key);
            if (!id) {
                id = crypto.randomUUID();
                localStorage.setItem(key, id);
            }
            const data = {id, total: file.size, extension: file.name.split('.').pop().toLowerCase()};
            let state = await sendChunk(data, null, 0);
            const initial = state.offset;
            const started = performance.now();
            update(initial, file.size, started);
            status.textContent = initial > 0
                ? 'Resumed from ' + formatBytes(initial)
                : 'Uploading in resumable chunks…';
            while (!state.path) {
                if (state.offset < 0 || state.offset >= file.size) throw new Error('Invalid upload offset.');
                const next = await sendChunk(data, file.slice(state.offset, state.offset + chunkSize), state.offset);
                if (next.offset <= state.offset) throw new Error('The server could not advance this upload.');
                state = next;
                update(state.offset, file.size, started);
            }
            update(file.size, file.size, started);
            label.textContent = 'Upload complete';
            status.textContent = 'Saving video and queuing HLS processing…';
            fileInput.value = '';
            importSource.value = state.path;
            completed = true;
            HTMLFormElement.prototype.submit.call(form);
        } catch (error) {
            label.textContent = 'Upload paused';
            status.textContent = (error.name === 'AbortError' ? '' : error.message + ' ')
                + 'Select the same file and click Upload & Queue HLS to resume.';
        } finally {
            activeRequest = null;
            cancel.classList.remove('is-visible');
            if (!completed) {
                uploading = false;
                submit.disabled = false;
                fileInput.disabled = false;
            }
        }
    });
    cancel.addEventListener('click', () => activeRequest?.abort());
})();
</script>
@endsection
