<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Machine;
use App\Entity\MachineCommandAudit;
use App\Entity\MachineCommandType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MachineCommandAudit>
 */
final class MachineCommandAuditRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MachineCommandAudit::class);
    }

    /**
     * Newest-first audit rows of one machine, for the controls view (which
     * shows whether the last command was acknowledged by the device).
     *
     * Bounded on purpose: ack display only ever needs the latest row per
     * command type, never the full audit history.
     *
     * @return list<MachineCommandAudit>
     */
    public function findRecentForMachine(Machine $machine, int $limit = 40): array
    {
        /** @var list<MachineCommandAudit> $rows */
        $rows = $this->createQueryBuilder('a')
            ->andWhere('a.machine = :machine')
            ->setParameter('machine', $machine)
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Newest audit row of one command type for one machine.
     *
     * Used as the rate-limit clock for automatic setpoint reconciliation: the
     * last attempt is persisted, so "at most once per 5 minutes" survives
     * restarts and is shared by every process.
     */
    public function findLatestForMachineAndType(Machine $machine, MachineCommandType $type): ?MachineCommandAudit
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.machine = :machine')
            ->andWhere('a.command = :command')
            ->setParameter('machine', $machine)
            ->setParameter('command', $type)
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
