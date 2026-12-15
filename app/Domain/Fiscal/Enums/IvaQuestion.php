<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Enums;

/**
 * Preguntas del paso 2 del Formulario 104 (F5-09b).
 *
 * El SRI pregunta por el perfil de la operación antes de mostrar el
 * formulario. Cinco respuestas las deduce de los comprobantes del período y
 * quedan bloqueadas; las otras cinco son de criterio del contribuyente. La
 * respuesta habilita u oculta bloques completos (turismo, comercio exterior,
 * materiales de construcción, retenciones e ISD de exportadores).
 *
 * Comercio exterior/activos fijos, turismo y retenciones se **preseleccionan**
 * con la evidencia del período, pero el contribuyente puede corregirlas: son
 * preguntas de criterio con sugerencia, no respuestas bloqueadas. La pregunta
 * 10 es obligatoria en el portal: sin respuesta el SRI no deja avanzar aunque
 * las demás estén contestadas.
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

    /** Orden del cuestionario en el portal del SRI. */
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
            self::ForeignTradeOrFixedAssets => 'Se preselecciona si detecta contrapartes del exterior; también habilita activos fijos (402/412/422, 501/511/521 y 504–506). Puedes corregirla.',
            self::CreditNotes => 'Habilita los ajustes netos por notas de crédito y débito (411/412/423, 435, 441, 526, 532/542/550).',
            self::Tourism => 'Se preselecciona si hay comprobantes con tarifa 8 %; habilita el bloque turístico (203, 410, 420, 430) y la tarifa variable en compras. Puedes corregirla.',
            self::HasSales => 'El SRI la deduce del período: si hay comprobantes de venta, se contesta «Sí».',
            self::ZeroRateSales => 'El SRI la deduce de las ventas con tarifa 0 %, no objeto o exentas.',
            self::TaxedSales => 'El SRI la deduce de las ventas con tarifa distinta de 0 %.',
            self::HasPurchases => 'El SRI la deduce del período: si hay comprobantes de compra, se contesta «Sí».',
            self::Withholdings => 'Se preselecciona si hay comprobantes de retención emitidos en el período; habilita el bloque de agente de retención de IVA (721–731, 799–802). Puedes corregirla.',
            self::ConstructionMaterials => 'Habilita el bloque del 5 % de materiales de construcción (425/435/445 y 540/550/560).',
            self::SubstituteDeclaration => 'Si la respuesta es «Sí», el formulario habilita los casilleros de pago previo, imputaciones, intereses, multas y notas de crédito (890, 897, 898, 899, 903, 904, 907 y 999).',
        };
    }

    /**
     * El SRI bloquea esta respuesta porque la deriva de los comprobantes.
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
        return $this === self::ConstructionMaterials;
    }

    /**
     * El sistema propone una respuesta a partir de los comprobantes, pero el
     * contribuyente puede cambiarla (a diferencia de `isDerived()`).
     *
     * - Comercio exterior / activos fijos: contrapartes extranjeras.
     * - Turismo: operaciones con tarifa 8 %.
     * - Retenciones: comprobantes de retención emitidos en el período.
     */
    public function isSuggested(): bool
    {
        return in_array($this, [
            self::ForeignTradeOrFixedAssets,
            self::Tourism,
            self::Withholdings,
        ], true);
    }

    /**
     * Respuesta por defecto de una pregunta de criterio.
     *
     * El SRI muestra «No» en las preguntas de criterio hasta que el
     * contribuyente las cambia; la pregunta 10 nace sin responder.
     */
    public function defaultAnswer(): ?bool
    {
        return $this->isMandatory() ? null : false;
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
