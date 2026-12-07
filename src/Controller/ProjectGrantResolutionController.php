<?php

namespace App\Controller;

use App\ApiResource\Project\ProjectApiResource;
use App\Entity\Project\Project;
use App\Entity\Project\ProjectDeadline;
use App\Entity\Project\ProjectStatus;
use App\Entity\User\UserType;
use App\Money\Totalization\Totalizer\SupportTotalizer;
use App\Repository\Project\ProjectRepository;
use App\Service\PdfService;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Renders the definitive resolution granting economic aid to a Project after its campaign, as a PDF.
 */
#[AsController]
class ProjectGrantResolutionController
{
    /**
     * Statuses of Projects whose campaign ended successfully.
     */
    private const STATUSES = [
        ProjectStatus::ToFundingReview,
        ProjectStatus::InFundingReview,
        ProjectStatus::InFundingReviewToChange,
        ProjectStatus::InFundingReviewToReview,
        ProjectStatus::ToFunding,
        ProjectStatus::InFunding,
        ProjectStatus::FundingPaid,
    ];

    public function __construct(
        private ProjectRepository $projectRepository,
        private SupportTotalizer $totalizer,
        private PdfService $pdfService,
        #[Autowire(env: 'float:RESOLUTION_CONTRIBUTION_PERCENT')]
        private float $contributionPercent,
        #[Autowire(env: 'WEB_URL')]
        private string $webUrl,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {}

    public function __invoke(ProjectApiResource $data): Response
    {
        /** @var Project $project */
        $project = $this->projectRepository->find($data->id);
        if (!\in_array($project->getStatus(), self::STATUSES, true)) {
            throw new UnprocessableEntityHttpException('The Project campaign has not ended successfully.');
        }

        $calendar = $project->getCalendar();
        $end = $project->getDeadline() === ProjectDeadline::Minimum ? $calendar?->minimum : $calendar?->optimum;
        if ($end === null) {
            throw new UnprocessableEntityHttpException('The Project has no campaign end date.');
        }

        $total = $this->totalizer->totalize($project->getSupports());
        $raised = Money::ofMinor($total->getAmount(), $total->getCurrency());
        $contribution = $raised->multipliedBy($this->contributionPercent / 100, RoundingMode::HALF_UP);
        $aid = $raised->minus($contribution);

        $pdf = $this->pdfService->render('pdf/grant_resolution.html.twig', [
            'number' => \sprintf('AY%04d', $project->getId()),
            'beneficiary' => $this->getBeneficiary($project),
            'project' => [
                'id' => $project->getId(),
                'title' => $project->getTitle(),
                'url' => \sprintf('%s/project/%s', \rtrim($this->webUrl, '/'), $project->getSlug() ?? $project->getId()),
            ],
            'end' => $this->formatDate($end),
            'deadline' => $this->formatDate($end->modify('+1 year')),
            'raised' => $this->formatMoney($raised),
            'contribution' => $this->formatMoney($contribution),
            'aid' => $this->formatMoney($aid),
            'logo' => 'data:image/jpeg;base64,'.\base64_encode(\file_get_contents($this->projectDir.'/templates/pdf/images/platoniq-goteo.jpg')),
        ]);

        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => \sprintf('attachment; filename="resolucion-ayuda-%s.pdf"', $project->getId()),
        ]);
    }

    /**
     * @return array{name: ?string, taxId: ?string, representative: ?array{name: ?string, taxId: ?string}}
     */
    private function getBeneficiary(Project $project): array
    {
        $owner = $project->getOwner();
        $person = [
            'name' => \trim(\sprintf('%s %s', $owner->getPerson()?->getFirstName(), $owner->getPerson()?->getLastName())),
            'taxId' => $owner->getPerson()?->getTaxId(),
        ];

        $beneficiary = $owner->getType() === UserType::Organization
            ? [
                'name' => $owner->getOrganization()?->getLegalName(),
                'taxId' => $owner->getOrganization()?->getTaxId(),
                'representative' => $person,
            ]
            : [...$person, 'representative' => null];

        $missing = \array_keys(\array_filter([
            'name' => empty($beneficiary['name']),
            'taxId' => empty($beneficiary['taxId']),
            'representative.name' => $beneficiary['representative'] && empty($person['name']),
            'representative.taxId' => $beneficiary['representative'] && empty($person['taxId']),
        ]));
        if ($missing !== []) {
            throw new UnprocessableEntityHttpException(\sprintf('Missing beneficiary fiscal data: %s.', \implode(', ', $missing)));
        }

        return $beneficiary;
    }

    /**
     * @return array{amount: string, words: string}
     */
    private function formatMoney(Money $money): array
    {
        $words = new \NumberFormatter('es', \NumberFormatter::SPELLOUT);
        $words->setTextAttribute(\NumberFormatter::DEFAULT_RULESET, '%spellout-cardinal-masculine');

        $units = (int) $money->getAmount()->getIntegralPart();
        $cents = (int) $money->getAmount()->getFractionalPart();

        // ponytail: assumes EUR like the template, and plural "euros" (reads "un euros" for exactly 1 €)
        return [
            'amount' => (new \NumberFormatter('es_ES', \NumberFormatter::CURRENCY))
                ->formatCurrency($money->getAmount()->toFloat(), $money->getCurrency()->getCurrencyCode()),
            'words' => \sprintf('%s euros', $words->format($units))
                .($cents > 0 ? \sprintf(' con %s céntimos', $words->format($cents)) : ''),
        ];
    }

    private function formatDate(\DateTimeInterface $date): string
    {
        return (new \IntlDateFormatter('es_ES', \IntlDateFormatter::LONG, \IntlDateFormatter::NONE))->format($date);
    }
}
