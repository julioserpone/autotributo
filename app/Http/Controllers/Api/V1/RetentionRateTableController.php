<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fiscal\Actions\ActivateRetentionTable;
use App\Domain\Fiscal\Actions\CopyRetentionTable;
use App\Domain\Fiscal\Actions\CreateRetentionTable;
use App\Domain\Fiscal\Actions\DeleteRetentionTable;
use App\Domain\Fiscal\Actions\DiffRetentionTables;
use App\Domain\Fiscal\Actions\ReplaceRetentionTableRows;
use App\Domain\Fiscal\Catalogs\RetentionSpreadsheetReader;
use App\Domain\Fiscal\Data\RetentionTableRow;
use App\Domain\Fiscal\Enums\RetentionRateKind;
use App\Domain\Fiscal\Enums\RetentionTableStatus;
use App\Domain\Fiscal\Enums\RetentionTaxType;
use App\Domain\Fiscal\Models\RetentionRateTable;
use App\Http\Controllers\Controller;
use App\Http\Requests\Fiscal\ActivateRetentionTableRequest;
use App\Http\Requests\Fiscal\CopyRetentionTableRequest;
use App\Http\Requests\Fiscal\PreviewRetentionTableRequest;
use App\Http\Requests\Fiscal\StoreRetentionTableRequest;
use App\Http\Requests\Fiscal\UpdateRetentionTableSourceRequest;
use App\Http\Resources\RetentionRateTableResource;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

final class RetentionRateTableController extends Controller
{
    public function __construct(
        private readonly RetentionSpreadsheetReader $reader,
        private readonly DiffRetentionTables $diff,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', RetentionRateTable::class);

        $query = RetentionRateTable::query()->with(['rates.options'])->orderByDesc('effective_from');

        $taxType = trim((string) $request->query('tax_type', ''));

        if ($taxType !== '') {
            $query->where('tax_type', $taxType);
        }

        $status = trim((string) $request->query('status', ''));

        if ($status !== '') {
            $query->where('status', $status);
        }

        return RetentionRateTableResource::collection($query->get())
            ->additional(['meta' => ['count' => $query->count()]])
            ->response();
    }

    public function show(RetentionRateTable $retentionTable): JsonResponse
    {
        Gate::authorize('view', $retentionTable);

        return (new RetentionRateTableResource($retentionTable->load(['rates.options'])))->response();
    }

    public function preview(PreviewRetentionTableRequest $request): JsonResponse
    {
        Gate::authorize('manage', RetentionRateTable::class);

        $taxType = RetentionTaxType::from($request->validated('tax_type'));
        $file = $request->file('file');
        $path = $file->getRealPath();

        $sheet = $request->validated('sheet');
        $parsed = $this->reader->read($path, is_string($sheet) && $sheet !== '' ? $sheet : null);

        $effectiveFrom = $request->validated('effective_from')
            ? Carbon::parse($request->validated('effective_from'))->startOfMonth()
            : $parsed['effective_from'];

        if ($effectiveFrom === null) {
            return response()->json([
                'message' => 'No se pudo determinar la fecha de vigencia. Indíquela manualmente.',
            ], 422);
        }

        $baseline = null;

        if ($request->validated('baseline_table_id')) {
            $baseline = RetentionRateTable::query()->find($request->validated('baseline_table_id'));
        } else {
            $baseline = RetentionRateTable::query()
                ->where('tax_type', $taxType->value)
                ->where('status', 'active')
                ->where('effective_from', '<', $effectiveFrom->toDateString())
                ->orderByDesc('effective_from')
                ->first();
        }

        /** @var RetentionRateTable|null $baseline */
        $diff = $this->diff->handle($baseline, $parsed['rows']);

        $rows = array_map(
            static fn ($row): array => [
                'code' => $row->code,
                'label' => $row->label,
                'form_103_field' => $row->form103Field,
                'rate' => $row->rate,
                'kind' => $row->kind->value,
                'rate_expression' => $row->rateExpression,
                'changed' => $row->changedInPublication,
                'options' => $row->options,
            ],
            $parsed['rows'],
        );

        return response()->json([
            'data' => [
                'tax_type' => $taxType->value,
                'effective_from' => $effectiveFrom->toDateString(),
                'sheet' => $parsed['sheet'],
                'sheets' => $parsed['sheets'],
                'notes' => $parsed['notes'],
                'row_count' => count($rows),
                'rows' => $rows,
                'diff' => $diff,
                'baseline_table_id' => $baseline?->id,
                'source_file_name' => $file->getClientOriginalName(),
                'source_checksum' => hash_file('sha256', $path),
            ],
        ]);
    }

