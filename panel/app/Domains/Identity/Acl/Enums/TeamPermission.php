<?php

declare(strict_types=1);

namespace App\Domains\Identity\Acl\Enums;

enum TeamPermission: string
{
    case DomainsManage = 'domains.manage';
    case DeploymentsManage = 'deployments.manage';
    case FilesManage = 'files.manage';
    case FtpManage = 'ftp.manage';
    case DatabasesManage = 'databases.manage';
    case BackupsManage = 'backups.manage';
    case MailManage = 'mail.manage';
    case SecurityManage = 'security.manage';
}
