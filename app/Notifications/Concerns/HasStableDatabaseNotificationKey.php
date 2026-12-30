<?php

namespace App\Notifications\Concerns;

trait HasStableDatabaseNotificationKey
{
    public int $tries = 3;

    public int $backoff = 5;

    /** The business object identifying this notification occurrence. */
    public function databaseNotificationKey(): ?string
    {
        return 'booking:'.$this->booking->getKey();
    }
}
