<?php

namespace App\Enums;

/**
 * A suggested change to a shared catalog book, waiting for a super admin.
 */
enum CorrectionStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
}
