<?php

namespace App\Repository;

use App\Entity\QuotaContact;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<QuotaContact>
 */
class QuotaContactRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuotaContact::class);
    }

    public function nombreEnvoyes(User $expediteur, string $jour): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT nombre FROM caf_quota_contact WHERE user_id = :user AND jour >= :jour',
            ['user' => $expediteur->getId(), 'jour' => $jour],
        );
    }

    /**
     * Compte un envoi de plus, sauf si le plafond du jour est atteint. Le contrôle et l'incrément
     * sont faits par la même requête : des envois simultanés ne peuvent pas dépasser le plafond.
     *
     * Le jour enregistré ne recule jamais : une requête de la veille, en retard, compte sur le jour en cours.
     */
    public function compterEnvoi(User $expediteur, string $jour, int $plafond): bool
    {
        if ($plafond < 1) {
            return false;
        }

        $connection = $this->getEntityManager()->getConnection();
        $params = ['user' => $expediteur->getId(), 'jour' => $jour];

        $connection->executeStatement(
            'INSERT IGNORE INTO caf_quota_contact (user_id, jour, nombre) VALUES (:user, :jour, 0)',
            $params,
        );

        return 1 === $connection->executeStatement(
            'UPDATE caf_quota_contact
            SET nombre = IF(jour < :jour, 0, nombre) + 1, jour = IF(jour < :jour, :jour, jour)
            WHERE user_id = :user AND (jour < :jour OR nombre < :plafond)',
            [...$params, 'plafond' => $plafond],
        );
    }
}
