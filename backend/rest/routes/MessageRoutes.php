<?php

require_once __DIR__ . '/RouteHelper.php';
require_once __DIR__ . '/../services/MessageService.php';

class MessageRoutes
{
    public static function register(): void
    {
        // Every logged-in user can write messages; MessageService checks private channels and ownership
        RouteHelper::registerCrud('/messages', fn () => new MessageService(Flight::get('user')));

        // Messages of one channel, with the author's name; optional ?limit=&offset= pagination
        Flight::route('GET /channels/@id:[0-9]+/messages', function ($id) {
            Flight::json((new MessageService(Flight::get('user')))->getByChannel((int) $id, $_GET));
        });
    }
}
