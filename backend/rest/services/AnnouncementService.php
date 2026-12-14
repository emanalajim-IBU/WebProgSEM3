<?php

require_once __DIR__ . '/BaseService.php';
require_once __DIR__ . '/../dao/AnnouncementDao.php';

/**
 * Announcements are app-wide: every logged-in user sees all of them, only admins write them.
 * RoleMiddleware in AnnouncementRoutes lets only admins write; the rules here check again.
 */
class AnnouncementService extends BaseService
{
    private AnnouncementDao $announcementDao;

    public function __construct(?array $currentUser = null, ?AnnouncementDao $announcementDao = null, ?AccessPolicy $accessPolicy = null)
    {
        $this->announcementDao = $announcementDao ?? new AnnouncementDao();
        parent::__construct($this->announcementDao, $currentUser, $accessPolicy);
    }

    protected function entityName(): string
    {
        return 'Announcement';
    }

    /** All announcements, with the author's name, newest first. */
    public function listFiltered(array $query): array
    {
        return $this->announcementDao->getAllWithAuthor();
    }

    protected function checkCanModify(array $row): void
    {
        $this->requireAdmin();
    }

    private function requireAdmin(): void
    {
        if (!$this->access()->isAdmin()) {
            throw new ApiException('Only admins can write announcements', 403);
        }
    }

    protected function validate(array $data, bool $isCreate, ?int $id = null): array
    {
        $this->requireAdmin();
        $errors = [];
        $clean = [];

        // The author is the logged-in admin and cannot change; created_by in the body is ignored
        if ($isCreate) {
            $clean['created_by'] = $this->currentUserId();
        }

        $title = $this->readString($data, 'title', 200, $errors, $isCreate);
        if ($title !== null) {
            $clean['title'] = $title;
        }

        $content = $this->readString($data, 'content', 5000, $errors, $isCreate);
        if ($content !== null) {
            $clean['content'] = $content;
        }

        $this->throwIfErrors($errors);
        return $clean;
    }
}
