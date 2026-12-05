<?php

namespace App\Tests\Controller\Cron;

use App\Entity\International\Survey as InternationalSurvey;
use App\Tests\DataFixtures\International\SurveyFixtures as InternationalSurveyFixtures;
use App\Tests\Functional\AbstractFrontendFunctionalTestCase;
use App\Utility\Cleanup\LeftoverSweeper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * A failed cron run must fail its request: App Engine records any 2xx as a successful run. Through the real route, as
 * App Engine's cron requests it.
 */
class CleanupSurveysCronStatusTest extends AbstractFrontendFunctionalTestCase
{
    public function testASuccessfulRunReturns200(): void
    {
        $this->loadFixtures([]);

        $this->requestAsAppEngineCron();

        self::assertResponseStatusCodeSame(200);
    }

    public function testAFailedSweepReturns500AndWhatCommittedStands(): void
    {
        // An old international survey (period ended 2021) with its company: due for deletion
        $this->loadFixtures([InternationalSurveyFixtures::class]);
        $survey = $this->fixtureReferenceRepository->getReference('survey:int:simple', InternationalSurvey::class);
        $surveyId = $survey->getId();
        $companyId = $survey->getCompany()->getId();

        // The Notify sweep fails; the company sweep is the real one
        $connection = static::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);
        static::getContainer()->set(LeftoverSweeper::class, new class($connection) extends LeftoverSweeper {
            #[\Override]
            public function deleteUnlinkedNotifyApiResponses(\DateTimeImmutable $writtenBefore): int
            {
                throw new \RuntimeException('Lock wait timeout');
            }
        });

        $this->requestAsAppEngineCron();

        // The status is what App Engine goes by (the command's output, the body, is suppressed in tests)
        self::assertResponseStatusCodeSame(500);

        // Through a connection of its own, which only sees what was committed: the survey's batch committed before the
        // sweeps, and the company sweep still ran after the Notify one failed
        $committed = DriverManager::getConnection($connection->getParams());
        $this->assertSame(0, (int) $committed->fetchOne('SELECT COUNT(*) FROM international_survey WHERE id = ?', [$surveyId]));
        $this->assertSame(0, (int) $committed->fetchOne('SELECT COUNT(*) FROM international_company WHERE id = ?', [$companyId]));
        $committed->close();
    }

    private function requestAsAppEngineCron(): void
    {
        $this->browser->request('GET', "https://{$_ENV['FRONTEND_HOSTNAME']}/cron/cleanup/surveys", [], [], [
            'HTTP_X_Appengine_Cron' => 'true',
        ]);
    }
}
