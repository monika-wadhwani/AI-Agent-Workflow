<?php

namespace App\Enums;

enum StepStatus: string
{
    case Pending = 'pending';
    case WaitingApproval = 'waiting_approval';
    case Approved = 'approved';
    case Completed = 'completed';
    case Failed = 'failed';
    case Rejected = 'rejected';
    case Expired = 'expired';
}
