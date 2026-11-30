<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Le site d'un club répond sur deux domaines : avec et sans « www ». Une session ouverte sur l'un
 * ne vaut pas sur l'autre, et les notes de frais appellent l'API sur le domaine principal
 * (BACKEND_URL), ce qui échoue depuis l'autre domaine.
 *
 * On redirige donc de façon permanente la variante avec ou sans « www » vers le domaine principal,
 * en conservant le chemin et les paramètres. Les autres domaines (localhost, *.cleverapps.io,
 * environnements de test) ne sont pas touchés.
 */
readonly class RedirectionDomainePrincipalListener implements EventSubscriberInterface
{
    private const string PREFIXE_WWW = 'www.';

    private ?string $domaineVariante;
    private string $origine;

    public function __construct(string $baseUrl)
    {
        $parties = parse_url($baseUrl) ?: [];
        $domaine = strtolower($parties['host'] ?? '');

        // Sans point (localhost) ou sans domaine, il n'y a pas de variante « www » à rediriger.
        if (!str_contains($domaine, '.')) {
            $this->domaineVariante = null;
            $this->origine = '';

            return;
        }

        $this->domaineVariante = str_starts_with($domaine, self::PREFIXE_WWW)
            ? substr($domaine, \strlen(self::PREFIXE_WWW))
            : self::PREFIXE_WWW . $domaine;
        $this->origine = ($parties['scheme'] ?? 'https') . '://' . $domaine
            . (isset($parties['port']) ? ':' . $parties['port'] : '');
    }

    public static function getSubscribedEvents(): array
    {
        // Avant le routage (32), la session et le pare-feu (8) : inutile de traiter la requête.
        return [
            KernelEvents::REQUEST => ['onRequest', 256],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (null === $this->domaineVariante || !$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (strtolower($request->getHost()) !== $this->domaineVariante) {
            return;
        }

        // 301 pour les lectures ; 308 sinon, pour que le navigateur renvoie le formulaire tel quel.
        $statut = $request->isMethodCacheable()
            ? Response::HTTP_MOVED_PERMANENTLY
            : Response::HTTP_PERMANENTLY_REDIRECT;

        $event->setResponse(new RedirectResponse($this->origine . $request->getRequestUri(), $statut));
    }
}
