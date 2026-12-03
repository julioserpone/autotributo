<?php

declare(strict_types=1);

namespace App\Domain\Sri\Enums;

enum SriIssuedStatus: string
{
    case Authorized = 'AUT';
    case NotAuthorized = 'NAT';
    case Processing = 'PPR';

    public function documentStatus(): string
    {
        return match ($this) {
            self::Authorized => 'authorized',
            self::NotAuthorized => 'rejected',
            self::Processing => 'pending',
        };
    }

    public function slug(): string
    {
        return match ($this) {
            self::Authorized => 'autorizados',
            self::NotAuthorized => 'no-autorizados',
            self::Processing => 'por-procesar',
        };
    }
}
