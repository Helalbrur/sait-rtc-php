<?php

namespace Sait\Rtc\Laravel;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void contactsUsing(callable $contacts)
 * @method static void nameUsing(callable $name)
 * @method static bool notify(int|string $userId, mixed $data)
 * @method static bool disconnect(int|string $userId)
 * @method static bool refreshContacts($user)
 * @method static string tokenFor($user)
 */
class Rtc extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return RtcManager::class;
    }
}
