<?php

namespace App\Controller;

use App\ApiResource\User\UserApiResource;
use App\Entity\Address;
use App\Entity\User\User;
use App\Entity\User\UserType;
use App\Money\Totalization\Totalizer\MoneyArrayTotalizer;
use App\Repository\Gateway\ChargeRepository;
use App\Repository\User\UserRepository;
use App\Service\PdfService;
use Brick\Money\Money;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Renders the yearly donation certificate of a User as a PDF.
 */
#[AsController]
class DonationCertificateController
{
    // ponytail: container ICU only ships `en` data, so Spanish dates and numbers are formatted by hand
    private const MONTHS = [
        1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
        'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre',
    ];

    public function __construct(
        private UserRepository $userRepository,
        private ChargeRepository $chargeRepository,
        private MoneyArrayTotalizer $totalizer,
        private PdfService $pdfService,
    ) {}

    public function __invoke(UserApiResource $data, Request $request): Response
    {
        $year = (int) $request->query->get('year');
        if ($year >= (int) \date('Y')) {
            throw new UnprocessableEntityHttpException('Certificates can only be generated for past years.');
        }

        /** @var User $user */
        $user = $this->userRepository->find($data->id);
        $donor = $this->getDonor($user);

        $charges = $this->chargeRepository->findDonations($user->getAccounting(), $year);
        if ($charges === []) {
            throw new NotFoundHttpException(\sprintf('No donations found for year %d.', $year));
        }

        $total = $this->totalizer->totalize(\array_map(fn($charge) => [
            'amount' => $charge->getMoney()->getAmount(),
            'currency' => $charge->getMoney()->getCurrency(),
        ], $charges));

        $pdf = $this->pdfService->render('pdf/donation_certificate.html.twig', [
            'donor' => $donor,
            'year' => $year,
            'total' => $this->formatAmount($total->getAmount(), $total->getCurrency()),
            'donations' => \array_map(fn($charge) => [
                'date' => $charge->getDateCreated()->format('d/m/Y'),
                'amount' => $this->formatMoney($charge->getMoney()->getAmount(), $charge->getMoney()->getCurrency()),
            ], $charges),
            'issued' => $this->formatDate(new \DateTimeImmutable()),
        ]);

        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => \sprintf('attachment; filename="certificado-donacion-%d.pdf"', $year),
        ]);
    }

    /**
     * @return array{name: string, taxId: string, address: string}
     */
    private function getDonor(User $user): array
    {
        if ($user->getType() === UserType::Organization) {
            $name = $user->getOrganization()?->getLegalName();
            $taxId = $user->getOrganization()?->getTaxId();
        } else {
            $name = \trim(\sprintf('%s %s', $user->getPerson()?->getFirstName(), $user->getPerson()?->getLastName()));
            $taxId = $user->getPerson()?->getTaxId();
        }

        $addresses = $user->getAddresses();
        $address = $addresses->findFirst(fn($key, Address $a) => $a->isDefault()) ?? $addresses->first() ?: null;

        $missing = \array_keys(\array_filter([
            'name' => empty($name),
            'taxId' => empty($taxId),
            'address' => $address === null,
        ]));
        if ($missing !== []) {
            throw new UnprocessableEntityHttpException(\sprintf('Missing donor fiscal data: %s.', \implode(', ', $missing)));
        }

        return [
            'name' => $name,
            'taxId' => $taxId,
            'address' => \implode(', ', \array_filter([
                $address->getLine1(),
                $address->getLine2(),
                \trim(\sprintf('%s %s', $address->getPostCode(), $address->getCity())),
                $address->getCountry(),
            ])),
        ];
    }

    private function formatAmount(int $minor, string $currency): string
    {
        return \number_format(Money::ofMinor($minor, $currency)->getAmount()->toFloat(), 2, ',', '.');
    }

    private function formatMoney(int $minor, string $currency): string
    {
        return \sprintf('%s %s', $this->formatAmount($minor, $currency), $currency === 'EUR' ? '€' : $currency);
    }

    private function formatDate(\DateTimeInterface $date): string
    {
        return \sprintf('%d de %s de %d', $date->format('j'), self::MONTHS[(int) $date->format('n')], $date->format('Y'));
    }
}
