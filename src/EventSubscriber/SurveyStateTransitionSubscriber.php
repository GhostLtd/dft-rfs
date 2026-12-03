<?php

namespace App\EventSubscriber;

use App\Entity\Domestic\Survey as DomesticSurvey;
use App\Entity\International\Survey as InternationalSurvey;
use App\Entity\PreEnquiry\PreEnquiry;
use App\Entity\SurveyInterface;
use App\Entity\SurveyStateInterface;
use App\Repository\AuditLog\AuditLogRepository;
use App\Utility\Domestic\PdfHelper as DomesticPdfHelper;
use App\Utility\International\PdfHelper as InternationalPdfHelper;
use App\Utility\NotificationInterceptionService;
use App\Utility\Notification\NotificationSender;
use App\Utility\Notification\NotificationType;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Workflow\Event\Event;
use Symfony\Component\Workflow\Event\GuardEvent;

class SurveyStateTransitionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        protected EntityManagerInterface $entityManager,
        protected DomesticPdfHelper      $domesticPdfHelper,
        protected InternationalPdfHelper $internationalPdfHelper,
        protected AuditLogRepository     $auditLogRepository,
        protected NotificationInterceptionService $notificationInterceptionService,
        protected NotificationSender $notificationSender,
    ) {}

    public function guardInviteUser(GuardEvent $event): void
    {
        $survey = $this->getSurvey($event);
        $address = $survey->getInvitationAddress();
        if ((!$address || !$address->isFilled()) && !$survey->hasValidInvitationEmails()) {
            if (count($this->notificationInterceptionService->getAllEmailsForSurvey($survey)) === 0) {
                $event->setBlocked(true);
            }
        }
    }

    /**
     * Runs on entered.invitation_pending, i.e. after the workflow marking has been applied,
     * so the state change is in the same unit of work as the notification rows and messages.
     * The sender does not flush; the caller (postPersist listener or resend controller) does.
     */
    public function enteredInvitationPending(Event $event): void
    {
        $survey = $this->getSurvey($event);

        // Invitations are queued four hours ahead so an admin can still correct a mistake; the row's sent_at
        // is the scheduled time.
        $this->notificationSender->send($survey, NotificationType::INVITE, new \DateInterval('PT4H'));
    }

    public function surveyFinished(Event $event): void
    {
        $survey = $this->getSurvey($event);

        if (!$survey->getSubmissionDate()) {
            $survey->setSubmissionDate(new DateTimeImmutable('now'));
        }

        if ($survey instanceof DomesticSurvey) {
            $this->domesticPdfHelper->generateAndUploadPdfIfNotExists($survey);
        } else if ($survey instanceof InternationalSurvey) {
            $this->internationalPdfHelper->generateAndUploadPdfIfNotExists($survey);
        } else if ($survey instanceof PreEnquiry) {
            // Do nothing...
            return;
        } else {
            throw new \RuntimeException("Unsupported survey class" . $survey::class);
        }
    }

    public function transitionConfirmExport(Event $event): void
    {
        $survey = $this->getSurvey($event);
        $this->deletePasscodeUser($survey);
    }

    public function transitionReissue(Event $event): void
    {
        $survey = $this->getSurvey($event);
        $this->deletePasscodeUser($survey);
    }

    protected function getSurvey(Event $event): SurveyInterface
    {
        $survey = $event->getSubject();
        if (!$survey instanceof SurveyInterface) {
            throw new \LogicException("unhandled survey class: " . $survey::class);
        }
        return $survey;
    }

    public function guardUnReject(GuardEvent $event): void
    {
        $survey = $this->getSurvey($event);

        $hasPreviouslyBeenInClosedState = $this->auditLogRepository->surveyHasPreviouslyBeenInClosedState($survey);

        $isExemptVehicleType =
            $survey instanceof DomesticSurvey &&
            $survey->getResponse()?->getIsExemptVehicleType() === true;

        $event->setBlocked(!$hasPreviouslyBeenInClosedState && !$isExemptVehicleType);
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        // STATE_INVITATION_PENDING's value contains a space ("invitation pending"), and Symfony's
        // workflow component uses the place name verbatim in the "entered.<place>" event name, so
        // these three keys are built from the constant rather than written as "entered.invitation_pending".
        $enteredInvitationPending = 'entered.'.SurveyStateInterface::STATE_INVITATION_PENDING;

        return [
            // Transitions
            'workflow.domestic_survey.'.$enteredInvitationPending => 'enteredInvitationPending',
            'workflow.domestic_survey.transition.reissue' => 'transitionReissue',
            'workflow.domestic_survey.transition.confirm_export' => 'transitionConfirmExport',
            'workflow.domestic_survey.entered.closed' => 'surveyFinished',
            'workflow.domestic_survey.entered.rejected' => 'surveyFinished',

            'workflow.international_survey.'.$enteredInvitationPending => 'enteredInvitationPending',
            'workflow.international_survey.transition.confirm_export' => 'transitionConfirmExport',
            'workflow.international_survey.entered.closed' => 'surveyFinished',


            'workflow.pre_enquiry.'.$enteredInvitationPending => 'enteredInvitationPending',
            'workflow.pre_enquiry.entered.closed' => 'surveyFinished',

            // Guards
            'workflow.domestic_survey.guard.un_reject' => 'guardUnReject',
            'workflow.international_survey.guard.un_reject' => 'guardUnReject',
            'workflow.domestic_survey.guard.invite_user' => 'guardInviteUser',
            'workflow.international_survey.guard.invite_user' => 'guardInviteUser',
            'workflow.pre_enquiry.guard.invite_user' => 'guardInviteUser',
        ];
    }

    public function deletePasscodeUser(SurveyInterface $survey): void
    {
        $passcodeUser = $survey->getPasscodeUser();

        if ($passcodeUser) {
            $survey->setPasscodeUser(null);
            $this->entityManager->remove($passcodeUser);
        }
    }
}
