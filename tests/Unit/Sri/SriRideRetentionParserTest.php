<?php

declare(strict_types=1);

use App\Domain\Sri\Parsers\SriRideRetentionParser;
use Tests\Support\Sri\AccessKeyFactory;
use Tests\Support\Sri\RidePdfFactory;

it('extrae importes IR e IVA del RIDE sin inferir códigos de retención', function (): void {
    $key = AccessKeyFactory::make(
        date: '04112026',
        type: '07',
        sequential: '000000014',
    );
    $retentions = app(SriRideRetentionParser::class)->parse(
        RidePdfFactory::twoTaxTypes($key),
        $key,
    );

    expect($retentions)->toHaveCount(2)
        ->and($retentions[0]->taxType)->toBe('IR')
        ->and($retentions[0]->retentionCode)->toBeNull()
        ->and($retentions[0]->baseCents)->toBe(89_365)
        ->and($retentions[0]->amountCents)->toBe(1_787)
        ->and($retentions[1]->taxType)->toBe('IVA')
        ->and($retentions[1]->retentionCode)->toBeNull()
        ->and($retentions[1]->baseCents)->toBe(13_405)
        ->and($retentions[1]->amountCents)->toBe(4_022)
        ->and($retentions[0]->supportDocumentType)->toBe('01')
        ->and($retentions[0]->supportDocumentNumber)->toBe('001-001-000000013')
        ->and($retentions[0]->supportDocumentDate)->toBe('2026-11-04');
});
