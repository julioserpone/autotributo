<?php

declare(strict_types=1);

namespace App\Domain\Sri\Enums;

enum SriSyncFlow: string
{
    case Received = 'received';
    case Issued = 'issued';

    public function robotValue(): string
    {
        return match ($this) {
            self::Received => 'recibidos',
            self::Issued => 'emitidos',
        };
    }

    /**
     * @return list<string>
     */
    public function defaultDocumentTypes(): array
    {
        return match ($this) {
            self::Received => SriDocumentType::syncableCodes(),
            self::Issued => SriDocumentType::codes(),
        };
    }
}
