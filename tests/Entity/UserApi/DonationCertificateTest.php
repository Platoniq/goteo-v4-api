<?php

namespace App\Tests\Entity\UserApi;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Entity\Accounting\Accounting;
use App\Entity\Address;
use App\Entity\EmbeddableMoney;
use App\Entity\Gateway\Charge;
use App\Entity\Gateway\Checkout;
use App\Entity\Tipjar;
use App\Entity\User\User;
use App\Factory\Project\ProjectFactory;
use App\Factory\User\UserFactory;
use App\Gateway\ChargeStatus;
use App\Gateway\ChargeType;
use App\Repository\Gateway\ChargeRepository;
use App\Tests\Fixtures\TestUser;
use App\Tests\Traits\RequestingTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class DonationCertificateTest extends ApiTestCase
{
    use Factories;
    use ResetDatabase;
    use RequestingTestTrait;

    private EntityManagerInterface $em;

    public function setUp(): void
    {
        self::bootKernel();

        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    public function testFindDonationsOnlyReturnsPaidProjectAndTipjarChargesOfTheYear(): void
    {
        $user = $this->getDonor();
        $this->createCharges($user);

        $charges = static::getContainer()->get(ChargeRepository::class)
            ->findDonations($user->getAccounting(), 2025);

        $this->assertSame([1000, 250], \array_map(fn($c) => $c->getMoney()->getAmount(), $charges));
    }

    public function testOwnerGetsPdf(): void
    {
        $user = $this->getDonor();
        $this->createCharges($user);

        $response = $this->request('GET', $this->getUri($user, 2025), [
            'headers' => $this->withAuthHeader($user),
        ], Response::HTTP_OK);

        $this->assertStringStartsWith('application/pdf', $response->getHeaders()['content-type'][0]);
        $this->assertStringContainsString('private', $response->getHeaders()['cache-control'][0]);
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function testOtherUserIsForbidden(): void
    {
        $user = $this->getDonor();
        $other = UserFactory::new(['handle' => 'other_user', 'email' => 'other@example.com'])->create()->_real();

        $this->request('GET', $this->getUri($user, 2025), [
            'headers' => $this->withAuthHeader($other),
        ], Response::HTTP_FORBIDDEN);
    }

    public function testCurrentYearIsRejected(): void
    {
        $user = $this->getDonor();

        $this->request('GET', $this->getUri($user, (int) \date('Y')), [
            'headers' => $this->withAuthHeader($user),
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testMissingTaxIdIsRejected(): void
    {
        $user = $this->getDonor(withTaxId: false);
        $this->createCharges($user);

        $this->request('GET', $this->getUri($user, 2025), [
            'headers' => $this->withAuthHeader($user),
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testYearWithoutDonationsIsNotFound(): void
    {
        $user = $this->getDonor();
        $this->createCharges($user);

        $this->request('GET', $this->getUri($user, 2023), [
            'headers' => $this->withAuthHeader($user),
        ], Response::HTTP_NOT_FOUND);
    }

    private function getUri(User $user, int $year): string
    {
        return \sprintf('/v4/users/%d/donation_certificate?year=%d', $user->getId(), $year);
    }

    private function getDonor(bool $withTaxId = true): User
    {
        $user = $this->em->find(User::class, TestUser::get()->getId());
        $user->getPerson()->setFirstName('Ada');
        $user->getPerson()->setLastName('Lovelace');
        if ($withTaxId) {
            $user->getPerson()->setTaxId('12345678Z');
        }

        $address = new Address();
        $address->setFirstName('Ada');
        $address->setLastName('Lovelace');
        $address->setLine1('Calle Falsa 123');
        $address->setCity('Palma');
        $address->setPostCode('07012');
        $address->setCountry('ES');
        $address->setUser($user);

        $this->em->persist($address);
        $this->em->flush();

        return $user;
    }

    private function createCharges(User $user): void
    {
        $project = ProjectFactory::createOne(['owner' => $user])->_real()->getAccounting();

        $tipjar = new Tipjar();
        $tipjar->setName('platform');
        $this->em->persist($tipjar);

        $checkout = new Checkout();
        $checkout->setGatewayId('wallet');
        $checkout->setReturnUrl('https://example.com');
        $checkout->setOrigin($user->getAccounting());

        $checkout->addCharge($this->charge($project, 1000, '2025-03-07'));
        $checkout->addCharge($this->charge($tipjar->getAccounting(), 250, '2025-06-01'));
        $checkout->addCharge($this->charge($project, 400, '2025-04-01', ChargeStatus::Refunded));
        $checkout->addCharge($this->charge($project, 800, '2024-12-31'));
        $checkout->addCharge($topup = $this->charge($user->getAccounting(), 5000, '2025-02-01', ChargeStatus::ToCharge));

        $this->em->persist($checkout);
        $this->em->flush();

        // Set after persisting: an InCharge top-up needs a real wallet Transaction on persist
        $this->em->getConnection()->update('checkout_charge', ['status' => ChargeStatus::InCharge->value], ['id' => $topup->getId()]);
    }

    private function charge(Accounting $target, int $amount, string $date, ChargeStatus $status = ChargeStatus::InCharge): Charge
    {
        $charge = new Charge();
        $charge->setTitle('Donation');
        $charge->setType(ChargeType::Single);
        $charge->setTarget($target);
        $charge->setMoney(new EmbeddableMoney($amount, 'EUR'));
        $charge->setStatus($status);
        $charge->setDateCreated(new \DateTime($date));

        return $charge;
    }
}
