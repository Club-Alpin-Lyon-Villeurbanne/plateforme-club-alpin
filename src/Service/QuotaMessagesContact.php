<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\QuotaContactRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Nombre de messages qu'un adhérent peut envoyer par jour (heure de Paris) avec le formulaire
 * « Contacter », tous destinataires confondus.
 */
class QuotaMessagesContact
{
    public function __construct(
        private readonly QuotaContactRepository $repository,
        private readonly ClockInterface $clock,
        #[Autowire(env: 'int:MAX_MESSAGES_CONTACT_PAR_JOUR')]
        private readonly int $plafond,
    ) {
    }

    public function plafond(): int
    {
        return $this->plafond;
    }

    public function estAtteint(User $expediteur): bool
    {
        return $this->repository->nombreEnvoyes($expediteur, $this->jour()) >= $this->plafond;
    }

    /**
     * À appeler juste avant l'envoi : réserve un message du quota, ou renvoie false s'il n'en reste plus.
     */
    public function reserver(User $expediteur): bool
    {
        return $this->repository->compterEnvoi($expediteur, $this->jour(), $this->plafond);
    }

    private function jour(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d');
    }
}
