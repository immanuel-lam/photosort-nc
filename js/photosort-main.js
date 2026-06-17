/* global OC, OCP */
(function () {
    'use strict';

    function url(path) {
        return OC.generateUrl('/apps/photosort' + path);
    }

    function headers() {
        return {
            'Content-Type': 'application/json',
            requesttoken: OC.requestToken,
        };
    }

    function api(method, path, body) {
        return fetch(url(path), {
            method: method,
            headers: headers(),
            body: body ? JSON.stringify(body) : undefined,
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (data) {
                if (!r.ok) {
                    throw new Error(data.error || ('HTTP ' + r.status));
                }
                return data;
            });
        });
    }

    var form = document.getElementById('phs-form');
    var sourceEl = document.getElementById('phs-source');
    var destEl = document.getElementById('phs-dest');
    var formatEl = document.getElementById('phs-format');
    var layoutEl = document.getElementById('phs-layout');
    var priorityEl = document.getElementById('phs-priority');
    var proximityEl = document.getElementById('phs-proximity');
    var workersEl = document.getElementById('phs-workers');
    var dryrunEl = document.getElementById('phs-dryrun');
    var startBtn = document.getElementById('phs-start');
    var clearBtn = document.getElementById('phs-clear');
    var jobsEl = document.getElementById('phs-jobs');

    var ACTIVE = ['queued', 'running'];

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    // ── Folder picker ──────────────────────────────────────────────────────
    document.querySelectorAll('.phs-pick').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var targetId = btn.dataset.target;
            var picker = OC.dialogs.filepicker(
                'Choose a folder',
                function (dir) {
                    document.getElementById(targetId).value = dir || '/';
                },
                false,
                'httpd/unix-directory',
                true,
                OC.dialogs.FILEPICKER_TYPE_CHOOSE
            );
            return picker;
        });
    });

    // ── Job rendering ──────────────────────────────────────────────────────
    function statusBadge(job) {
        if (job.status === 'error' && job.error) {
            return '<span class="phs-badge phs-error" title="' + esc(job.error) + '">error</span>';
        }
        return '<span class="phs-badge phs-' + esc(job.status) + '">' + esc(job.status) + '</span>';
    }

    function jobCard(job) {
        var pct = Math.max(0, Math.min(100, job.progress || 0));
        var barClass = job.status === 'done' ? 'done'
            : (job.status === 'error' || job.status === 'cancelled') ? 'idle' : 'active';
        var layout = job.dateFirst ? 'Date / Device' : 'Device / Date';
        var mode = job.dryRun ? 'Dry run' : 'Live (moves files)';
        var counts = job.total ? (' &middot; ' + (job.processed || 0) + '/' + job.total) : '';

        var destLink = esc(job.destination);
        if (job.status === 'done' && job.destination) {
            destLink = '<a href="' + OC.generateUrl('/apps/files/?dir=' + encodeURIComponent(job.destination)) + '">' + esc(job.destination) + '</a>';
        }

        var action = ACTIVE.indexOf(job.status) !== -1
            ? '<button type="button" class="phs-cancel" data-id="' + job.id + '">Cancel</button>'
            : '';

        var summary = '';
        if (job.summary) {
            summary = '<pre class="phs-summary">' + esc(job.summary) + '</pre>';
        }

        return '<div class="phs-job">' +
            '<div class="phs-job-top">' +
                '<div class="phs-job-paths">' +
                    '<div class="phs-job-src">' + esc(job.source) + ' &rarr; ' + destLink + '</div>' +
                    '<div class="phs-job-meta">' + esc(mode) + ' &middot; ' + esc(layout) +
                        ' &middot; ' + esc(job.dateFormat) + ' &middot; prox ' + esc(job.proximityWindow) + 'm' +
                        ' &middot; ' + esc(job.workers) + 'w' + counts + '</div>' +
                '</div>' +
                '<div class="phs-job-status">' + statusBadge(job) + ' ' + action + '</div>' +
            '</div>' +
            '<div class="phs-progress-cell">' +
                '<div class="phs-bar"><div class="phs-bar-fill ' + barClass + '" style="width:' + pct + '%"></div></div>' +
                '<span class="phs-pct">' + pct + '%</span>' +
                (job.stage ? '<span class="phs-stage">' + esc(job.stage) + '</span>' : '') +
            '</div>' +
            summary +
            '</div>';
    }

    function render(jobs) {
        if (!jobs.length) {
            jobsEl.innerHTML = '<div class="phs-empty">No sort jobs yet.</div>';
            return;
        }
        jobsEl.innerHTML = jobs.map(jobCard).join('');
    }

    function refresh() {
        return api('GET', '/api/jobs').then(function (data) {
            render(data.jobs || []);
            return data.jobs || [];
        }).catch(function () { /* keep last render on transient errors */ });
    }

    // ── Submit ─────────────────────────────────────────────────────────────
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var source = sourceEl.value.trim();
        var dest = destEl.value.trim();
        if (!source || !dest) {
            OC.Notification.showTemporary('PhotoSort: pick a source and destination folder.');
            return;
        }
        startBtn.disabled = true;
        api('POST', '/api/jobs', {
            source: source,
            destination: dest,
            dateFormat: formatEl.value,
            priority: priorityEl.value,
            proximityWindow: parseInt(proximityEl.value, 10) || 0,
            dateFirst: layoutEl.value === 'date',
            workers: parseInt(workersEl.value, 10) || 1,
            dryRun: dryrunEl.checked,
        }).then(function () {
            return refresh();
        }).catch(function (err) {
            OC.Notification.showTemporary('PhotoSort: ' + err.message);
        }).then(function () {
            startBtn.disabled = false;
        });
    });

    clearBtn.addEventListener('click', function () {
        api('DELETE', '/api/jobs').then(refresh);
    });

    jobsEl.addEventListener('click', function (e) {
        var btn = e.target.closest('.phs-cancel');
        if (!btn) { return; }
        btn.disabled = true;
        api('DELETE', '/api/jobs/' + btn.dataset.id).then(refresh);
    });

    // Poll: every 2s while anything is active, every 10s when idle.
    var timer = null;
    function schedule() {
        if (timer) { clearTimeout(timer); }
        refresh().then(function (jobs) {
            var active = (jobs || []).some(function (j) { return ACTIVE.indexOf(j.status) !== -1; });
            timer = setTimeout(schedule, active ? 2000 : 10000);
        });
    }

    schedule();
})();
