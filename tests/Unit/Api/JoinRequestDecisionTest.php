<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Api;

use Lanlist\Api\V1\ModeratorController;
use Lanlist\Tests\Support\ActionTestCase;

/** Approving or rejecting a join request emails the user who asked. */
final class JoinRequestDecisionTest extends ActionTestCase
{
    /** @param array<string, mixed> $overrides */
    private function scriptRequest(array $overrides = []): void
    {
        $this->db->on('/FROM organization_join_requests r JOIN users u/', [array_merge([
            'id' => 5, 'organization' => 319, 'uid' => 42, 'username' => 'newbie',
            'email' => 'newbie@example.com', 'deletedAt' => null, 'organizerTitle' => 'Test Organizer',
        ], $overrides)]);
    }

    public function testApproveAddsTheUserAndEmailsThem(): void
    {
        $this->loginAs('mod', ['JOIN_REQUESTS'], 7);
        $this->scriptRequest();

        (new ModeratorController())->approveJoinRequest(5);

        $writes = $this->db->writes();
        $this->assertStringStartsWith('UPDATE users u SET u.organization', $writes[0]['sql']);
        $this->assertSame('DELETE FROM organization_join_requests WHERE id = :id', $writes[1]['sql']);

        $mail = $this->sentMail();
        $this->assertCount(1, $mail, json_encode($this->appLog()));
        $this->assertSame('newbie@example.com', $mail[0]['to']);
        $this->assertSame('lanlist.info - You have joined Test Organizer', $mail[0]['subject']);
        $this->assertStringStartsWith('email.joinRequestDecision.tpl', $mail[0]['content']);
        $this->assertStringContainsString('"approved":true', $mail[0]['content']);
    }

    public function testDenyEmailsTheUser(): void
    {
        $this->loginAs('mod', ['JOIN_REQUESTS'], 7);
        $this->scriptRequest();

        (new ModeratorController())->denyJoinRequest(5);

        $writes = array_column($this->db->writes(), 'sql');
        $this->assertSame(['DELETE FROM organization_join_requests WHERE id = :id'], $writes);

        $mail = $this->sentMail();
        $this->assertCount(1, $mail);
        $this->assertSame('newbie@example.com', $mail[0]['to']);
        $this->assertSame('lanlist.info - Your request to join Test Organizer was not approved', $mail[0]['subject']);
        $this->assertStringContainsString('"approved":false', $mail[0]['content']);
    }

    public function testDeletedUserIsNotEmailed(): void
    {
        $this->loginAs('mod', ['JOIN_REQUESTS'], 7);
        $this->scriptRequest(['email' => '', 'deletedAt' => '2026-12-01 00:00:00']);

        (new ModeratorController())->denyJoinRequest(5);

        $this->assertSame([], $this->sentMail());
    }
}
