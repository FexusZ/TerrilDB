<?php

declare(strict_types=1);

namespace App\Tests\Integration\Web;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class AccountRequestsWebTest extends WebApiTestCase
{
    protected function setUp(): void
    {
        $this->setMode('approval');
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->setMode(null);
        parent::tearDown();
    }

    private function setMode(?string $mode): void
    {
        if (null === $mode) {
            putenv('APP_REGISTRATION');
            unset($_ENV['APP_REGISTRATION'], $_SERVER['APP_REGISTRATION']);

            return;
        }
        putenv('APP_REGISTRATION='.$mode);
        $_ENV['APP_REGISTRATION'] = $_SERVER['APP_REGISTRATION'] = $mode;
    }

    /**
     * @return array<string, mixed>
     */
    private function request(string $name = 'bob', ?string $email = null): array
    {
        return $this->call('POST', '/web/register', ['email' => $email ?? $name.'@example.test', 'username' => $name, 'password' => self::PASSWORD]);
    }

    private function idOfRequest(string $name): string
    {
        $listed = $this->call('GET', '/web/account-requests');
        foreach (self::arrayOf($listed['requests']) as $row) {
            $row = self::arrayOf($row);
            if ($row['username'] === $name) {
                self::assertIsString($row['id']);

                return $row['id'];
            }
        }
        self::fail('No pending request for '.$name);
    }

    public function testTheFirstAccountIsAnActiveAdministratorImmediately(): void
    {
        $this->request('alice');
        self::assertSame(201, $this->statusCode());

        $this->login('alice');
        self::assertSame('admin', self::arrayOf($this->call('GET', '/web/me')['user'])['role']);
    }

    public function testAnyoneElseCanAskForAnAccountWithoutALink(): void
    {
        $this->seedUser('alice');

        $body = $this->request('bob');

        self::assertSame(202, $this->statusCode());
        self::assertSame(['status' => 'pending'], $body);
        $this->call('GET', '/web/me');
        self::assertSame(401, $this->statusCode());
    }

    public function testAPendingAccountCannotLogInEvenWithTheRightPassword(): void
    {
        $this->seedUser('alice');
        $this->request('bob');

        $body = $this->call('POST', '/web/login', ['login' => 'bob', 'password' => self::PASSWORD]);

        self::assertSame(403, $this->statusCode());
        self::assertSame('account_pending', $body['error']);
        $this->call('GET', '/web/me');
        self::assertSame(401, $this->statusCode());
    }

    public function testAWrongPasswordGivesNoHintThatTheAccountExistsOrIsPending(): void
    {
        $this->seedUser('alice');
        $this->request('bob');

        $wrong = $this->call('POST', '/web/login', ['login' => 'bob', 'password' => 'not the password at all']);
        self::assertSame(401, $this->statusCode());
        $unknown = $this->call('POST', '/web/login', ['login' => 'nobody', 'password' => 'not the password at all']);
        self::assertSame(401, $this->statusCode());

        self::assertSame($unknown, $wrong);
        self::assertSame('invalid_credentials', $wrong['error']);
    }

    public function testAnAdministratorSeesThePendingRequestsOnly(): void
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        $this->request('bob');
        $this->login('alice');

        $listed = $this->call('GET', '/web/account-requests');

