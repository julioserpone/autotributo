<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Actions;

use App\Domain\Audit\Actions\RecordAudit;
use App\Domain\Companies\Models\Company;
use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Reporting\Jobs\GenerateDeclarationExportJob;
use App\Domain\Reporting\Models\Export;
use App\Domain\Reporting\Support\DeclarationExportName;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Encola la generación del PDF o Excel de una declaración (F5-08 / US-27).
 *
 * La solicitud crea (o reutiliza si sigue en cola) la fila de `exports` y
 * despacha el job en la cola `reports`. El artefacto se descarga después por
 * una URL firmada con expiración. Cada solicitud queda auditada como evento
 * `export`.
 */
final readonly class RequestDeclarationExport
{
    public function __construct(private RecordAudit $audit) {}

    public function handle(
        Company $company,
        TaxDeclaration $declaration,
        User $user,
        string $format,
    ): Export {
        $type = DeclarationExportName::typeForFormat($format);

        [$export, $shouldDispatch] = DB::transaction(function () use ($company, $declaration, $user, $type, $format): array {
            $active = Export::query()
                ->where('company_id', $company->id)
                ->where('tax_declaration_id', $declaration->id)
                ->where('type', $type)
                ->whereIn('status', [Export::STATUS_QUEUED, Export::STATUS_PROCESSING])
                ->orderByDesc('id')
                ->first();

            if ($active instanceof Export) {
                return [$active, false];
            }

            $created = Export::query()->create([
                'tenant_id' => $declaration->tenant_id,
                'company_id' => $company->id,
                'tax_declaration_id' => $declaration->id,
                'user_id' => $user->id,
                'type' => $type,
                'status' => Export::STATUS_QUEUED,
                'disk' => (string) config('reports.disk', 'exports'),
            ]);

            $this->audit->handle(
                'export',
                $declaration,
                [],
                [
                    'export_id' => $created->public_id,
                    'format' => $format,
                    'status' => Export::STATUS_QUEUED,
                ],
                $user->id,
                (int) $declaration->tenant_id,
            );

            return [$created, true];
        });

        if ($shouldDispatch) {
            GenerateDeclarationExportJob::dispatch($export->id)->onQueue('reports');
        }

        return $export->refresh();
    }
}
