<?php

declare(strict_types=1);

namespace App\Enum;

enum GaugeLevelEnum: string
{
    case OK = 'ok';
    case WARNING = 'warning';
    case DANGER = 'danger';
}
