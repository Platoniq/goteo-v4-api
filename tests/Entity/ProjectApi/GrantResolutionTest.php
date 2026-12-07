<?php

namespace App\Tests\Entity\ProjectApi;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Entity\EmbeddableMoney;
use App\Entity\Project\Project;
use App\Entity\Project\ProjectCalendar;
use App\Entity\Project\ProjectDeadline;
use App\Entity\Project\ProjectStatus;
use App\Entity\Project\Support;
use App\Entity\User\User;
use App\Factory\Project\ProjectFactory;
use App\Factory\User\UserFactory;
use App\Tests\Fixtures\TestUser;
use App\Tests\Traits\RequestingTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Response;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

class GrantResolutionTest extends ApiTestCase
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

    public function testOwnerGetsPdf(): void
    {
        $owner = $this->getOwner();
        $project = $this->createProject($owner);

        $response = $this->request('GET', $this->getUri($project), [
            'headers' => $this->withAuthHeader($owner),
        ], Response::HTTP_OK);

        $this->assertStringStartsWith('application/pdf', $response->getHeaders()['content-type'][0]);
        $this->assertStringContainsString('private', $response->getHeaders()['cache-control'][0]);
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function testOtherUserIsForbidden(): void
    {
        $project = $this->createProject($this->getOwner());
        $other = UserFactory::new(['handle' => 'other_user', 'email' => 'other@example.com'])->create()->_real();

        $this->request('GET', $this->getUri($project), [
            'headers' => $this->withAuthHeader($other),
        ], Response::HTTP_FORBIDDEN);
    }

    public function testCampaignNotEndedIsRejected(): void
    {
        $owner = $this->getOwner();
        $project = $this->createProject($owner, ProjectStatus::InCampaign);

        $this->request('GET', $this->getUri($project), [
            'headers' => $this->withAuthHeader($owner),
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testMissingTaxIdIsRejected(): void
    {
        $owner = $this->getOwner(withTaxId: false);
        $project = $this->createProject($owner);

        $this->request('GET', $this->getUri($project), [
            'headers' => $this->withAuthHeader($owner),
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function getUri(Project $project): string
    {
        return \sprintf('/v4/projects/%d/grant_resolution', $project->getId());
    }

    private function getOwner(bool $withTaxId = true): User
    {
        $user = $this->em->find(User::class, TestUser::get()->getId());
        $user->getPerson()->setFirstName('Ada');
        $user->getPerson()->setLastName('Lovelace');
        if ($withTaxId) {
            $user->getPerson()->setTaxId('12345678Z');
        }

        $this->em->flush();

        return $user;
    }

    private function createProject(User $owner, ProjectStatus $status = ProjectStatus::ToFunding): Project
    {
        $calendar = new ProjectCalendar();
        $calendar->release = new \DateTimeImmutable('2026-01-01');
        $calendar->minimum = new \DateTimeImmutable('2026-02-10');
        $calendar->optimum = new \DateTimeImmutable('2026-03-11');

        $project = ProjectFactory::createOne([
            'owner' => $owner,
            'status' => $status,
            'deadline' => ProjectDeadline::Optimum,
            'calendar' => $calendar,
        ])->_real();

        $support = new Support();
        $support->setProject($project);
        $support->setOrigin($owner->getAccounting());
        $support->setMoney(new EmbeddableMoney(1100000, 'EUR'));

        $this->em->persist($support);
        $this->em->flush();
        $this->em->refresh($project);

        return $project;
    }
}