    public function store(StoreRetentionTableRequest $request): JsonResponse
    {
        Gate::authorize('manage', RetentionRateTable::class);

        $taxType = RetentionTaxType::from($request->validated('tax_type'));
        $effectiveFrom = Carbon::parse($request->validated('effective_from'))->startOfMonth();

        /** @var list<RetentionTableRow> $rows */
        $rows = array_map(
            static fn (array $row): RetentionTableRow => new RetentionTableRow(
                code: (string) $row['code'],
                label: (string) $row['label'],
                form103Field: $row['form_103_field'] ?? null,
                rate: $row['rate'] ?? null,
                kind: RetentionRateKind::from((string) ($row['kind'] ?? 'fixed')),
                rateExpression: $row['rate_expression'] ?? null,
                changedInPublication: (bool) ($row['changed'] ?? false),
                legalBasis: $row['legal_basis'] ?? null,
                options: $row['options'] ?? [],
            ),
            $request->validated('rows'),
        );

        try {
            $table = app(CreateRetentionTable::class)->handle(
                taxType: $taxType,
                effectiveFrom: CarbonImmutable::parse($effectiveFrom->toDateString()),
                name: (string) $request->validated('name'),
                rows: $rows,
                sourceFileName: $request->validated('source_file_name'),
                sourceChecksum: $request->validated('source_checksum'),
                user: $request->user(),
                notes: $request->validated('notes'),
                status: RetentionTableStatus::Draft,
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return (new RetentionRateTableResource($table->load(['rates.options'])))->response()->setStatusCode(201);
    }

    public function copy(CopyRetentionTableRequest $request): JsonResponse
    {
        Gate::authorize('manage', RetentionRateTable::class);

        /** @var RetentionRateTable $source */
        $source = RetentionRateTable::query()->with(['rates.options'])->findOrFail($request->validated('source_table_id'));
        $effectiveFrom = CarbonImmutable::parse($request->validated('effective_from'))->startOfMonth();

        try {
            $table = app(CopyRetentionTable::class)->handle(
                source: $source,
                effectiveFrom: $effectiveFrom,
                name: $request->validated('name'),
                user: $request->user(),
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return (new RetentionRateTableResource($table->load(['rates.options'])))->response()->setStatusCode(201);
    }

    public function updateSource(UpdateRetentionTableSourceRequest $request, RetentionRateTable $retentionTable): JsonResponse
    {
        Gate::authorize('manage', $retentionTable);

        $file = $request->file('file');
        $path = $file->getRealPath();
        $sheet = $request->validated('sheet');
        $parsed = $this->reader->read($path, is_string($sheet) && $sheet !== '' ? $sheet : null);

        $effectiveFrom = $request->validated('effective_from')
            ? Carbon::parse($request->validated('effective_from'))->startOfMonth()
            : $retentionTable->effective_from;

        if ($effectiveFrom->toDateString() !== $retentionTable->effective_from->toDateString()) {
            return response()->json([
                'message' => 'La fecha de vigencia no puede cambiar al actualizar la fuente. Copie la tabla a un mes nuevo.',
            ], 422);
        }

        $rows = $parsed['rows'];

        try {
            $table = app(ReplaceRetentionTableRows::class)->handle(
                table: $retentionTable,
                rows: $rows,
                sourceFileName: $file->getClientOriginalName(),
                sourceChecksum: hash_file('sha256', $path) ?: null,
                user: $request->user(),
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return (new RetentionRateTableResource($table->load(['rates.options'])))->response();
    }

    public function activate(ActivateRetentionTableRequest $request, RetentionRateTable $retentionTable): JsonResponse
    {
        Gate::authorize('manage', $retentionTable);

        try {
            $table = app(ActivateRetentionTable::class)->handle($retentionTable, $request->user());
        } catch (\InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return (new RetentionRateTableResource($table->load(['rates.options'])))->response();
    }

    public function destroy(RetentionRateTable $retentionTable): JsonResponse
    {
        Gate::authorize('manage', $retentionTable);

        try {
            app(DeleteRetentionTable::class)->handle($retentionTable);
        } catch (\InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json(['data' => ['deleted' => true]]);
    }
}
