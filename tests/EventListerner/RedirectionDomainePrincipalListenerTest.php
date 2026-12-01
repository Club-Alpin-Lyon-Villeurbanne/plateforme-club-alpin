<?php

namespace App\Tests\EventListener;

use App\EventListener\RedirectionDomainePrincipalListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class RedirectionDomainePrincipalListenerTest extends TestCase
{
    public function testLaVarianteSansWwwRedirigeVersLeDomainePrincipalEnGardantLeChemin(): void
    {
        $reponse = $this->traiter('https://www.clubalpin-clermontauvergne.fr', 'https://clubalpin-clermontauvergne.fr/sortie/rando-123.html?tab=inscrits');

        $this->assertInstanceOf(RedirectResponse::class, $reponse);
        $this->assertSame(301, $reponse->getStatusCode());
        $this->assertSame('https://www.clubalpin-clermontauvergne.fr/sortie/rando-123.html?tab=inscrits', $reponse->getTargetUrl());
    }

    public function testLaVarianteAvecWwwRedirigeQuandLeDomainePrincipalEstSansWww(): void
    {
        $reponse = $this->traiter('https://cafchambery.com', 'https://www.cafchambery.com/notes-de-frais');

        $this->assertInstanceOf(RedirectResponse::class, $reponse);
        $this->assertSame('https://cafchambery.com/notes-de-frais', $reponse->getTargetUrl());
    }

    public function testLaRedirectionUtiliseLeSchemaEtLePortDuDomainePrincipal(): void
    {
        $reponse = $this->traiter('https://www.cafchambery.com:8443/', 'http://cafchambery.com/');

        $this->assertInstanceOf(RedirectResponse::class, $reponse);
        $this->assertSame('https://www.cafchambery.com:8443/', $reponse->getTargetUrl());
    }

    public function testLaCasseDuDomaineDemandeEstIgnoree(): void
    {
        $reponse = $this->traiter('https://www.CAFChambery.com', 'https://CAFCHAMBERY.com/');

        $this->assertInstanceOf(RedirectResponse::class, $reponse);
        $this->assertSame('https://www.cafchambery.com/', $reponse->getTargetUrl());
    }

    public function testUnFormulaireEnvoyeSurLaVarianteEstRedirigeEn308PourConserverLaMethode(): void
    {
        $reponse = $this->traiter('https://www.cafchambery.com', 'https://cafchambery.com/login', 'POST');

        $this->assertInstanceOf(RedirectResponse::class, $reponse);
        $this->assertSame(308, $reponse->getStatusCode());
    }

    public function testLeDomainePrincipalNEstPasRedirige(): void
    {
        $this->assertNull($this->traiter('https://www.cafchambery.com', 'https://www.cafchambery.com/'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function domainesNonConcernes(): iterable
    {
        yield 'autre domaine' => ['https://www.cafchambery.com', 'https://caf-chambery.cleverapps.io/'];
        yield 'sous-domaine du domaine principal' => ['https://www.cafchambery.com', 'https://test.cafchambery.com/'];
        yield 'développement local' => ['http://localhost:8000', 'http://www.localhost:8000/'];
        yield 'BACKEND_URL vide' => ['', 'https://www.cafchambery.com/'];
    }

    #[DataProvider('domainesNonConcernes')]
    public function testLesAutresDomainesNeSontPasRediriges(string $baseUrl, string $url): void
    {
        $this->assertNull($this->traiter($baseUrl, $url));
    }

    public function testUneSousRequeteNEstPasRedirigee(): void
    {
        $this->assertNull($this->traiter('https://www.cafchambery.com', 'https://cafchambery.com/', 'GET', HttpKernelInterface::SUB_REQUEST));
    }

    private function traiter(string $baseUrl, string $url, string $methode = 'GET', int $typeDeRequete = HttpKernelInterface::MAIN_REQUEST): ?Response
    {
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), Request::create($url, $methode), $typeDeRequete);
        (new RedirectionDomainePrincipalListener($baseUrl))->onRequest($event);

        return $event->getResponse();
    }
}
