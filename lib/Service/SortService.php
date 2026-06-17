<?php

declare(strict_types=1);

namespace OCA\PhotoSort\Service;

use OCA\PhotoSort\Db\SortJob;
use OCA\PhotoSort\Db\SortJobMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Orchestrates a PhotoSort run.
 *
 * The actual sorting is done by the real, bundled PhotoSort Python engine
 * (photosort/ + vendored Pillow/hachoir), invoked as `python3 -m photosort`.
 * We resolve the user's chosen Nextcloud source/destination folders to their
 * local disk paths (PhotoSort moves real files on disk, so the folders must be
 * backed by local storage — the user's home/data dir or a Local external
 * mount), run the engine on those paths, parse its [n/m] progress + final
 * summary into the DB row, then rescan both folders so the Nextcloud file cache
 * reflects the moves and the results appear in Files.
 *
 * Long-running work uses the detached-worker pattern (so it does not depend on
 * Nextcloud's cron): enqueue inserts a row and spawns a nohup'd
 * `occ photosort:run`, whose drain() is serialized by an flock so only one sort
 * runs at a time.
 */
class SortService {
    private const VALID_FORMATS = [
        '%Y/%Y-%m/%Y-%m-%d',
        '%Y/%Y-%m',
        '%Y/%Y-%m-%d',
        '%Y',
    ];
    private const VALID_PRIORITY = ['exif', 'filename', 'created', 'modified'];

    public function __construct(
        private SortJobMapper $mapper,
        private PythonLocator $py,
        private IRootFolder $rootFolder,
        private IConfig $config,
        private ITimeFactory $time,
        private LoggerInterface $logger,
    ) {
    }

    // ----------------------------------------------------------------- enqueue

    /**
     * Validate options, resolve source/destination to local disk paths, create
     * a queued job, and kick off a detached worker.
     *
     * @param array{dateFormat:string,priority:string,proximityWindow:int,dateFirst:bool,workers:int,dryRun:bool} $opts
     */
    public function enqueue(string $userId, string $sourcePath, string $destPath, array $opts): SortJob {
        $userFolder = $this->rootFolder->getUserFolder($userId);

        // ── Source must exist and be a folder ──────────────────────────────
        $sourcePath = '/' . trim($sourcePath, '/');
        if (!$userFolder->nodeExists($sourcePath)) {
            throw new \RuntimeException('Source folder not found: ' . $sourcePath);
        }
        $sourceNode = $userFolder->get($sourcePath);
        if (!$sourceNode instanceof Folder) {
            throw new \RuntimeException('Source is not a folder');
        }

        // ── Destination: create via Files API (idempotent) before resolving ─
        $destPath = '/' . trim($destPath, '/');
        if ($destPath === '/' || $destPath === '') {
            throw new \RuntimeException('Destination folder is required');
        }
        $destNode = $this->ensureFolder($userFolder, $destPath);

        if ($this->normalise($sourceNode) === $this->normalise($destNode)) {
            throw new \RuntimeException('Source and destination must be different folders');
        }

        $localSource = $this->localPath($sourceNode);
        $localDest = $this->localPath($destNode);
        if ($localSource === null || $localDest === null) {
            throw new \RuntimeException(
                'Could not resolve a local disk path for the chosen folder(s). '
                . 'PhotoSort needs folders backed by local storage (your home folder, '
                . 'or a Local external-storage mount).'
            );
        }

        // Sanity: the engine reads/moves real files on disk; the path must exist.
        if (!@is_dir($localSource)) {
            throw new \RuntimeException('Resolved source path is not a directory on disk: ' . $localSource);
        }

        $now = $this->time->getTime();
        $job = new SortJob();
        $job->setUserId($userId);
        $job->setSource($sourcePath);
        $job->setDestination($destPath);
        $job->setDateFormat($this->validFormat($opts['dateFormat']));
        $job->setPriority($this->validPriority($opts['priority']));
        $job->setProximityWindow(max(0, (int)$opts['proximityWindow']));
        $job->setDateFirst((bool)$opts['dateFirst']);
        $job->setWorkers(max(1, min(16, (int)$opts['workers'])));
        $job->setDryRun((bool)$opts['dryRun']);
        $job->setStatus('queued');
        $job->setProgress(0);
        $job->setStage('Queued');
        // Stash resolved local paths in summary's sibling? No — recompute in
        // worker from stored Nextcloud paths to keep the row clean and correct.
        $job->setCreatedAt($now);
        $job->setUpdatedAt($now);
        $job = $this->mapper->insert($job);

        $this->spawnDrain();
        return $job;
    }

    private function validFormat(string $fmt): string {
        return in_array($fmt, self::VALID_FORMATS, true) ? $fmt : self::VALID_FORMATS[0];
    }

    private function validPriority(string $raw): string {
        $tokens = [];
        foreach (explode(',', $raw) as $t) {
            $t = strtolower(trim($t));
            if (in_array($t, self::VALID_PRIORITY, true) && !in_array($t, $tokens, true)) {
                $tokens[] = $t;
            }
        }
        if (!in_array('modified', $tokens, true)) {
            $tokens[] = 'modified';
        }
        return $tokens === [] ? 'exif,filename,created,modified' : implode(',', $tokens);
    }

    // ------------------------------------------------------------ detached worker

    private function spawnDrain(): void {
        $php = $this->findPhp();
        $occ = \OC::$SERVERROOT . '/occ';
        $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($occ)
            . ' photosort:run > /dev/null 2>&1 &';
        @exec($cmd);
    }

    private function findPhp(): string {
        foreach (['/usr/local/bin/php', '/usr/bin/php', '/usr/local/sbin/php'] as $p) {
            if (@is_executable($p)) {
                return $p;
            }
        }
        return 'php';
    }

    public function drain(): void {
        while (true) {
            $lock = $this->acquireDrainLock();
            if ($lock === null) {
                return;
            }
            try {
                $this->mapper->requeueStaleRunning($this->time->getTime() - 1800);
                while (($job = $this->mapper->findNextQueued()) !== null) {
                    $this->process($job->getId());
                }
            } finally {
                $this->releaseDrainLock($lock);
            }
            if ($this->mapper->findNextQueued() === null) {
                return;
            }
        }
    }

    /** @return resource|null */
    private function acquireDrainLock() {
        $path = rtrim((string)$this->config->getSystemValue('tempdirectory', sys_get_temp_dir()), '/')
            . '/photosort-drain.lock';
        $fp = @fopen($path, 'c');
        if ($fp === false) {
            return null;
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return null;
        }
        return $fp;
    }

    /** @param resource $fp */
    private function releaseDrainLock($fp): void {
        if (is_resource($fp)) {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public function cancel(int $id, string $userId): void {
        try {
            $job = $this->mapper->findForUser($id, $userId);
        } catch (DoesNotExistException) {
            return;
        }
        if (in_array($job->getStatus(), ['done', 'error', 'cancelled'], true)) {
            return;
        }
        $job->setStatus('cancelled');
        $job->setStage('Cancelled');
        $job->setUpdatedAt($this->time->getTime());
        $this->mapper->update($job);
    }

    // ----------------------------------------------------------------- process

    /** Worker entry point — run PhotoSort for one job id. */
    public function process(int $id): void {
        try {
            $job = $this->mapper->find($id);
        } catch (DoesNotExistException) {
            return;
        }
        if ($job->getStatus() === 'cancelled') {
            return;
        }

        $this->update($job, status: 'running', stage: 'Starting', progress: 0);

        try {
            $userFolder = $this->rootFolder->getUserFolder($job->getUserId());

            $sourceNode = $userFolder->get($job->getSource());
            $destNode = $this->ensureFolder($userFolder, $job->getDestination());
            $localSource = $this->localPath($sourceNode);
            $localDest = $this->localPath($destNode);
            if ($localSource === null || $localDest === null) {
                throw new \RuntimeException('Could not resolve local disk paths for source/destination');
            }

            $summary = $this->runPhotoSort($job, $localSource, $localDest);
            $job->setSummary($summary);

            // Reconcile the Nextcloud file cache: files left source and arrived
            // in dest (or, on dry run, nothing changed but it's cheap + safe).
            $this->update($job, stage: 'Updating Files index…', progress: 99);
            $this->rescan($job->getUserId(), $job->getSource());
            $this->rescan($job->getUserId(), $job->getDestination());

            $this->update($job, status: 'done', stage: $job->getDryRun() ? 'Done (dry run)' : 'Done', progress: 100);
        } catch (CancelledException) {
            $this->update($job, status: 'cancelled', stage: 'Cancelled');
        } catch (\Throwable $e) {
            $this->logger->error('photosort job ' . $id . ' failed: ' . $e->getMessage(), ['exception' => $e]);
            $job->setError(substr($e->getMessage(), 0, 2000));
            $this->update($job, status: 'error', stage: 'Error');
        }
    }

    /**
     * Invoke the bundled PhotoSort engine and stream its progress into the DB.
     * Returns the captured summary block.
     */
    private function runPhotoSort(SortJob $job, string $localSource, string $localDest): string {
        $cmd = [
            $this->py->python(), '-m', 'photosort',
            $localSource, $localDest,
            '--format', $job->getDateFormat(),
            '--priority', $job->getPriority(),
            '--proximity-window', (string)$job->getProximityWindow(),
            '--workers', (string)$job->getWorkers(),
        ];
        if ($job->getDateFirst()) {
            $cmd[] = '--date-first';
        }
        if ($job->getDryRun()) {
            $cmd[] = '--dry-run';
            // Dry runs write no reports unless we point --report-dir somewhere;
            // we don't need them, so leave reports off for previews.
        }
        // NOTE: deliberately NOT --confirm (it blocks on stdin) and NOT mainnas.py.

        $env = [
            'PYTHONPATH' => $this->py->pythonPath(),
            'PYTHONUNBUFFERED' => '1',
            'HOME' => sys_get_temp_dir(),
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        ];

        $this->update($job, stage: 'Scanning…', progress: 1);

        $summaryLines = [];
        $inSummary = false;

        $onLine = function (string $line) use ($job, &$summaryLines, &$inSummary): void {
            // Progress lines look like "[  3/12] ... name". They may be preceded
            // on the same physical line by a \r-redrawn "Scanning…" status, so
            // search anywhere rather than anchoring to the start.
            if (preg_match('/\[\s*(\d+)\/(\d+)\]/', $line, $m)) {
                $cur = (int)$m[1];
                $tot = (int)$m[2];
                if ($tot > 0) {
                    $pct = (int)round($cur / $tot * 95);
                    $job->setProcessed($cur);
                    $job->setTotal($tot);
                    $this->update($job, stage: "Sorting {$cur}/{$tot}", progress: max(1, min(95, $pct)), throttle: true);
                }
                return;
            }
            if (preg_match('/Found ([\d,]+) media file/', $line, $m)) {
                $job->setTotal((int)str_replace(',', '', $m[1]));
            }
            // The summary block is bracketed by heavy rule lines ("====" / "────").
            if (preg_match('/^[=\x{2550}]{10,}/u', $line)) {
                $inSummary = !$inSummary;
                return;
            }
            if ($inSummary) {
                $clean = trim($line);
                if ($clean !== '') {
                    $summaryLines[] = $clean;
                }
            }
        };

        $res = $this->runStream($cmd, $env, $onLine, $job->getId());
        if ($res['code'] !== 0) {
            throw new \RuntimeException('PhotoSort failed: ' . ($res['stderr'] ?: ('exit code ' . $res['code'])));
        }

        $summary = implode("\n", $summaryLines);
        return $summary !== '' ? $summary : trim($res['stderr']);
    }

    // ------------------------------------------------------------- files helpers

    /** Walk a slash-separated path under $root, creating folders as needed. */
    private function ensureFolder(Folder $root, string $path): Folder {
        $current = $root;
        foreach (array_filter(explode('/', $path), static fn ($s) => $s !== '') as $segment) {
            if ($current->nodeExists($segment)) {
                $node = $current->get($segment);
                if (!$node instanceof Folder) {
                    throw new \RuntimeException("Path segment '$segment' exists but is not a folder");
                }
                $current = $node;
            } else {
                $current = $current->newFolder($segment);
            }
        }
        return $current;
    }

    /** Resolve a node to its real local filesystem path, or null. */
    private function localPath(Node $node): ?string {
        try {
            $storage = $node->getStorage();
            $local = $storage->getLocalFile($node->getInternalPath());
            return is_string($local) && $local !== '' ? $local : null;
        } catch (\Throwable $e) {
            $this->logger->warning('photosort localPath failed: ' . $e->getMessage());
            return null;
        }
    }

    private function normalise(Node $node): string {
        return rtrim($node->getPath(), '/');
    }

    /** Rescan a path so the Nextcloud file cache picks up disk changes. */
    private function rescan(string $userId, string $relPath): void {
        try {
            $userFolder = $this->rootFolder->getUserFolder($userId);
            if (!$userFolder->nodeExists($relPath)) {
                return;
            }
            $node = $userFolder->get($relPath);
            if ($node instanceof Folder) {
                // Folder::getDirectoryListing + a recursive scan via the storage
                // scanner keeps the cache correct after external moves.
                $storage = $node->getStorage();
                $scanner = $storage->getScanner();
                $scanner->scan($node->getInternalPath());
            }
        } catch (\Throwable $e) {
            $this->logger->warning('photosort rescan failed for ' . $relPath . ': ' . $e->getMessage());
        }
    }

    // ----------------------------------------------------------- process runner

    /**
     * Run a command, streaming stdout lines to $onLine, honouring cancellation
     * by re-reading the job status from the DB periodically.
     *
     * @param string[] $cmd
     * @param array<string,string> $env
     * @return array{code: int, stderr: string}
     */
    private function runStream(array $cmd, array $env, callable $onLine, int $jobId): array {
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $spec, $pipes, null, $env);
        if (!is_resource($proc)) {
            throw new \RuntimeException('Failed to start ' . ($cmd[0] ?? '?'));
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $buf = '';
        $stderr = '';
        $exit = -1;
        $lastCancelCheck = 0;
        $cancelled = false;

        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $w = $e = null;
            if (@stream_select($read, $w, $e, 1) > 0) {
                foreach ($read as $r) {
                    $chunk = fread($r, 8192);
                    if ($chunk === '' || $chunk === false) {
                        continue;
                    }
                    if ($r === $pipes[1]) {
                        $buf .= $chunk;
                        while (($p = strpos($buf, "\n")) !== false) {
                            $line = substr($buf, 0, $p);
                            $buf = substr($buf, $p + 1);
                            $onLine(rtrim($line, "\r"));
                        }
                    } else {
                        $stderr .= $chunk;
                        if (strlen($stderr) > 8000) {
                            $stderr = substr($stderr, -8000);
                        }
                    }
                }
            }

            $now = time();
            if ($now - $lastCancelCheck >= 2) {
                $lastCancelCheck = $now;
                if ($this->isCancelled($jobId)) {
                    $cancelled = true;
                    proc_terminate($proc);
                    break;
                }
            }

            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exit = $status['exitcode'];
                break;
            }
        }

        if (!$cancelled) {
            $buf .= (string)stream_get_contents($pipes[1]);
            foreach (explode("\n", $buf) as $line) {
                if ($line !== '') {
                    $onLine(rtrim($line, "\r"));
                }
            }
            $stderr .= (string)stream_get_contents($pipes[2]);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeCode = proc_close($proc);
        if ($cancelled) {
            throw new CancelledException();
        }
        if ($exit < 0) {
            $exit = $closeCode;
        }
        return ['code' => $exit, 'stderr' => trim($stderr)];
    }

    private function isCancelled(int $jobId): bool {
        try {
            return $this->mapper->find($jobId)->getStatus() === 'cancelled';
        } catch (DoesNotExistException) {
            return true;
        }
    }

    private int $lastDbWrite = 0;

    private function update(SortJob $job, ?string $status = null, ?string $stage = null,
        ?int $progress = null, bool $throttle = false): void {
        if ($status !== null) {
            $job->setStatus($status);
        }
        if ($stage !== null) {
            $job->setStage(substr($stage, 0, 180));
        }
        if ($progress !== null) {
            $job->setProgress(max(0, min(100, $progress)));
        }
        $now = time();
        if ($throttle && $status === null && $now - $this->lastDbWrite < 1) {
            return;
        }
        $this->lastDbWrite = $now;
        $job->setUpdatedAt($this->time->getTime());
        $this->mapper->update($job);
    }
}
