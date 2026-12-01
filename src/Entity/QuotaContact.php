<?php

namespace App\Entity;

use App\Repository\QuotaContactRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Nombre de messages envoyés par un adhérent avec le formulaire « Contacter », pour son dernier jour d'envoi.
 * Une seule ligne par adhérent : elle est remise à zéro au premier envoi d'un nouveau jour.
 */
#[ORM\Table(name: 'caf_quota_contact')]
#[ORM\Entity(repositoryClass: QuotaContactRepository::class)]
class QuotaContact
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id_user', nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: 'date_immutable', nullable: false)]
    private \DateTimeImmutable $jour;

    #[ORM\Column(type: 'integer', nullable: false)]
    private int $nombre;
}
