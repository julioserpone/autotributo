<?php

declare(strict_types=1);

namespace App\Integrations\Sri;

use App\Domain\Shared\Values\Money;
use App\Domain\Sri\Contracts\SriFiscalDocumentParser;
use App\Domain\Sri\Data\SriFiscalDocumentData;
use App\Domain\Sri\Data\SriFiscalDocumentItemData;
use App\Domain\Sri\Data\SriFiscalDocumentTaxData;
use App\Domain\Sri\Data\SriRetentionData;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Exceptions\SriXmlException;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use InvalidArgumentException;
use JulioSerpone\SriComprobantes\Comprobante\ComprobanteException;
use JulioSerpone\SriComprobantes\Comprobante\ComprobanteReader;
use JulioSerpone\SriComprobantes\Comprobante\Data\ComprobanteData;
use JulioSerpone\SriComprobantes\Comprobante\Data\ImpuestoData;
use JulioSerpone\SriComprobantes\Comprobante\Data\ItemData;
use JulioSerpone\SriComprobantes\Comprobante\Data\RetencionData;

/**
 * Adaptador del lector de comprobantes del paquete al modelo del dominio.
 *
 * La lectura del XML vive en `julioserpone/sri-comprobantes-php`
 * (`ComprobanteReader`); aquí solo se traduce su DTO al del dominio, se
 * mapean los códigos de comprobante y se empaqueta el error del paquete en la
 * excepción del dominio.
 */
