<?php

namespace App\Tests\Controller;

use App\Entity\UserAttr;
use App\Tests\WebTestCase;

class UserControllerTest extends WebTestCase
{
    public function testCreationDAdherentRenvoieVersLaConnexionSiAnonyme(): void
    {
        $this->client->request('GET', '/adherents-creer.html');

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/login', $this->client->getResponse()->headers->get('Location'));
    }

    public function testLaFicheAdherentAfficheLeReferentFamilial(): void
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $parent = $this->signup();
        $enfant = $this->signup();
        $enfant->setCafnumParent($parent->getCafnum());
        $em->flush();

        $gestionnaire = $this->signup();
        $this->signin($gestionnaire);
        $this->addAttribute($gestionnaire, UserAttr::PRESIDENT);

        $crawler = $this->client->request('GET', '/adherents/consulter/' . $enfant->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Parent (référent familial) :');
        $this->assertSelectorTextNotContains('body', 'chef de famille');
        $lien = $crawler->filter('a.userlink[href$="/adherents/consulter/' . $parent->getId() . '"]');
        $this->assertCount(1, $lien);
        $this->assertSame($parent->getFullName(), trim($lien->text()));
    }

    public function testLaFicheAdherentSansLienFamilialNAffichePasDeParent(): void
    {
        $adherent = $this->signup();

        $gestionnaire = $this->signup();
        $this->signin($gestionnaire);
        $this->addAttribute($gestionnaire, UserAttr::PRESIDENT);

        $this->client->request('GET', '/adherents/consulter/' . $adherent->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextNotContains('body', 'Parent (');
    }
}
