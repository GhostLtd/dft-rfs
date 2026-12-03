<?php

namespace App\Controller\Admin\International;

use App\Entity\International\Survey;
use App\Utility\International\PdfHelper;
use DateTimeImmutable;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class SurveyPdfController extends AbstractController
{
    #[Route(path: '/irhs/surveys/{surveyId}.pdf')]
    public function pdf(
        #[MapEntity(expr: "repository.find(surveyId)")]
        Survey    $survey,
        PdfHelper $pdfHelper,
        Request   $request
    ): RedirectResponse
    {
        $timestamp = $request->query->get('timestamp');
        $pdf = $pdfHelper->getExistingSurveyPdfByTimestamp($survey, $timestamp === null ? null : (int) $timestamp);

        if (!$pdf) {
            throw new NotFoundHttpException();
        }

        return new RedirectResponse($pdf->getStorageObject()->signedUrl(new DateTimeImmutable('+30 seconds')));
    }

    /**
     * Generates a PDF and displays it immediately in the browser
     */
    #[Route(path: '/irhs/surveys/{surveyId}.pdf/generate')]
    public function generate(
        #[MapEntity(expr: "repository.find(surveyId)")]
        Survey $survey,
        PdfHelper $pdfHelper
    ): Response
    {
        $dompdf = $pdfHelper->generatePDF($survey);
        return new Response($dompdf->output(), 200, ['content-type' => 'application/pdf']);
    }
}
