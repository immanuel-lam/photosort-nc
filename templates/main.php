<?php
/** @var \OCP\IL10N $l */
use OCP\Util;

Util::addScript('photosort', 'photosort-main');
Util::addStyle('photosort', 'style');
?>

<div id="photosort-app" class="phs-wrap">
    <div class="phs-header">
        <h2>PhotoSort</h2>
        <p class="phs-sub">Organise photos &amp; videos into camera/date folders.
            Source and destination are folders in your Files (your home folder or
            a Local external-storage mount).</p>
    </div>

    <form id="phs-form" class="phs-form">
        <div class="phs-folders">
            <label class="phs-folder">
                <span class="phs-folder-label">Source folder</span>
                <div class="phs-folder-row">
                    <input type="text" id="phs-source" placeholder="/Photos/Unsorted" readonly>
                    <button type="button" class="phs-pick" data-target="phs-source">Choose…</button>
                </div>
            </label>
            <label class="phs-folder">
                <span class="phs-folder-label">Destination folder</span>
                <div class="phs-folder-row">
                    <input type="text" id="phs-dest" placeholder="/Photos/Sorted" readonly>
                    <button type="button" class="phs-pick" data-target="phs-dest">Choose…</button>
                </div>
            </label>
        </div>

        <div class="phs-options">
            <label>Date hierarchy
                <select id="phs-format">
                    <option value="%Y/%Y-%m/%Y-%m-%d">Year / Year-Month / Year-Month-Day (default)</option>
                    <option value="%Y/%Y-%m">Year / Year-Month</option>
                    <option value="%Y/%Y-%m-%d">Year / Year-Month-Day</option>
                    <option value="%Y">Year only</option>
                </select>
            </label>

            <label>Layout
                <select id="phs-layout">
                    <option value="device">Device / Date (default)</option>
                    <option value="date">Date / Device</option>
                </select>
            </label>

            <label>Date priority
                <select id="phs-priority">
                    <option value="exif,filename,created,modified">EXIF → Filename → Created → Modified (default)</option>
                    <option value="exif,modified">EXIF → Modified</option>
                    <option value="filename,exif,modified">Filename → EXIF → Modified</option>
                    <option value="modified">Modified only</option>
                </select>
            </label>

            <label>Video proximity (min)
                <input type="number" id="phs-proximity" value="30" min="0" max="1440" step="5">
            </label>

            <label>Workers
                <input type="number" id="phs-workers" value="4" min="1" max="16" step="1">
            </label>

            <label class="phs-check">
                <input type="checkbox" id="phs-dryrun" checked>
                Dry run (preview only — no files moved)
            </label>
        </div>

        <div class="phs-actions">
            <button type="submit" id="phs-start" class="primary">Start sort</button>
            <span class="phs-hint">Dry run previews the layout in the log without moving anything.
                Uncheck it to actually move files.</span>
        </div>
    </form>

    <div class="phs-jobs-header">
        <h3>Sort jobs</h3>
        <button type="button" id="phs-clear">Clear finished</button>
    </div>
    <div id="phs-jobs"></div>
</div>
