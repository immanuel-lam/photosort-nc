<?php

declare(strict_types=1);

namespace OCA\PhotoSort\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void   setUserId(string $userId)
 * @method string getSource()
 * @method void   setSource(string $source)
 * @method string getDestination()
 * @method void   setDestination(string $destination)
 * @method string getDateFormat()
 * @method void   setDateFormat(string $dateFormat)
 * @method string getPriority()
 * @method void   setPriority(string $priority)
 * @method int    getProximityWindow()
 * @method void   setProximityWindow(int $proximityWindow)
 * @method bool   getDateFirst()
 * @method void   setDateFirst(bool $dateFirst)
 * @method int    getWorkers()
 * @method void   setWorkers(int $workers)
 * @method bool   getDryRun()
 * @method void   setDryRun(bool $dryRun)
 * @method string getStatus()
 * @method void   setStatus(string $status)
 * @method int    getProgress()
 * @method void   setProgress(int $progress)
 * @method string|null getStage()
 * @method void   setStage(?string $stage)
 * @method int    getProcessed()
 * @method void   setProcessed(int $processed)
 * @method int    getTotal()
 * @method void   setTotal(int $total)
 * @method string|null getSummary()
 * @method void   setSummary(?string $summary)
 * @method string|null getError()
 * @method void   setError(?string $error)
 * @method int    getCreatedAt()
 * @method void   setCreatedAt(int $createdAt)
 * @method int    getUpdatedAt()
 * @method void   setUpdatedAt(int $updatedAt)
 */
class SortJob extends Entity implements JsonSerializable {
    protected string $userId = '';
    protected string $source = '';
    protected string $destination = '';
    protected string $dateFormat = '%Y/%Y-%m/%Y-%m-%d';
    protected string $priority = 'exif,filename,created,modified';
    protected int $proximityWindow = 30;
    protected bool $dateFirst = false;
    protected int $workers = 1;
    protected bool $dryRun = true;
    protected string $status = 'queued';
    protected int $progress = 0;
    protected ?string $stage = null;
    protected int $processed = 0;
    protected int $total = 0;
    protected ?string $summary = null;
    protected ?string $error = null;
    protected int $createdAt = 0;
    protected int $updatedAt = 0;

    public function __construct() {
        $this->addType('proximityWindow', 'integer');
        $this->addType('dateFirst', 'boolean');
        $this->addType('workers', 'integer');
        $this->addType('dryRun', 'boolean');
        $this->addType('progress', 'integer');
        $this->addType('processed', 'integer');
        $this->addType('total', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('updatedAt', 'integer');
    }

    public function jsonSerialize(): array {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'destination' => $this->destination,
            'dateFormat' => $this->dateFormat,
            'priority' => $this->priority,
            'proximityWindow' => $this->proximityWindow,
            'dateFirst' => $this->dateFirst,
            'workers' => $this->workers,
            'dryRun' => $this->dryRun,
            'status' => $this->status,
            'progress' => $this->progress,
            'stage' => $this->stage,
            'processed' => $this->processed,
            'total' => $this->total,
            'summary' => $this->summary,
            'error' => $this->error,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
