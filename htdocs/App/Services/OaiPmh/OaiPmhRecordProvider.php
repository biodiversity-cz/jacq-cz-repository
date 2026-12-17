<?php

declare(strict_types=1);

namespace App\Services\OaiPmh;

use App\Model\Database\Entity\Photos;
use App\Services\EntityServices\HerbariumService;
use App\Services\EntityServices\PhotoService;
use App\UI\Front\OaiPmh\OaiPmhPresenter;
use Doctrine\ORM\QueryBuilder;

/**
 * Service providing records for OAI-PMH responses with memory efficiency.
 */
final class OaiPmhRecordProvider implements OaiPmhRecordProviderInterface
{
    public function __construct(
        private readonly PhotoService $photoService,
        private readonly HerbariumService $herbariumService,
    ) {
    }

    public function getRecordsCount(
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $until = null,
        ?string $set = null,
    ): int {
        $qb = $this->createPublishedDatasource();
        $this->applyFilters($qb, $from, $until, $set);

        $qb->select('COUNT(p.id)');

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function getRecords(
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $until = null,
        ?string $set = null,
        int $offset = 0,
        int $limit = 100,
    ): iterable {
        $qb = $this->createPublishedDatasource();

        // Add join for license data needed for metadata (to-one associations,
        // they never multiply the number of result rows)
        $qb->leftJoin('h.license', 'l')
            ->addSelect('h', 'l');

        $this->applyFilters($qb, $from, $until, $set);

        // Order by for consistent pagination
        $qb->orderBy('p.id', 'ASC');

        // Apply pagination, OFFSET/LIMIT is applied by the SQL query itself
        $qb->setFirstResult($offset)
            ->setMaxResults($limit);

        // Hydrate the page row by row, do not keep the whole result set in memory
        return $qb->getQuery()->toIterable();
    }

    public function getRecord(string $identifier): ?Photos
    {
        // Extract photo ID from OAI identifier
        $photoId = $this->extractPhotoPidFromIdentifier($identifier);
        if (null === $photoId) {
            return null;
        }

        $qb = $this->createPublishedDatasource();
        $qb->leftJoin('h.license', 'l')
            ->addSelect('h', 'l')
            ->andWhere('p.pid = :id')
            ->setParameter('id', $photoId);

        return $qb->getQuery()->getOneOrNullResult();
    }

    public function getAvailableSets(): array
    {
        $herbaria = $this->herbariumService->findAll();
        $sets = [];

        foreach ($herbaria as $herbarium) {
            $sets[$herbarium->acronym] = $herbarium->fullname ?? $herbarium->acronym;
        }

        return $sets;
    }

    public function getEarliestDatestamp(): ?\DateTimeInterface
    {
        $qb = $this->photoService->getAllPublishedPhotosDatasource();
        $qb->select('MIN(p.lastEdit)');

        $result = $qb->getQuery()->getSingleScalarResult();

        return $result ? new \DateTimeImmutable($result) : null;
    }

    /**
     * Published photos datasource with the herbarium association joined under
     * the 'h' alias - used by the set filter and by metadata fetching.
     */
    private function createPublishedDatasource(): QueryBuilder
    {
        return $this->photoService->getAllPublishedPhotosDatasource()
            ->leftJoin('p.herbarium', 'h');
    }

    /**
     * Apply OAI-PMH from/until/set filters, shared by record listing and record
     * counting so that both always work with the very same result set.
     */
    private function applyFilters(
        QueryBuilder $qb,
        ?\DateTimeInterface $from,
        ?\DateTimeInterface $until,
        ?string $set,
    ): void {
        // Date filters are applied on the lastEdit field
        if (null !== $from) {
            $qb->andWhere('p.lastEdit >= :from')
                ->setParameter('from', $from);
        }

        if (null !== $until) {
            $qb->andWhere('p.lastEdit <= :until')
                ->setParameter('until', $until);
        }

        // Set filter (herbarium)
        if (null !== $set) {
            $qb->andWhere('h.acronym = :set')
                ->setParameter('set', $set);
        }
    }

    /**
     * Extract photo ID from OAI identifier
     * Expected format: oai:domain.com:photo-{id}.
     */
    private function extractPhotoPidFromIdentifier(string $identifier): ?string
    {
        $prefix = sprintf('oai:%s:', OaiPmhPresenter::REPOSITORY_DOMAIN);

        return str_starts_with($identifier, $prefix)
            ? substr($identifier, strlen($prefix))
            : $identifier;
    }

    /**
     * Generate OAI identifier for a photo.
     */
    public function generateIdentifier(Photos $photo): string
    {
        return sprintf('oai:%s:%s', OaiPmhPresenter::REPOSITORY_DOMAIN, $photo->pid);
    }
}
