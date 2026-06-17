<?php

declare(strict_types=1);

namespace OCA\PhotoSort\Service;

use OCP\App\IAppManager;

/**
 * Resolves the Python runtime and the bundled PhotoSort package + vendored deps.
 *
 * The Nextcloud container ships /usr/bin/python3 (CPython 3.13) but has no pip
 * and no site packages. fetch-binaries.sh vendors Pillow + hachoir (Linux cp313
 * wheels) into the app's vendor/ dir, and the real PhotoSort engine lives in the
 * app's photosort/ dir. Both are put on PYTHONPATH at runtime — nothing is
 * installed into the (ephemeral) container.
 */
class PythonLocator {
    private string $appDir;

    public function __construct(IAppManager $appManager) {
        $this->appDir = rtrim($appManager->getAppPath('photosort'), '/');
    }

    /** Absolute path to the python3 interpreter. */
    public function python(): string {
        foreach (['/usr/bin/python3', '/usr/local/bin/python3'] as $p) {
            if (@is_executable($p)) {
                return $p;
            }
        }
        $which = @shell_exec('command -v python3 2>/dev/null');
        $which = is_string($which) ? trim($which) : '';
        if ($which !== '') {
            return $which;
        }
        throw new \RuntimeException('python3 not found');
    }

    /** Directory holding the vendored Python deps (Pillow, hachoir). */
    public function vendorDir(): string {
        return $this->appDir . '/vendor';
    }

    /** Directory containing the bundled `photosort` package (its parent goes on PYTHONPATH). */
    public function packageParentDir(): string {
        return $this->appDir;
    }

    /** PYTHONPATH value: vendor + the dir containing the photosort package. */
    public function pythonPath(): string {
        return $this->vendorDir() . ':' . $this->packageParentDir();
    }
}
