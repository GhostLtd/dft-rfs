<?php

namespace App\Tests\Functional\Admin\PreEnquiry;

use App\Entity\PreEnquiry\PreEnquiry;
use App\Entity\PreEnquiry\PreEnquiryNotification;
use App\Entity\SurveyStateInterface;
use App\Tests\Functional\Admin\AbstractAdminFunctionalTestCase;
use App\Utility\Notification\NotificationChannel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The admin's "add pre-enquiry": without an address (its invitation emails field is disabled, so it's postal only), it's
 * saved but not invited, its access codes shown for sharing by hand. It used to fail with a 500: the invite guard's
 * notification interception lookup didn't know pre-enquiries.
 */
class AddPreEnquiryTest extends AbstractAdminFunctionalTestCase
{
    public function testWithoutAnAddressItIsSavedButNotInvited(): void
    {
        $this->addPreEnquiry([]);

        self::assertResponseIsSuccessful();
        $preEnquiry = $this->theOnlyPreEnquiry();
        $this->assertSame(SurveyStateInterface::STATE_NEW, $preEnquiry->getState());
        $this->assertSame([], $this->notificationChannels($preEnquiry));
    }

    public function testWithAnAddressItIsInvitedByLetter(): void
    {
        $this->addPreEnquiry(['line2' => 'Unit 1', 'line3' => 'Test Street', 'line5' => 'Testville', 'postcode' => 'ZZ99 3VZ']);

        self::assertResponseIsSuccessful();
        $preEnquiry = $this->theOnlyPreEnquiry();
        $this->assertNotSame(SurveyStateInterface::STATE_NEW, $preEnquiry->getState());
        $this->assertSame([NotificationChannel::LETTER], $this->notificationChannels($preEnquiry));
    }

    /**
     * @param array<string, string> $addressLines
     */
    private function addPreEnquiry(array $addressLines): void
    {
        $browser = $this->getBrowserLoadFixturesAndLogin([]);
        $crawler = $browser->request('GET', '/pre-enquiry/add/');
        $form = $crawler->filter('form[name="add_survey"]')->form();

        $values = [
            'add_survey[companyName]' => 'Dev Check Haulage Ltd',
            'add_survey[referenceNumber]' => '990001',
        ];
        foreach ($addressLines as $line => $value) {
            $values["add_survey[invitationAddress][lines][{$line}]"] = $value;
        }

        $browser->submit($form, $values);
    }

    private function theOnlyPreEnquiry(): PreEnquiry
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->clear();
        $preEnquiries = $entityManager->getRepository(PreEnquiry::class)->findAll();
        $this->assertCount(1, $preEnquiries);

        return $preEnquiries[0];
    }

    /**
     * @return list<NotificationChannel>
     */
    private function notificationChannels(PreEnquiry $preEnquiry): array
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return array_map(
            fn(PreEnquiryNotification $notification) => $notification->getChannel(),
            $entityManager->getRepository(PreEnquiryNotification::class)->findBy(['survey' => $preEnquiry]),
        );
    }
}
