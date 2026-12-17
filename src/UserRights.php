<?php

namespace App;

use App\Entity\Commission;
use App\Entity\User;
use App\Entity\UserAttr;
use App\Repository\CommissionRepository;
use App\Repository\UserRightRepository;
use App\Security\SecurityConstants;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;

class UserRights implements ResetInterface
{
    public function __construct(
        private AuthorizationCheckerInterface $authChecker,
        private TokenStorageInterface $tokenStorage,
        private UserRightRepository $userRightRepository,
        private CommissionRepository $commissionRepository,
        private ?array $cachedUserRights = null
    ) {
    }

    public function allowedOnCommission(string $code, Commission $commission): bool
    {
        return $this->allowed($code, 'commission:' . $commission->getCode());
    }

    public function reset(): void
    {
        $this->cachedUserRights = null;
    }

    public function allowed(string $codeUserright, string $param = ''): bool
    {
        $userRights = $this->loadRights();

        if (!isset($userRights[$codeUserright])) {
            return false;
        }

        if (true === $userRights[$codeUserright]) {
            return true;
        }

        if (empty($param)) {
            return true;
        }

        $allowedParams = explode('|', $userRights[$codeUserright]);

        return \in_array($param, $allowedParams, true) || \in_array(basename($param), $allowedParams, true);
    }

    public function getAllCommissionCodes(): array
    {
        return $this->commissionRepository->findAllCommissionCodes();
    }

    public function getCommissionListForRight(string $right): array
    {
        $userRights = $this->loadRights();

        if (!isset($userRights[$right])) {
            return [];
        }

        if (true === $userRights[$right]) {
            return $this->getAllCommissionCodes();
        }

        return array_map(static fn ($comm) => \array_slice(explode(':', $comm), -1)[0], explode('|', $userRights[$right]));
    }

    private function loadRights(): array
    {
        if (null !== $this->cachedUserRights) {
            return $this->cachedUserRights;
        }

        $user = $this->tokenStorage->getToken() ? $this->tokenStorage->getToken()->getUser() : null;

        if (!$user instanceof User || $user->getDoitRenouveler()) {
            return $this->getVisitorRights();
        }

        $userRights = $this->getMemberRights($user);

        if ($this->isAdmin()) {
            return array_fill_keys(array_keys($userRights), true);
        }

        return $this->cachedUserRights = $userRights;
    }

    /**
     * Le droit, sans paramètre, d'une autre personne que celle connectée (ex. le destinataire d'un e-mail),
     * selon la même règle que allowed() : droits d'un visiteur si l'adhésion est à renouveler, sinon les siens
     * et ceux d'un adhérent. Le rôle d'administrateur ne change rien ici : il n'ajoute aucun droit à la liste.
     */
    public function allowedForUser(User $user, string $codeUserright): bool
    {
        $userRights = $user->getDoitRenouveler() ? $this->getVisitorRights() : $this->getMemberRights($user);

        return isset($userRights[$codeUserright]);
    }

    /**
     * Droits d'une personne dont l'adhésion est à jour : les siens, plus ceux d'un adhérent (sauf pour un salarié).
     */
    private function getMemberRights(User $user): array
    {
        $userRights = $this->userRightRepository->findRightsByUser($user->getId());

        if (!$user->hasAttribute(UserAttr::SALARIE)) {
            $rightsByUserType = $this->userRightRepository->getRightsByUserType('adherent');
            foreach ($rightsByUserType as $row) {
                $userRights[$row['code_userright']] = 'true';
            }
        }

        return $userRights;
    }

    private function getVisitorRights(): array
    {
        $visitorRights = $this->userRightRepository->getRightsByUserType('visiteur');
        $visitorRightCodes = array_column($visitorRights, 'code_userright');

        return array_fill_keys($visitorRightCodes, true);
    }

    private function isAdmin(): bool
    {
        return !$this->authChecker->isGranted('IS_IMPERSONATOR') && $this->authChecker->isGranted(SecurityConstants::ROLE_ADMIN);
    }
}
