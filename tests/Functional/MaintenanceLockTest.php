<?php

namespace App\Tests\Functional;

use App\Tests\DataFixtures\MaintenanceLockFixtures;
use App\Tests\DataFixtures\MaintenanceLockWithWhitelistFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

class MaintenanceLockTest extends AbstractFrontendFunctionalTestCase
{
    public function testMaintenanceLockInactive()
    {
        // we have to load no fixtures to get an empty database
        $this->loadFixtures([]);
        $this->verifyAccessNormal();
    }

    public function testMaintenanceLockActive()
    {
        $this->loadFixtures([MaintenanceLockFixtures::class]);

        $response = $this->browser->request(Request::METHOD_GET, "https://{$_ENV['FRONTEND_HOSTNAME']}/");
        self::assertStringContainsString('To complete the survey', $response->outerHtml());

        $response = $this->browser->request(Request::METHOD_GET, "https://{$_ENV['FRONTEND_HOSTNAME']}/login");
        self::assertStringContainsString('Scheduled maintenance - Service unavailable', $response->outerHtml());
    }

    public function testMaintenanceLockActiveUnknownUrlIsNotFound()
    {
        $this->loadFixtures([MaintenanceLockFixtures::class]);

        // The maintenance lock only gates the main request, so it no longer takes over the 404 page
        // (rendered in a sub-request) for a URL that doesn't exist
        $response = $this->browser->request(Request::METHOD_GET, "https://{$_ENV['FRONTEND_HOSTNAME']}/no-such-page");
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString('Scheduled maintenance', $response->outerHtml());
    }

    /**
     * The rollback steps in docs/features/2026-12-immutable-dates.md rely on this: in maintenance mode, a login (which
     * regenerates the session id) can't run, as the maintenance page is returned without the session being started
     */
    public function testMaintenanceLockActiveLoginsDoNotStartTheSession(): void
    {
        $this->loadFixtures([]);
        $this->browser->request(Request::METHOD_POST, "https://{$_ENV['FRONTEND_HOSTNAME']}/login", [
            'passcode_login' => ['passcode' => ['12345678', '87654321']],
        ]);
        self::assertTrue($this->sentASessionCookie(), 'Control: a login attempt uses the session');

        $this->loadFixtures([MaintenanceLockFixtures::class]);
        foreach ([
            [Request::METHOD_GET, '/login'],
            [Request::METHOD_POST, '/login'],
            [Request::METHOD_POST, '/roro/authenticate'],
        ] as [$method, $path]) {
            $this->browser->restart();
            $response = $this->browser->request($method, "https://{$_ENV['FRONTEND_HOSTNAME']}{$path}");
            self::assertStringContainsString('Scheduled maintenance', $response->outerHtml(), "{$method} {$path}");
            self::assertFalse($this->sentASessionCookie(), "{$method} {$path} started the session");
        }
    }

    public function testMaintenanceLockActiveWhitelist()
    {
        $this->loadFixtures([MaintenanceLockWithWhitelistFixtures::class]);
        $this->verifyAccessNormal();
    }

    // Symfony saves and closes the session at the end of the request, so whether it was started shows in the response
    private function sentASessionCookie(): bool
    {
        $name = $this->browser->getRequest()->getSession()->getName();

        foreach ($this->browser->getResponse()->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return true;
            }
        }

        return false;
    }

    protected function verifyAccessNormal()
    {
        $response = $this->browser->request(Request::METHOD_GET, "https://{$_ENV['FRONTEND_HOSTNAME']}/");
        self::assertStringContainsString('To complete the survey', $response->outerHtml());

        $response = $this->browser->request(Request::METHOD_GET, "https://{$_ENV['FRONTEND_HOSTNAME']}/login");
        self::assertStringContainsString('Enter your survey access codes', $response->outerHtml());
    }
}