<?php

namespace App\Bridge\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;

/**
 * Connexion DBAL qui se reconnecte quand MySQL a coupé la connexion juste avant le début d'une transaction.
 *
 * DBAL 3 ne traite pas l'erreur du driver dans beginTransaction() : la connexion morte n'est pas fermée
 * et l'exception brute remonte. Or le transport Doctrine de Messenger commence chaque tour de boucle du
 * worker par beginTransaction() depuis qu'il ne lance plus d'abord un DELETE propre à MySQL, qui réparait
 * la connexion sans bruit (mise à jour des dépendances #1807). La moindre coupure réseau fait alors
 * planter les workers sur « MySQL server has gone away ».
 *
 * Rejouer est sans risque à ce moment-là : aucune transaction n'était ouverte, donc rien n'est perdu.
 * Une coupure pendant une transaction déjà ouverte remonte toujours.
 */
class ReconnectingConnection extends Connection
{
    /**
     * Codes d'erreur MySQL d'une connexion coupée : CR_SERVER_GONE_ERROR, CR_SERVER_LOST
     * et ER_CLIENT_INTERACTION_TIMEOUT.
     */
    private const array CODES_CONNEXION_PERDUE = [2006, 2013, 4031];

    public function beginTransaction(): bool
    {
        $transactionDejaOuverte = $this->isTransactionActive();

        try {
            return parent::beginTransaction();
        } catch (DriverException $exception) {
            if ($transactionDejaOuverte || !self::estConnexionPerdue($exception)) {
                throw $exception;
            }

            // parent::beginTransaction() a déjà compté la transaction : close() remet ce compteur à zéro
            $this->close();

            return parent::beginTransaction();
        }
    }

    private static function estConnexionPerdue(DriverException $exception): bool
    {
        // l'exception PDO porte le SQLSTATE (« HY000 ») comme code, le code MySQL est dans errorInfo
        $code = $exception instanceof \PDOException ? ($exception->errorInfo[1] ?? null) : $exception->getCode();

        return \in_array($code, self::CODES_CONNEXION_PERDUE, true);
    }
}
