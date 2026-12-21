<?php

namespace App\Services\Couriers;

use RuntimeException;

/**
 * The courier did not give an answer, so nobody knows whether it booked.
 *
 * Kept apart from a refusal because the next move is the opposite one. A
 * refused parcel can go to another courier; one that timed out may already
 * have a label, and offering it elsewhere puts two vans on one box.
 */
class CourierUnreachable extends RuntimeException {}
