<?php

declare(strict_types=1);

namespace App\Domains\Identity\Enums;

enum UserRole: string
{
    case Admin = 'admin';
    case Reseller = 'reseller';
    case User = 'user';
    case TeamMember = 'team_member';
}
