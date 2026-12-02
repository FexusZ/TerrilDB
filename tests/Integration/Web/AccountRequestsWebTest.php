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
        \App\Tests\Support\RecordingHub::reset();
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

    private function adminWithRequest(string $name = 'bob'): string
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        $this->request($name);
        $this->login('alice');

        return $this->idOfRequest($name);
    }

    /**
     * @return array<mixed>
     */
    private function row(string $name): array
    {
        foreach (self::arrayOf($this->call('GET', '/web/account-requests')['requests']) as $row) {
            $row = self::arrayOf($row);
            if ($row['username'] === $name) {
                return $row;
            }
        }
        self::fail('No request row for '.$name);
    }

    /**
     * @return array<mixed>
     */
    private function counts(): array
    {
        return self::arrayOf($this->call('GET', '/web/account-requests/count'));
    }

    public function testRejectingKeepsTheAccountAsRejectedWithTheAdministratorsNote(): void
    {
        $id = $this->adminWithRequest();

        $this->call('POST', '/web/account-requests/'.$id.'/reject', ['note' => 'Inconnu de l\'équipe']);
        self::assertSame(204, $this->statusCode());

        $row = $this->row('bob');
        self::assertSame('rejected', $row['status']);
        self::assertSame('Inconnu de l\'équipe', $row['note']);
        $this->call('POST', '/web/logout');
        $body = $this->call('POST', '/web/login', ['login' => 'bob', 'password' => self::PASSWORD]);
        self::assertSame(401, $this->statusCode());
        self::assertSame('invalid_credentials', $body['error']);
    }

    public function testTheNoteIsOptionalAndBounded(): void
    {
        $id = $this->adminWithRequest();

        $this->call('POST', '/web/account-requests/'.$id.'/reject', ['note' => str_repeat('x', 501)]);
        self::assertSame(422, $this->statusCode());
        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        self::assertSame(204, $this->statusCode());
        self::assertNull($this->row('bob')['note']);
    }

    public function testAskingAgainAfterARefusalNotifiesWithoutCreatingAnotherAccountNorRevealingIt(): void
    {
        $id = $this->adminWithRequest();
        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        $this->call('POST', '/web/logout');

        $body = $this->request('bob');

        self::assertSame(202, $this->statusCode());
        self::assertSame(['status' => 'pending'], $body);
        $this->login('alice');
        $rows = self::arrayOf($this->call('GET', '/web/account-requests')['requests']);
        self::assertCount(1, $rows);
        $row = self::arrayOf($rows[0]);
        self::assertSame('rejected', $row['status']);
        self::assertSame(1, $row['reattempts']);
        self::assertTrue($row['reattemptUnseen']);
    }

    public function testTheBellCountsNewRequestsAndRetriesSeparately(): void
    {
        $id = $this->adminWithRequest();
        self::assertSame(['pending' => 1, 'reattempts' => 0, 'total' => 1], $this->counts());

        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        self::assertSame(['pending' => 0, 'reattempts' => 0, 'total' => 0], $this->counts());
        $this->call('POST', '/web/logout');
        $this->request('bob');
        $this->request('carol');
        $this->login('alice');

        self::assertSame(['pending' => 1, 'reattempts' => 1, 'total' => 2], $this->counts());
    }

    public function testDismissingARetryClearsItFromTheBell(): void
    {
        $id = $this->adminWithRequest();
        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        $this->call('POST', '/web/logout');
        $this->request('bob');
        $this->login('alice');

        $this->call('POST', '/web/account-requests/'.$id.'/dismiss');

        self::assertSame(204, $this->statusCode());
        self::assertSame(0, $this->counts()['total']);
        self::assertSame(1, $this->row('bob')['reattempts']);
        self::assertFalse($this->row('bob')['reattemptUnseen']);
    }

    public function testAMemberCannotReadTheBell(): void
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        $this->seedAndLogin('carol');

        $this->call('GET', '/web/account-requests/count');

        self::assertSame(403, $this->statusCode());
    }

    public function testADeletedRequestFreesTheIdentifiers(): void
    {
        $id = $this->adminWithRequest();
        $this->call('POST', '/web/account-requests/'.$id.'/reject');

        $this->call('DELETE', '/web/account-requests/'.$id);
        self::assertSame(204, $this->statusCode());
        $this->call('POST', '/web/logout');

        $this->request('bob');
        self::assertSame(202, $this->statusCode());
        $this->login('alice');
        self::assertSame('pending', $this->row('bob')['status']);
    }

    public function testAPendingRequestCanAlsoBeDeletedAndARejectedOneApproved(): void
    {
        $id = $this->adminWithRequest();
        $this->call('POST', '/web/account-requests/'.$id.'/reject');

        $this->call('POST', '/web/account-requests/'.$id.'/approve');
        self::assertSame(204, $this->statusCode());
        $this->call('POST', '/web/logout');
        $this->login('bob');
    }

    public function testFiveRefusedRequestsFromOneAddressBlockThatAddress(): void
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        for ($i = 1; $i <= 5; ++$i) {
            $this->request('user'.$i);
        }
        $this->login('alice');
        for ($i = 1; $i <= 5; ++$i) {
            $this->call('POST', '/web/account-requests/'.$this->idOfRequest('user'.$i).'/reject');
        }
        $this->call('POST', '/web/logout');

        $body = $this->request('another');

        self::assertSame(403, $this->statusCode());
        self::assertSame('registration_blocked', $body['error']);
        $this->login('alice');
        self::assertSame(0, $this->counts()['pending']);
    }

    public function testDeletingRefusedRequestsLiftsTheBlock(): void
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');
        for ($i = 1; $i <= 5; ++$i) {
            $this->request('user'.$i);
        }
        $this->login('alice');
        $ids = [];
        for ($i = 1; $i <= 5; ++$i) {
            $ids[$i] = $this->idOfRequest('user'.$i);
            $this->call('POST', '/web/account-requests/'.$ids[$i].'/reject');
        }
        $this->call('DELETE', '/web/account-requests/'.$ids[1]);
        $this->call('POST', '/web/logout');

        $this->request('another');

        self::assertContains($this->statusCode(), [202, 429]);
        self::assertNotSame(403, $this->statusCode());
    }

    public function testNoAddressIsStoredInClear(): void
    {
        $this->adminWithRequest();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $stored = $entityManager->getConnection()->fetchOne("SELECT request_origin FROM app_user WHERE username = 'bob'");

        self::assertIsString($stored);
        self::assertSame(64, \strlen($stored));
        self::assertStringNotContainsString('127.0.0.1', $stored);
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

    private function setReattempts(string $id, int $count): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->getConnection()->executeStatement('UPDATE app_user SET reattempts = :count WHERE id = :id', ['count' => $count, 'id' => $id]);
    }

    public function testTheFifthRetryStillCountsAndNotifies(): void
    {
        $id = $this->adminWithRequest();
        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        $this->setReattempts($id, 4);
        $this->call('POST', '/web/logout');

        $this->request('bob');

        self::assertSame(202, $this->statusCode());
        $this->login('alice');
        $row = $this->row('bob');
        self::assertSame(5, $row['reattempts']);
        self::assertTrue($row['reattemptUnseen']);
        self::assertTrue($row['reattemptsCapped']);
    }

    public function testAfterFiveRetriesFurtherOnesAreIgnoredSilently(): void
    {
        $id = $this->adminWithRequest();
        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        $this->setReattempts($id, 5);
        $this->call('POST', '/web/account-requests/'.$id.'/dismiss');
        $this->call('POST', '/web/logout');
        \App\Tests\Support\RecordingHub::reset();

        $body = $this->request('bob');

        self::assertSame(202, $this->statusCode());
        self::assertSame(['status' => 'pending'], $body);
        self::assertSame([], \App\Tests\Support\RecordingHub::$updates);
        $this->login('alice');
        $row = $this->row('bob');
        self::assertSame(5, $row['reattempts']);
        self::assertFalse($row['reattemptUnseen']);
        self::assertSame(0, $this->counts()['total']);
    }

    public function testDeletingTheRefusedRequestGivesAFreshStart(): void
    {
        $id = $this->adminWithRequest();
        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        $this->setReattempts($id, 5);
        $this->call('DELETE', '/web/account-requests/'.$id);
        $this->call('POST', '/web/logout');

        $this->request('bob');

        $this->login('alice');
        $row = $this->row('bob');
        self::assertSame('pending', $row['status']);
        self::assertSame(0, $row['reattempts']);
    }

    private function unverifiedRequest(string $name = 'bob'): string
    {
        $this->request($name);
        $users = self::getContainer()->get(\App\Repository\UserRepository::class);
        self::assertInstanceOf(\App\Repository\UserRepository::class, $users);
        $user = $users->findByLogin($name);
        self::assertNotNull($user);
        $verification = self::getContainer()->get(\App\Security\EmailVerification::class);
        self::assertInstanceOf(\App\Security\EmailVerification::class, $verification);

        return $verification->issue($user);
    }

    public function testARequestWhoseAddressIsNotConfirmedIsListedAsSuchAndLeavesTheBellAlone(): void
    {
        $this->seedUser('alice');
        $this->unverifiedRequest('bob');
        $this->request('carol');
        $this->login('alice');

        self::assertFalse($this->row('bob')['emailVerified']);
        self::assertTrue($this->row('carol')['emailVerified']);
        self::assertSame(1, $this->counts()['pending']);
    }

    public function testFollowingTheLinkConfirmsTheAddressAndTheRequestJoinsTheBell(): void
    {
        $this->seedUser('alice');
        $token = $this->unverifiedRequest('bob');

        $body = $this->call('POST', '/web/verify-email', ['token' => $token]);

        self::assertSame(200, $this->statusCode());
        self::assertSame(['status' => 'verified'], $body);
        $this->login('alice');
        self::assertTrue($this->row('bob')['emailVerified']);
        self::assertSame(1, $this->counts()['pending']);
    }

    public function testABadLinkIsRefusedWithoutSayingWhy(): void
    {
        $body = $this->call('POST', '/web/verify-email', ['token' => 'ver_'.str_repeat('0', 32).'_'.str_repeat('A', 43)]);

        self::assertSame(422, $this->statusCode());
        self::assertSame('invalid_verification', $body['error']);
    }

    public function testAnAdministratorMayStillDecideOnAnUnconfirmedRequest(): void
    {
        $this->seedUser('alice');
        $this->unverifiedRequest('bob');
        $this->login('alice');

        $this->call('POST', '/web/account-requests/'.$this->idOfRequest('bob').'/approve');

        self::assertSame(204, $this->statusCode());
    }

    public function testWithMailConfiguredANewRequestWaitsForItsAddressToBeConfirmed(): void
    {
        $original = [];
        foreach (['TERRILDB_MAIL_FROM' => 'terrildb@example.test', 'TERRILDB_PUBLIC_URL' => 'https://db.example.test', 'MAILER_DSN' => 'null://null'] as $name => $value) {
            $original[$name] = $_SERVER[$name] ?? null;
            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        try {
            $this->seedUser('alice');
            $this->request('bob');
            self::assertSame(202, $this->statusCode());
            $this->login('alice');

            self::assertFalse($this->row('bob')['emailVerified']);
            self::assertSame(0, $this->counts()['total']);
        } finally {
            foreach ($original as $name => $value) {
                if (null === $value) {
                    unset($_SERVER[$name], $_ENV[$name]);
                } else {
                    $_SERVER[$name] = $_ENV[$name] = $value;
                }
            }
        }
    }

    public function testWithoutMailNoConfirmationStepExists(): void
    {
        $this->seedUser('alice');
        $this->request('bob');
        $this->login('alice');

        self::assertTrue($this->row('bob')['emailVerified']);
        self::assertSame(1, $this->counts()['pending']);
    }

    public function testEveryChangeToTheRequestsTellsTheAdministratorsInRealTime(): void
    {
        $this->seedAndLogin('alice');
        $this->call('POST', '/web/logout');

        $this->request('bob');
        self::assertCount(1, \App\Tests\Support\RecordingHub::$updates, 'new request');

        $this->login('alice');
        $id = $this->idOfRequest('bob');
        $this->call('POST', '/web/account-requests/'.$id.'/reject');
        self::assertCount(2, \App\Tests\Support\RecordingHub::$updates, 'refusal');

        $this->call('POST', '/web/logout');
        $this->request('bob');
        self::assertCount(3, \App\Tests\Support\RecordingHub::$updates, 'retry after refusal');

        $this->login('alice');
        $this->call('POST', '/web/account-requests/'.$id.'/dismiss');
        self::assertCount(4, \App\Tests\Support\RecordingHub::$updates, 'dismissal');
        $this->call('DELETE', '/web/account-requests/'.$id);
        self::assertCount(5, \App\Tests\Support\RecordingHub::$updates, 'deletion');
    }

    public function testApprovingTellsTheOtherAdministratorsToo(): void
    {
        $id = $this->adminWithRequest();
        \App\Tests\Support\RecordingHub::reset();

        $this->call('POST', '/web/account-requests/'.$id.'/approve');

        self::assertCount(1, \App\Tests\Support\RecordingHub::$updates);
    }

    public function testConfirmingAnAddressTellsTheAdministratorsToo(): void
    {
        $this->seedUser('alice');
        $token = $this->unverifiedRequest('bob');
        \App\Tests\Support\RecordingHub::reset();

        $this->call('POST', '/web/verify-email', ['token' => $token]);

        self::assertCount(1, \App\Tests\Support\RecordingHub::$updates);
    }

    public function testAHubThatIsDownDoesNotStopARequestFromBeingFiled(): void
    {
        $this->seedUser('alice');
        \App\Tests\Support\RecordingHub::$failing = true;

        $this->request('bob');

        self::assertSame(202, $this->statusCode());
    }
}
