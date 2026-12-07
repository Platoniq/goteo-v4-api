<?php

namespace App\Repository\Gateway;

use App\Entity\Accounting\Accounting;
use App\Entity\Gateway\Charge;
use App\Entity\Project\Project;
use App\Entity\Tipjar;
use App\Gateway\ChargeStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Charge>
 *
 * @method Charge|null find($id, $lockMode = null, $lockVersion = null)
 * @method Charge|null findOneBy(array $criteria, array $orderBy = null)
 * @method Charge[]    findAll()
 * @method Charge[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ChargeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Charge::class);
    }

    /**
     * Paid Charges from an Accounting to Projects or Tipjars during a calendar year.
     * Wallet top-ups (targeting the origin's own Accounting) are excluded so money is not counted twice.
     *
     * @return Charge[]
     */
    public function findDonations(Accounting $origin, int $year): array
    {
        return $this->createQueryBuilder('g')
            ->join('g.checkout', 'c')
            ->join('g.target', 't')
            ->where('c.origin = :origin')
            ->andWhere('g.status = :status')
            ->andWhere('t.ownerClass IN (:owners)')
            ->andWhere('g.dateCreated >= :start')
            ->andWhere('g.dateCreated < :end')
            ->setParameter('origin', $origin)
            ->setParameter('status', ChargeStatus::InCharge)
            ->setParameter('owners', [Project::class, Tipjar::class])
            ->setParameter('start', new \DateTimeImmutable(\sprintf('%d-01-01', $year)))
            ->setParameter('end', new \DateTimeImmutable(\sprintf('%d-01-01', $year + 1)))
            ->orderBy('g.dateCreated', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }

    /**
     * @return Charge[] Returns an array of Charge objects
     */
    public function findByOriginAndTarget(Accounting $origin, Accounting $target): array
    {
        return $this->createQueryBuilder('g')
            ->join('g.checkout', 'c', Join::WITH, 'c.id = g.checkout')
            ->where('c.origin = :origin')
            ->andWhere('g.target = :target')
            ->setParameter('origin', $origin)
            ->setParameter('target', $target)
            ->orderBy('g.id', 'ASC')
            ->getQuery()
            ->getResult()
        ;
    }
}
