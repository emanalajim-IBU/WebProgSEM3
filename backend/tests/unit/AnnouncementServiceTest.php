<?php

use PHPUnit\Framework\MockObject\MockObject;

/** AnnouncementService: everyone sees every announcement, only admins write; the author comes from the token. */
class AnnouncementServiceTest extends ServiceTestCase
{
    private AnnouncementDao&MockObject $dao;

    protected function setUp(): void
    {
        $this->dao = $this->createMock(AnnouncementDao::class);
    }

    private function service(array $user): AnnouncementService
    {
        return new AnnouncementService($user, $this->dao, $this->policy($user));
    }

    private const ROW = ['announcement_id' => 5, 'created_by' => 1, 'title' => 'Lift', 'content' => 'Out of service'];
    private const OTHERS = [TestUsers::ANA, TestUsers::MARKO, TestUsers::LIAM];

    public function test_an_admin_creates_and_is_the_author(): void
    {
        $this->dao->expects($this->once())->method('insert')
            ->with(['created_by' => 1, 'title' => 'Lift', 'content' => 'Out of service'])
            ->willReturn(5);
        $this->dao->method('getById')->willReturn(self::ROW);

        $this->service(TestUsers::ADMIN)->create(['created_by' => 3, 'building_id' => 1, 'title' => 'Lift', 'content' => 'Out of service']);
    }

    public function test_an_admin_updates_and_deletes(): void
    {
        $this->dao->method('getById')->willReturn(self::ROW);
        $this->dao->expects($this->once())->method('update')->with(5, ['title' => 'Lift fixed']);
        $this->dao->expects($this->once())->method('delete')->with(5);

        $this->service(TestUsers::ADMIN)->update(5, ['title' => 'Lift fixed']);
        $this->service(TestUsers::ADMIN)->delete(5);
    }

    public function test_managers_workers_and_residents_cannot_write(): void
    {
        $this->dao->method('getById')->willReturn(self::ROW);
        $this->dao->expects($this->never())->method('insert');
        $this->dao->expects($this->never())->method('update');
        $this->dao->expects($this->never())->method('delete');

        foreach (self::OTHERS as $user) {
            $service = $this->service($user);
            foreach ([
                fn () => $service->create(['title' => 'Party', 'content' => 'Tonight']),
                fn () => $service->update(5, ['title' => 'Mine']),
                fn () => $service->delete(5),
            ] as $write) {
                try {
                    $write();
                    $this->fail('Expected ApiException for ' . $user['role']);
                } catch (ApiException $e) {
                    $this->assertSame(403, $e->getStatus());
                }
            }
        }
    }

    public function test_every_role_reads_every_announcement(): void
    {
        $this->dao->method('getAllWithAuthor')->willReturn([self::ROW]);
        $this->dao->method('getById')->willReturn(self::ROW);

        foreach ([TestUsers::ADMIN, ...self::OTHERS] as $user) {
            $this->assertSame([self::ROW], $this->service($user)->listFiltered([]));
            $this->assertSame(self::ROW, $this->service($user)->getById(5));
        }
    }
}
