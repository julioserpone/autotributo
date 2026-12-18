<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\FiscalDocuments\Models\RetentionLine;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Http\Controllers\Controller;
use App\Http\Resources\FiscalDocumentResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bandeja de comprobantes del tenant (F4-05).
 *
 * Listado paginado por cursor (recomendado para grandes volúmenes) con filtros
 * por empresa, estado, tipo de comprobante, emisor y rango de fechas.
 */
final class FiscalDocumentController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', FiscalDocument::class);

        $query = FiscalDocument::query()
            ->withCount([
                'items as iva_nature_items_count',
                'items as iva_nature_confirmed_count' => static fn (Builder $builder): Builder => $builder
                    ->where('iva_nature_status', FiscalDocumentItem::IVA_NATURE_CONFIRMED)
                    ->whereNotNull('iva_nature'),
            ])
            ->orderByDesc('issue_date')
            ->orderByDesc('id');

        $filters = (array) $request->input('filter', []);

        $direction = trim((string) ($filters['direction'] ?? $request->query('direction', '')));

        if (in_array($direction, [FiscalDocument::DIRECTION_RECEIVED, FiscalDocument::DIRECTION_ISSUED], true)) {
            $query->where('direction', $direction);
        }

        $companyId = $filters['company_id'] ?? $request->query('company_id');

        if ($companyId !== null && $companyId !== '') {
            $company = is_numeric($companyId)
                ? Company::query()->find((int) $companyId)
                : Company::query()->where('public_id', (string) $companyId)->first();

            if ($company !== null) {
                $query->where('company_id', $company->id);
            }
        }

        $status = trim((string) ($filters['status'] ?? $request->query('status', '')));

        if ($status !== '') {
            $query->where('status', $status);
        }

        $documentType = trim((string) ($filters['document_type'] ?? $request->query('document_type', '')));

        if ($documentType !== '' && SriDocumentType::tryFrom($documentType) !== null) {
            $query->where('document_type', $documentType);
        }

        $issuer = trim((string) ($filters['issuer'] ?? $request->query('issuer', '')));

        if ($issuer !== '') {
            $query->where(function (Builder $builder) use ($issuer): void {
                $builder->where('issuer_name', 'like', "%{$issuer}%")
                    ->orWhere('issuer_ruc', 'like', "%{$issuer}%")
                    ->orWhere('access_key', 'like', "%{$issuer}%");
            });
        }

        $dateFrom = trim((string) ($filters['date_from'] ?? $request->query('date_from', '')));

        if ($dateFrom !== '') {
            $query->whereDate('issue_date', '>=', $dateFrom);
        }

        $dateTo = trim((string) ($filters['date_to'] ?? $request->query('date_to', '')));

        if ($dateTo !== '') {
            $query->whereDate('issue_date', '<=', $dateTo);
        }

        $ivaNature = trim((string) ($filters['iva_nature'] ?? $request->query('iva_nature', '')));

        if ($ivaNature === 'pending') {
            $query->whereHas('items', fn (Builder $builder): Builder => $this->pendingIvaNature($builder));
        } elseif ($ivaNature === 'complete') {
            $query->whereHas('items')
                ->whereDoesntHave('items', fn (Builder $builder): Builder => $this->pendingIvaNature($builder));
        }

        $perPage = max(1, min((int) $request->integer('per_page', 25), 100));

        return FiscalDocumentResource::collection(
            $query->cursorPaginate($perPage, ['*'], 'cursor', $request->query('cursor')),
        );
    }

    /**
     * @param  Builder<FiscalDocumentItem>  $builder
     * @return Builder<FiscalDocumentItem>
     */
    private function pendingIvaNature(Builder $builder): Builder
    {
        return $builder->where(function (Builder $nested): void {
            $nested->whereNull('iva_nature')
                ->orWhere('iva_nature_status', '!=', FiscalDocumentItem::IVA_NATURE_CONFIRMED);
        });
    }

    public function show(FiscalDocument $fiscal_document): FiscalDocumentResource
    {
        Gate::authorize('view', $fiscal_document);

        return new FiscalDocumentResource($fiscal_document->load([
            'items.expenseCategory',
            'items.classification',
            'items.taxes',
            'items.ivaNatureReviewer',
            'items.ivaNatureRule',
            'taxes',
            'retentions.retentionRate',
        ]));
    }

    public function supportingDocument(
        FiscalDocument $fiscal_document,
        RetentionLine $retention_line,
    ): FiscalDocumentResource {
        Gate::authorize('view', $fiscal_document);
        abort_unless($fiscal_document->document_type === SriDocumentType::Withholding, 404);
        abort_unless($retention_line->fiscal_document_id === $fiscal_document->id, 404);

        $supportingDocumentType = $retention_line->support_document_type;
        $supportingDocumentNumber = $retention_line->document_number;
        abort_if($supportingDocumentType === null || $supportingDocumentNumber === null, 404);
        abort_unless(preg_match('/^\d{3}-?\d{3}-?\d{9}$/', $supportingDocumentNumber) === 1, 404);

        $documentType = SriDocumentType::tryFrom($supportingDocumentType);
        abort_if($documentType === null, 404);

        $documentNumber = str_replace('-', '', $supportingDocumentNumber);
        $company = Company::query()->find($fiscal_document->company_id);

        abort_if($company === null, 404);

        // El emisor del comprobante de sustento es, en los emitidos, el
        // receptor de la retención. Ese dato no lo trae el reporte del portal
        // (la fila quedó con `receiver_ruc = null`) ni el `docSustento` del
        // XML, así que no se puede exigir. La pertenencia se garantiza por la
        // empresa y, en el flujo emitido, por el receptor de la factura: el
        // proveedor emitió la factura a la empresa que practicó la retención.
        $query = FiscalDocument::query()
            ->where('company_id', $fiscal_document->company_id)
            ->where('document_type', $documentType->value)
            ->where('establishment', substr($documentNumber, 0, 3))
            ->where('emission_point', substr($documentNumber, 3, 3))
            ->where('sequential', substr($documentNumber, 6, 9));

        if ($fiscal_document->direction === FiscalDocument::DIRECTION_ISSUED) {
            $companyRuc = (string) $company->ruc;

            $query->where('direction', FiscalDocument::DIRECTION_RECEIVED)
                ->where(function (Builder $builder) use ($companyRuc): void {
                    $builder->where('receiver_ruc', $companyRuc)
                        ->orWhereNull('receiver_ruc');
                });
        } else {
            $expectedIssuerRuc = $fiscal_document->issuer_ruc;

            abort_if($expectedIssuerRuc === null || $expectedIssuerRuc === '', 404);

            $query->where('issuer_ruc', $expectedIssuerRuc);
        }

        if ($retention_line->support_document_date !== null) {
            $query->whereDate('issue_date', $retention_line->support_document_date->toDateString());
        }

        $supportingDocument = $query->firstOrFail();

        return new FiscalDocumentResource($supportingDocument->load([
            'items.expenseCategory',
            'items.classification',
            'items.taxes',
            'items.ivaNatureReviewer',
            'items.ivaNatureRule',
            'taxes',
            'retentions.retentionRate',
        ]));
    }

    public function ride(FiscalDocument $fiscal_document): StreamedResponse
    {
        Gate::authorize('view', $fiscal_document);

        abort_if($fiscal_document->ride_path === null, 404);

        $disk = Storage::disk((string) config('sri.robot.output_disk', 'sri'));
        abort_unless($disk->exists($fiscal_document->ride_path), 404);

        return $disk->download(
            $fiscal_document->ride_path,
            $fiscal_document->access_key.'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }
}
