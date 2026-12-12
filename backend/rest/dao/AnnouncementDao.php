<?php

require_once __DIR__ . '/BaseDao.php';

class AnnouncementDao extends BaseDao
{
    public function __construct()
    {
        parent::__construct('announcements', 'announcement_id', ['created_by', 'title', 'content']);
    }

    /** All announcements with the author's name, newest first. */
    public function getAllWithAuthor(): array
    {
        return $this->query(
            'SELECT a.announcement_id, a.created_by, a.title, a.content, COALESCE(u.full_name, \'Deleted user\') AS full_name
             FROM announcements a
             LEFT JOIN users u ON u.user_id = a.created_by
             ORDER BY a.announcement_id DESC'
        );
    }
}
