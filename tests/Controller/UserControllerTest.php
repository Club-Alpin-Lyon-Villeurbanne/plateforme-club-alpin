<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\WebTestCase;

class UserControllerTest extends WebTestCase
{
    public function testCreationDAdherentRenvoieVersLaConnexionSiAnonyme(): void
    {
        $this->client->request('GET', '/adherents-creer.html');

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/login', $this->client->getResponse()->headers->get('Location'));
    }

    public function testBlocageRefuseSansDroitAdmin(): void
    {
        $cible = $this->signup();
        $this->signin($this->signup());

        $this->client->request('POST', '/adherents/bloquer/' . $cible->getId(), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'toggle_lock_user'),
        ]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->rechargerUtilisateur($cible)->isLocked());
    }

    public function testBlocageRefuseAvecJetonInvalide(): void
    {
        $cible = $this->signup();
        $this->connecterAdmin();

        $this->client->request('POST', '/adherents/bloquer/' . $cible->getId(), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'mauvais_jeton'),
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertFalse($this->rechargerUtilisateur($cible)->isLocked());
    }

    public function testAdminBloqueEtDebloqueUnAdherent(): void
    {
        $cible = $this->signup();
        $this->connecterAdmin();

        $this->client->request('POST', '/adherents/bloquer/' . $cible->getId(), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'toggle_lock_user'),
        ]);
        $this->assertResponseRedirects('/adherents/consulter/' . $cible->getId());
        $this->assertTrue($this->rechargerUtilisateur($cible)->isLocked());

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Débloquer l\'accès');

        $this->client->request('POST', '/adherents/bloquer/' . $cible->getId(), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'toggle_lock_user'),
        ]);
        $this->assertResponseRedirects('/adherents/consulter/' . $cible->getId());
        $this->assertFalse($this->rechargerUtilisateur($cible)->isLocked());
    }

    public function testAdminNePeutPasBloquerSonPropreCompte(): void
    {
        $admin = $this->connecterAdmin();

        $this->client->request('POST', '/adherents/bloquer/' . $admin->getId(), [
            'csrf_token' => $this->generateCsrfToken($this->client, 'toggle_lock_user'),
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertFalse($this->rechargerUtilisateur($admin)->isLocked());
    }

    private function connecterAdmin(): User
    {
        $admin = $this->signup();
        $this->signin($admin);

        $this->client->request('GET', '/admin/');
        $this->client->submitForm('admin_connect', [
            'username' => 'admin',
            'password' => 'admin',
        ]);

        return $admin;
    }

    private function rechargerUtilisateur(User $user): User
    {
        $em = $this->getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->find($user->getId());
    }
}