        self::assertSame(200, $this->statusCode());
        $rows = self::arrayOf($listed['requests']);
        self::assertCount(1, $rows);
        $row = self::arrayOf($rows[0]);
        self::assertSame('bob', $row['username']);
        self::assertSame('bob@example.test', $row['email']);
        self::assertArrayHasKey('createdAt', $row);
        self::assertArrayNotHasKey('passwordHash', $row);
        self::assertStringNotContainsString('argon2', json_encode($listed, \JSON_THROW_ON_ERROR));
    }

    public function testAMemberAndAGuestCannotSeeOrDecideRequests(): void
    {
        $this->call('GET', '/web/account-requests');
        self::assertSame(401, $this->statusCode());

        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        $this->seedUser('carol');
        $this->request('bob');
        $this->login('carol');

        $this->call('GET', '/web/account-requests');
        self::assertSame(403, $this->statusCode());
        $this->call('POST', '/web/account-requests/'.\Symfony\Component\Uid\Uuid::v7()->toRfc4122().'/approve');
        self::assertSame(403, $this->statusCode());
        $this->call('POST', '/web/account-requests/'.\Symfony\Component\Uid\Uuid::v7()->toRfc4122().'/reject');
        self::assertSame(403, $this->statusCode());
    }

    public function testApprovingLetsTheMemberLogInAsAMember(): void
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        $this->request('bob');
        $this->login('alice');
        $id = $this->idOfRequest('bob');

        $this->call('POST', '/web/account-requests/'.$id.'/approve');
        self::assertSame(204, $this->statusCode());
        self::assertSame([], self::arrayOf($this->call('GET', '/web/account-requests')['requests']));
        $this->call('POST', '/web/logout');

        $this->login('bob');
        self::assertSame('member', self::arrayOf($this->call('GET', '/web/me')['user'])['role']);
    }

    public function testRejectingRemovesTheRequestAndFreesTheIdentifiers(): void
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        $this->request('bob');
        $this->login('alice');
        $id = $this->idOfRequest('bob');

        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        self::assertSame(204, $this->statusCode());
        $this->call('POST', '/web/logout');

        $body = $this->call('POST', '/web/login', ['login' => 'bob', 'password' => self::PASSWORD]);
        self::assertSame(401, $this->statusCode());
        self::assertSame('invalid_credentials', $body['error']);
        $this->request('bob');
        self::assertSame(202, $this->statusCode());
    }

    public function testOnlyAPendingRequestCanBeDecided(): void
    {
        $this->seedAndLogin('alice');
        $this->seedUser('carol');
        $aliceId = self::arrayOf($this->call('GET', '/web/me')['user'])['id'];
        self::assertIsString($aliceId);

        $this->call('POST', '/web/account-requests/'.$aliceId.'/reject');
        self::assertSame(404, $this->statusCode());
        $this->call('POST', '/web/account-requests/'.$aliceId.'/approve');
        self::assertSame(404, $this->statusCode());
        $this->call('POST', '/web/account-requests/'.\Symfony\Component\Uid\Uuid::v7()->toRfc4122().'/approve');
        self::assertSame(404, $this->statusCode());
        self::assertSame('alice', self::arrayOf($this->call('GET', '/web/me')['user'])['username']);
    }

    public function testAnInvitationStillGivesImmediateAccess(): void
    {
        $this->seedAndLogin('alice');
        $invitation = $this->call('POST', '/web/invitations', ['note' => 'bob']);
        self::assertIsString($invitation['token']);
        $this->call('POST', '/web/logout');

        $this->call('POST', '/web/register', ['email' => 'bob@example.test', 'username' => 'bob', 'password' => self::PASSWORD, 'invitation' => $invitation['token']]);
        self::assertSame(201, $this->statusCode());

        $this->login('bob');
    }

    public function testRequestsAreCappedPerAddress(): void
    {
        $this->seedUser('alice');

        for ($i = 1; $i <= 5; ++$i) {
            $this->request('user'.$i);
            self::assertSame(202, $this->statusCode(), 'request '.$i);
        }
        $body = $this->request('user6');

        self::assertSame(429, $this->statusCode());
        self::assertSame('too_many_attempts', $body['error']);
    }

    public function testDecisionsAreAudited(): void
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        $this->request('bob');
        $this->request('dave');
        $this->login('alice');
        $bob = $this->idOfRequest('bob');
        $dave = $this->idOfRequest('dave');
        $this->call('POST', '/web/account-requests/'.$bob.'/approve');
        $this->call('POST', '/web/account-requests/'.$dave.'/reject');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $rows = $entityManager->getConnection()->fetchAllAssociative("SELECT action, subject_id FROM audit_event WHERE action IN ('account.requested','account.approved','account.rejected') ORDER BY occurred_at, action");
        $byAction = [];
        foreach ($rows as $row) {
            self::assertIsString($row['action']);
            $byAction[$row['action']][] = $row['subject_id'];
        }

        self::assertCount(2, $byAction['account.requested']);
        self::assertSame([$bob], $byAction['account.approved']);
        self::assertSame([$dave], $byAction['account.rejected']);
    }
}
