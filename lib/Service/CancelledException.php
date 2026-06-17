<?php

declare(strict_types=1);

namespace OCA\PhotoSort\Service;

/** Thrown when a job is cancelled mid-flight so the worker can unwind cleanly. */
class CancelledException extends \RuntimeException {
}
