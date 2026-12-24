<?php

namespace Sait\Rtc\Laravel;

use Sait\Rtc\Rtc;

/** Rtc with the settings of config/rtc.php, and the users of Laravel */
class RtcManager extends Rtc
{
    /** @var callable|null */
    private $contacts = null;
    /** @var callable|null */
    private $name = null;

    /**
     * Who a user may see, call and message. Without this: everyone.
     *
     * @param callable $contacts gets the user, returns ids
     */
    public function contactsUsing(callable $contacts): void
    {
        $this->contacts = $contacts;
    }

    /** @param callable $name gets the user, returns the name that others see */
    public function nameUsing(callable $name): void
    {
        $this->name = $name;
    }

    public function tokenFor($user): string
    {
        $contacts = $this->contacts ? $this->list(($this->contacts)($user)) : null;
        $name = $this->name ? ($this->name)($user) : ($user->name ?? $user->getAuthIdentifier());
        return $this->token($user->getAuthIdentifier(), (string) $name, $contacts);
    }

    /** Call this when the contacts of a user change while they are online */
    public function refreshContacts($user): bool
    {
        return $this->setContacts($user->getAuthIdentifier(), $this->contacts ? $this->list(($this->contacts)($user)) : null);
    }

    private function list($ids): array
    {
        return is_array($ids) ? $ids : collect($ids)->all();
    }
}
