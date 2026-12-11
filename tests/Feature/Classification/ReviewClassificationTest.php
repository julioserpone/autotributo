<?php

declare(strict_types=1);

use App\Domain\Classification\Actions\BulkReviewClassifications;
use App\Domain\Classification\Actions\ReviewClassification;
use App\Domain\Classification\Data\ClassificationReviewData;
use App\Domain\Classification\Enums\ClassificationMethod;
use App\Domain\Classification\Enums\ClassificationStatus;
use App\Domain\Classification\Enums\ReviewDecision;
use App\Domain\Classification\Models\Classification;
use App\Domain\Classification\Models\ExpenseCategory;
use App\Domain\Companies\Models\Company;
use App\Domain\FiscalDocuments\Models\FiscalDocument;
use App\Domain\FiscalDocuments\Models\FiscalDocumentItem;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create(['slug' => 'review-classification']);
    app(TenantContext::class)->initialize($this->tenant);

    $this->company = Company::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->document = FiscalDocument::factory()->create([
        'tenant_id' => $this->tenant->id,
        'company_id' => $this->company->id,
    ]);

    $this->category = ExpenseCategory::query()->create([
        'code' => 'review-cat-'.Str::lower(Str::random(6)),
        'name' => 'Categoría de revisión',
        'valid_from' => '2026-01-01',
        'source' => 'test',
    ]);

    $this->actor = User::factory()->create();
});

afterEach(function (): void {
    app(TenantContext::class)->end();
});

/**
 * Crea un ítem con su clasificación sugerida.
 */
function reviewClassificationFixture(float $confidence, ClassificationMethod $method = ClassificationMethod::Llm): Classification
{
    $item = FiscalDocumentItem::query()->create([
        'tenant_id' => test()->tenant->id,
        'fiscal_document_id' => test()->document->id,
        'line_number' => (int) FiscalDocumentItem::query()->where('fiscal_document_id', test()->document->id)->max('line_number') + 1,
        'description' => 'Ítem a revisar',
        'normalized_description' => 'item a revisar',
        'classification_status' => FiscalDocumentItem::STATUS_REVIEW,
    ]);

    return Classification::query()->create([
        'tenant_id' => test()->tenant->id,
        'fiscal_document_item_id' => $item->id,
        'expense_category_id' => test()->category->id,
        'method' => $method,
        'confidence' => $confidence,
        'status' => ClassificationStatus::NeedsReview,
    ]);
}

it('acepta una clasificación y la deja manual con la categoría elegida', function (): void {
    $classification = reviewClassificationFixture(0.4);

    $result = app(ReviewClassification::class)->handle(
        $classification,
        new ClassificationReviewData(ReviewDecision::Accept),
        $this->actor,
    );

    $item = $result->fiscal_documentItem;

    expect($result->status)->toBe(ClassificationStatus::Accepted)
        ->and($result->reviewed_by)->toBe($this->actor->id)
        ->and($result->reviewed_at)->not->toBeNull()
        ->and($item->classification_status)->toBe(FiscalDocumentItem::STATUS_MANUAL)
        ->and($item->expense_category_id)->toBe($this->category->id);
});

it('rechaza una clasificación y deja el ítem pendiente sin categoría', function (): void {
    $classification = reviewClassificationFixture(0.9);

    $result = app(ReviewClassification::class)->handle(
        $classification,
        new ClassificationReviewData(ReviewDecision::Reject),
        $this->actor,
    );

    expect($result->status)->toBe(ClassificationStatus::Rejected)
        ->and($result->fiscal_documentItem->classification_status)->toBe(FiscalDocumentItem::STATUS_PENDING)
        ->and($result->fiscal_documentItem->expense_category_id)->toBeNull();
});

it('revierte una revisión devolviendo el ítem a su estado automático', function (): void {
    $highConfidence = reviewClassificationFixture(0.9);
    $reverted = app(ReviewClassification::class)->handle(
        $highConfidence,
        new ClassificationReviewData(ReviewDecision::Revert),
        $this->actor,
    );

    expect($reverted->status)->toBe(ClassificationStatus::Suggested)
        ->and($reverted->reviewed_by)->toBeNull()
        ->and($reverted->fiscal_documentItem->classification_status)->toBe(FiscalDocumentItem::STATUS_AUTO);

    $lowConfidence = reviewClassificationFixture(0.5);
    $stillReview = app(ReviewClassification::class)->handle(
        $lowConfidence,
        new ClassificationReviewData(ReviewDecision::Revert),
        $this->actor,
    );

    expect($stillReview->status)->toBe(ClassificationStatus::NeedsReview)
        ->and($stillReview->fiscal_documentItem->classification_status)->toBe(FiscalDocumentItem::STATUS_REVIEW);
});

it('revierte una clasificación hecha por regla como automática', function (): void {
    $byRule = reviewClassificationFixture(0.2, ClassificationMethod::Rule);

    $reverted = app(ReviewClassification::class)->handle(
        $byRule,
        new ClassificationReviewData(ReviewDecision::Revert),
        $this->actor,
    );

    expect($reverted->status)->toBe(ClassificationStatus::Suggested)
        ->and($reverted->fiscal_documentItem->classification_status)->toBe(FiscalDocumentItem::STATUS_AUTO);
});

it('revisa un lote informando los ids no encontrados', function (): void {
    $first = reviewClassificationFixture(0.9);
    $second = reviewClassificationFixture(0.9);

    $result = app(BulkReviewClassifications::class)->handle(
        [$first->id, $second->id, 999999],
        new ClassificationReviewData(ReviewDecision::Accept),
        $this->actor,
    );

    expect($result->updated)->toBe(2)
        ->and($result->failed)->toBe([['id' => 999999, 'reason' => 'not_found']]);
});

it('informa el fallo de una fila del lote sin revertir las demás', function (): void {
    Log::spy();

    $broken = reviewClassificationFixture(0.9);
    $healthy = reviewClassificationFixture(0.9);
    $brokenItemId = (int) $broken->fiscal_document_item_id;

    FiscalDocumentItem::saving(function (FiscalDocumentItem $item) use ($brokenItemId): void {
        if ($item->id === $brokenItemId) {
            throw new RuntimeException('No se pudo guardar el ítem');
        }
    });

    $result = app(BulkReviewClassifications::class)->handle(
        [$broken->id, $healthy->id],
        new ClassificationReviewData(ReviewDecision::Accept),
        $this->actor,
    );

    expect($result->updated)->toBe(1)
        ->and($result->failed)->toBe([['id' => $broken->id, 'reason' => 'review_failed']])
        ->and($healthy->fresh()?->status)->toBe(ClassificationStatus::Accepted);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => $message === 'classification.bulk_review_failed')
        ->once();
});
