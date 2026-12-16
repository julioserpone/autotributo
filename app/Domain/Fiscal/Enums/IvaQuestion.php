<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Enums;

/**
 * Preguntas del paso 2 del Formulario 104 (F5-09b).
 *
 * El SRI pregunta por el perfil de la operación antes de mostrar el
 * formulario. La numeración es la del portal: 1, 1.1 … 1.8, con las
 * subpreguntas 1.4.1 y 1.4.2 colgando de 1.4.
 *
 * Las preguntas 1 a 1.8 se resuelven automáticamente desde los comprobantes y
 * los agregados del período y el contribuyente no las edita: el SRI las
 * bloquea por la misma razón. Solo la 1.7 (materiales de construcción) nace
 * sin responder y las 1.10 y 1.11 (sustitutiva y pago previo) nacen en «No» y
 * el usuario puede cambiarlas.
 */
enum IvaQuestion: string
{
    case RequiresValues = 'requires_values';
    case ForeignTradeOrFixedAssets = 'foreign_trade_or_fixed_assets';
    case CreditNotes = 'credit_notes';
    case Tourism = 'tourism';
    case HasSales = 'has_sales';
    case ZeroRateSales = 'zero_rate_sales';
    case TaxedSales = 'taxed_sales';
    case HasPurchases = 'has_purchases';
    case Withholdings = 'withholdings';
    case ConstructionMaterials = 'construction_materials';
    case SubstituteDeclaration = 'substitute_declaration';

    /** Orden del cuestionario en el portal del SRI (numeración 1, 1.1 … 1.8). */
    public function position(): int
    {
        return match ($this) {
            self::RequiresValues => 1,
            self::ForeignTradeOrFixedAssets => 2,
            self::CreditNotes => 3,
            self::Tourism => 4,
            self::HasSales => 5,
            self::ZeroRateSales => 6,
            self::TaxedSales => 7,
            self::HasPurchases => 8,
            self::Withholdings => 9,
            self::ConstructionMaterials => 10,
            self::SubstituteDeclaration => 11,
        };
    }

    /** Numeración visible en el portal (`1`, `1.1`, `1.4.1`…). */
    public function number(): string
    {
        return match ($this) {
            self::RequiresValues => '1',
            self::ForeignTradeOrFixedAssets => '1.1',
            self::CreditNotes => '1.2',
            self::Tourism => '1.3',
            self::HasSales => '1.4',
            self::ZeroRateSales => '1.4.1',
            self::TaxedSales => '1.4.2',
            self::HasPurchases => '1.5',
            self::Withholdings => '1.6',
            self::ConstructionMaterials => '1.7',
            self::SubstituteDeclaration => '1.8',
        };
    }

    /**
     * Pregunta padre cuando el portal la muestra como subpregunta.
     *
     * La pregunta 1 es la raíz del cuestionario: 1.1 a 1.8 son sus hijas.
     * 1.4.1 y 1.4.2 cuelgan de 1.4 (ventas del período), que a su vez cuelga
     * de 1.
     */
    public function parentKey(): ?string
    {
        return match ($this) {
            self::RequiresValues => null,
            self::ZeroRateSales, self::TaxedSales => self::HasSales->value,
            default => self::RequiresValues->value,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::RequiresValues => '¿Requiere informar valores en su declaración de este período?',
            self::ForeignTradeOrFixedAssets => '¿Ha realizado transacciones relacionadas con comercio exterior, o activos fijos?',
            self::CreditNotes => '¿Emitió y/o recibió notas de crédito?',
            self::Tourism => '¿Realizó ventas y/o compras con IVA tarifa diferenciada por servicios definidos como actividades turísticas?',
            self::HasSales => '¿Ha realizado ventas en este período?',
            self::ZeroRateSales => '¿Realizó ventas con tarifa 0 %, exentas o no objeto de IVA?',
            self::TaxedSales => '¿Realizó ventas con IVA tarifa diferente de 0 %?',
            self::HasPurchases => '¿Ha realizado compras en este período?',
            self::Withholdings => '¿Ha realizado retenciones en este período?',
            self::ConstructionMaterials => '¿Realiza operaciones de compra y/o ventas locales de materiales de construcción?',
            self::SubstituteDeclaration => '¿La declaración es sustitutiva de una declaración ya presentada dentro de los plazos permitidos?',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::RequiresValues => 'El SRI la deduce del período: si hay ventas o compras, la declaración lleva valores.',
            self::ForeignTradeOrFixedAssets => 'Se determina si detecta contrapartes del exterior o activos fijos en el período; habilita los bloques 402/412/422, 501/511/521 y 504–506. Puedes corregirla.',
            self::CreditNotes => 'Se determina si el período tiene notas de crédito o débito; habilita los ajustes netos por tarifa (411/412/423, 435, 441, 526, 532/542/550). Puedes corregirla.',
            self::Tourism => 'Se determina si hay comprobantes con tarifa 8 %; habilita el bloque turístico (203, 410, 420, 430) y la tarifa variable en compras. Puedes corregirla.',
            self::HasSales => 'El SRI la deduce del período: si hay comprobantes de venta, se contesta «Sí».',
            self::ZeroRateSales => 'El SRI la deduce de las ventas con tarifa 0 %, no objeto o exentas.',
            self::TaxedSales => 'El SRI la deduce de las ventas con tarifa distinta de 0 %.',
            self::HasPurchases => 'El SRI la deduce del período: si hay comprobantes de compra, se contesta «Sí».',
            self::Withholdings => 'Se determina si hay comprobantes de retención emitidos en el período; habilita el bloque de agente de retención de IVA (721–731, 799–802). Puedes corregirla.',
            self::ConstructionMaterials => 'Habilita el bloque del 5 % de materiales de construcción (425/435/445 y 540/550/560).',
            self::SubstituteDeclaration => 'Si la respuesta es «Sí», el formulario habilita los casilleros de pago previo, imputaciones, intereses, multas y notas de crédito (890, 897, 898, 899, 903, 904, 907 y 999).',
        };
    }

    /**
     * Preguntas que el SRI bloquea porque las deriva de los comprobantes:
     * 1 (valores), 1.4 (ventas), 1.4.1 (0 %), 1.4.2 (gravadas) y 1.5 (compras).
     */
    public function isDerived(): bool
    {
        return in_array($this, [
            self::RequiresValues,
            self::HasSales,
            self::ZeroRateSales,
            self::TaxedSales,
            self::HasPurchases,
        ], true);
    }

    /** Sin esta respuesta el formulario no se puede generar. */
    public function isMandatory(): bool
    {
        return false;
    }

    /**
     * Preguntas 1.1, 1.2, 1.3 y 1.6: el sistema las determina automáticamente a
     * partir de los comprobantes y agregados del período, pero el contribuyente
     * puede corregirlas (a diferencia de `isDerived()`).
     */
    public function isSuggested(): bool
    {
        return in_array($this, [
            self::ForeignTradeOrFixedAssets,
            self::CreditNotes,
            self::Tourism,
            self::Withholdings,
        ], true);
    }

    /**
     * Respuesta por defecto: «No» para las preguntas de criterio. Las
     * preguntas derivadas se sobrescriben con el cálculo del período; 1.7
     * (materiales de construcción) y 1.8 (sustitutiva) nacen en «No» y el
     * usuario puede cambiarlas.
     */
    public function defaultAnswer(): bool
    {
        return false;
    }

    /** @return list<self> */
    public static function ordered(): array
    {
        $questions = self::cases();
        usort(
            $questions,
            static fn (self $left, self $right): int => $left->position() <=> $right->position(),
        );

        return $questions;
    }
}