final readonly class PackageSriFiscalDocumentParser implements SriFiscalDocumentParser
{
    private const TAX_TYPES = [
        '1' => 'IR',
        '2' => 'IVA',
        '3' => 'ICE',
        '5' => 'IRBPNR',
    ];

    public function __construct(private ComprobanteReader $reader = new ComprobanteReader) {}

    public function parse(string $xml): SriFiscalDocumentData
    {
        try {
            $data = $this->reader->read($xml);

            return $this->map($data, $this->itemTaxes($xml));
        } catch (ComprobanteException $exception) {
            throw SriXmlException::unreadable($exception);
        }
    }

    /**
     * @param  list<list<SriFiscalDocumentTaxData>>  $itemTaxes
     */
    private function map(ComprobanteData $data, array $itemTaxes): SriFiscalDocumentData
    {
        $type = SriDocumentType::tryFrom($data->tipo);

        if ($type === null) {
            throw SriXmlException::unsupportedDocumentType($data->tipo);
        }

        return new SriFiscalDocumentData(
            accessKey: $data->claveAcceso,
            documentType: $type,
            environment: $data->ambiente,
            authorizationNumber: $data->numeroAutorizacion ?? '',
            issueDate: $data->fechaEmision,
            issuerRuc: $data->rucEmisor,
            issuerName: $data->razonSocialEmisor,
            receiverRuc: $data->rucReceptor ?? '',
            receiverName: $data->razonSocialReceptor ?? '',
            establishment: $data->establecimiento,
            emissionPoint: $data->puntoEmision,
            sequential: $data->secuencial,
            subtotalCents: $data->subtotalCentavos,
            discountCents: $data->descuentoCentavos,
            taxCents: $data->impuestoCentavos,
            iceCents: $data->iceCentavos,
            irbpnrCents: $data->irbpnrCentavos,
            tipCents: $data->propinaCentavos,
            totalCents: $data->totalCentavos,
            currency: $data->moneda === 'DOLAR' ? 'USD' : (strlen($data->moneda) === 3 ? $data->moneda : 'USD'),
            items: array_map(
                fn (ItemData $item): SriFiscalDocumentItemData => $this->item(
                    $item,
                    $itemTaxes[$item->numeroLinea - 1] ?? [],
                ),
                $data->items,
            ),
            taxes: array_map($this->tax(...), $data->impuestos),
            relatedAccessKeys: $data->clavesRelacionadas,
            reason: $data->motivo,
            authorizationDate: $data->fechaAutorizacion,
            retentions: array_map($this->retention(...), $data->retenciones),
        );
    }

    /**
     * @param  list<SriFiscalDocumentTaxData>  $taxes
     */
    private function item(ItemData $item, array $taxes): SriFiscalDocumentItemData
    {
        return new SriFiscalDocumentItemData(
            lineNumber: $item->numeroLinea,
            description: $item->descripcion,
            normalizedDescription: $item->descripcionNormalizada,
            quantity: $item->cantidad,
            unitPrice: $item->precioUnitario,
            discount: $item->descuento,
            subtotalCents: $item->subtotalCentavos,
            totalCents: $item->totalCentavos,
            mainCode: $item->codigoPrincipal,
            auxiliaryCode: $item->codigoAuxiliar,
            taxes: $taxes,
        );
    }

    /**
     * The upstream DTO computes each item's total but omits its tax breakdown.
     * Preserve the XML's per-item tax nodes without allocating header totals.
     *
     * @return list<list<SriFiscalDocumentTaxData>>
     */
    private function itemTaxes(string $xml): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            if (! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                throw SriXmlException::unreadable();
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new DOMXPath($document);
        $details = $xpath->query('//*[local-name()="detalles"]/*[local-name()="detalle"]');

        if ($details === false) {
            throw SriXmlException::unreadable();
        }

        $result = [];

        foreach ($details as $detail) {
            if (! $detail instanceof DOMElement) {
                throw SriXmlException::unreadable();
            }

            $nodes = $xpath->query('./*[local-name()="impuestos"]/*[local-name()="impuesto"]', $detail);

            if ($nodes === false) {
                throw SriXmlException::unreadable();
            }

            $taxes = [];

            foreach ($nodes as $node) {
                if (! $node instanceof DOMElement) {
                    throw SriXmlException::unreadable();
                }

                $taxes[] = new SriFiscalDocumentTaxData(
                    taxCode: $this->requiredText($xpath, 'codigo', $node),
                    sriPercentageCode: $this->requiredText($xpath, 'codigoPorcentaje', $node),
                    rate: $this->optionalText($xpath, 'tarifa', $node) ?? '0',
                    baseCents: $this->moneyCents($this->requiredText($xpath, 'baseImponible', $node)),
                    amountCents: $this->moneyCents($this->requiredText($xpath, 'valor', $node)),
                );
            }

            $result[] = $taxes;
        }

        return $result;
    }

    private function requiredText(DOMXPath $xpath, string $name, DOMNode $context): string
    {
        $value = $this->optionalText($xpath, $name, $context);

        if ($value === null || $value === '') {
            throw SriXmlException::unreadable();
        }

        return $value;
    }

    private function optionalText(DOMXPath $xpath, string $name, DOMNode $context): ?string
    {
        $nodes = $xpath->query('./*[local-name()="'.$name.'"]', $context);

        if ($nodes === false || $nodes->length === 0) {
            return null;
        }

        $node = $nodes->item(0);

        if (! $node instanceof DOMElement) {
            return null;
        }

        $value = trim($node->textContent);

        return $value === '' ? null : $value;
    }

    private function moneyCents(string $amount): int
    {
        try {
            return Money::ofDecimal($amount)->toCents();
        } catch (InvalidArgumentException $exception) {
            throw SriXmlException::unreadable($exception);
        }
    }

    private function tax(ImpuestoData $tax): SriFiscalDocumentTaxData
    {
        return new SriFiscalDocumentTaxData(
            taxCode: $tax->codigo,
            sriPercentageCode: $tax->codigoPorcentaje,
            rate: $tax->tarifa,
            baseCents: $tax->baseCentavos,
            amountCents: $tax->valorCentavos,
        );
    }

    private function retention(RetencionData $retention): SriRetentionData
    {
        return new SriRetentionData(
            taxType: self::TAX_TYPES[$retention->codigo] ?? $retention->codigo,
            retentionCode: $retention->codigoRetencion,
            baseCents: $retention->baseCentavos,
            rate: $retention->porcentajeRetener,
            amountCents: $retention->valorRetenidoCentavos,
            supportDocumentType: $retention->tipoDocumento,
            supportDocumentNumber: $retention->numeroDocumento,
            supportDocumentDate: $retention->fechaEmisionDocumento,
        );
    }
}
