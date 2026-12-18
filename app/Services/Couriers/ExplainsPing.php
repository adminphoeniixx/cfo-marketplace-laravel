<?php

namespace App\Services\Couriers;

/**
 * A courier client that can say why its last ping failed.
 *
 * "The courier refused these credentials" sends somebody back to the courier's
 * panel to copy the same token again. The courier usually said more than that
 * — a 401 for a bad token, a 404 for the wrong host, a token that belongs to
 * the other environment — and this is how that reaches the admin panel.
 */
interface ExplainsPing
{
    /** Why the last ping() returned false, in words an admin can act on. */
    public function pingFailure(): ?string;
}
