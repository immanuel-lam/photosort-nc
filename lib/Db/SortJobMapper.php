<?php

declare(strict_types=1);

namespace OCA\PhotoSort\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends QBMapper<SortJob>
 */
class SortJobMapper extends QBMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'photosort_jobs', SortJob::class);
    }

    /**
     * @throws DoesNotExistException
     */
    public function find(int $id): SortJob {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        return $this->findEntity($qb);
    }

    /**
     * @throws DoesNotExistException
     */
    public function findForUser(int $id, string $userId): SortJob {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
        return $this->findEntity($qb);
    }

    /**
     * @return SortJob[]
     */
    public function findAllForUser(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('id', 'DESC')
            ->setMaxResults(200);
        return $this->findEntities($qb);
    }

    /** Oldest job still waiting to be processed, or null if none. */
    public function findNextQueued(): ?SortJob {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('queued')))
            ->orderBy('id', 'ASC')
            ->setMaxResults(1);
        try {
            return $this->findEntity($qb);
        } catch (DoesNotExistException) {
            return null;
        }
    }

    /**
     * Reset "running" rows untouched since $before back to "queued" so a fresh
     * drain picks them up (recovers from a worker that died mid-job).
     */
    public function requeueStaleRunning(int $before): int {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('status', $qb->createNamedParameter('queued'))
            ->where($qb->expr()->eq('status', $qb->createNamedParameter('running')))
            ->andWhere($qb->expr()->lt('updated_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
        return $qb->executeStatement();
    }

    public function deleteFinishedForUser(string $userId): int {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('status', $qb->createNamedParameter(
                ['done', 'error', 'cancelled'], IQueryBuilder::PARAM_STR_ARRAY)));
        return $qb->executeStatement();
    }
}
