<?php

declare(strict_types=1);

namespace App\Integrations\Sri;

use App\Domain\Shared\Values\Money;
use App\Domain\Sri\Contracts\SriFiscalDocumentParser;
use App\Domain\Sri\Data\SriFiscalDocumentData;
use App\Domain\Sri\Data\SriFiscalDocumentItemData;
use App\Domain\Sri\Data\SriFiscalDocumentPaymentData;
use App\Domain\Sri\Data\SriFiscalDocumentTaxData;
use App\Domain\Sri\Data\SriRetentionData;
use App\Domain\Sri\Enums\SriDocumentType;
use App\Domain\Sri\Exceptions\SriXmlException;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;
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

            $retentions = $data->retenciones;

            if ($data->tipo === '07' && $retentions === []) {
                $retentions = $this->nestedRetentions($xml);
            }

            return $this->map(
                $data,
                $this->itemTaxes($xml),
                $retentions,
                $data->tipo === '07' ? $this->withholdingReceiver($xml) : null,
                $this->payments($xml, $data->fechaEmision),
            );
        } catch (ComprobanteException $exception) {
            throw SriXmlException::unreadable($exception);
        }
    }

    /**
     * @param  list<list<SriFiscalDocumentTaxData>>  $itemTaxes
     * @param  list<RetencionData>  $retentions
     * @param  array{0: string, 1: string}|null  $withholdingReceiver
     * @param  list<SriFiscalDocumentPaymentData>  $payments
     */
    private function map(
        ComprobanteData $data,
        array $itemTaxes,
        array $retentions,
        ?array $withholdingReceiver = null,
        array $payments = [],
    ): SriFiscalDocumentData {
        $type = SriDocumentType::tryFrom($data->tipo);

        if ($type === null) {
            throw SriXmlException::unsupportedDocumentType($data->tipo);
        }

        $retentionTotalCents = array_sum(array_map(
            static fn (RetencionData $retention): int => $retention->valorRetenidoCentavos,
            $retentions,
        ));

        return new SriFiscalDocumentData(
            accessKey: $data->claveAcceso,
            documentType: $type,
            environment: $data->ambiente,
            authorizationNumber: $data->numeroAutorizacion ?? '',
            issueDate: $data->fechaEmision,
            issuerRuc: $data->rucEmisor,
            issuerName: $data->razonSocialEmisor,
            receiverRuc: $withholdingReceiver[0] ?? $data->rucReceptor ?? '',
            receiverName: $withholdingReceiver[1] ?? $data->razonSocialReceptor ?? '',
            establishment: $data->establecimiento,
            emissionPoint: $data->puntoEmision,
            sequential: $data->secuencial,
            subtotalCents: $data->tipo === '07' ? $retentionTotalCents : $data->subtotalCentavos,
            discountCents: $data->descuentoCentavos,
            taxCents: $data->impuestoCentavos,
            iceCents: $data->iceCentavos,
            irbpnrCents: $data->irbpnrCentavos,
            tipCents: $data->propinaCentavos,
            totalCents: $data->tipo === '07' ? $retentionTotalCents : $data->totalCentavos,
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
            retentions: array_map($this->retention(...), $retentions),
            payments: $payments,
        );
    }

    /**
     * Receptor de un comprobante de retención.
     *
     * El esquema 2.0.0 de retención no trae `identificacionComprador`: el
     * sujeto retenido (el proveedor que practicó la retención) va en
     * `infoCompRetencion/identificacionSujetoRetenido`. El lector del paquete
     * busca los nombres de compradores y devuelve `null`, así que la fila
     * quedaba sin `receiver_ruc` y la bandeja no podía resolver el documento
     * de sustento desde la retención emitida.
     *
     * @return array{0: string, 1: string}|null
     */
    private function withholdingReceiver(string $xml): ?array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            if (! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                return null;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new DOMXPath($document);
        $rucNode = $xpath->query('//*[local-name()="identificacionSujetoRetenido"]');
        $rucElement = $rucNode instanceof DOMNodeList ? $rucNode->item(0) : null;
        $ruc = $rucElement instanceof DOMElement ? trim($rucElement->textContent) : '';

        if ($ruc === '') {
            return null;
        }

        $ruc = (string) preg_replace('/\D+/', '', $ruc);

        if ($ruc === '') {
            return null;
        }

        $nameNode = $xpath->query('//*[local-name()="razonSocialSujetoRetenido"]');
        $nameElement = $nameNode instanceof DOMNodeList ? $nameNode->item(0) : null;
        $name = $nameElement instanceof DOMElement ? trim($nameElement->textContent) : '';

        return [$ruc, $name];
    }

    /**
     * El esquema de retención actual anida `retenciones/retencion` dentro de
     * `docSustento`; el lector del paquete aún solo interpreta el esquema plano.
     *
     * @return list<RetencionData>
     */
    private function nestedRetentions(string $xml): array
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
        $nodes = $xpath->query(
            '//*[local-name()="docSustento"]/*[local-name()="retenciones"]/*[local-name()="retencion"]',
        );

        if ($nodes === false) {
            throw SriXmlException::unreadable();
        }

        $retentions = [];

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement || ! $node->parentNode instanceof DOMElement
                || ! $node->parentNode->parentNode instanceof DOMElement) {
                throw SriXmlException::unreadable();
            }

            $supportDocument = $node->parentNode->parentNode;
            $base = $this->requiredText($xpath, 'baseImponible', $node);

            $retentions[] = new RetencionData(
                codigo: $this->requiredText($xpath, 'codigo', $node),
                codigoRetencion: $this->requiredText($xpath, 'codigoRetencion', $node),
                baseImponible: $base,
                porcentajeRetener: $this->requiredText($xpath, 'porcentajeRetener', $node),
                valorRetenidoCentavos: $this->moneyCents($this->requiredText($xpath, 'valorRetenido', $node)),
                tipoDocumento: $this->optionalText($xpath, 'codDocSustento', $supportDocument) ?? '',
                numeroDocumento: $this->optionalText($xpath, 'numDocSustento', $supportDocument) ?? '',
                fechaEmisionDocumento: $this->supportDocumentDate(
                    $this->optionalText($xpath, 'fechaEmisionDocSustento', $supportDocument),
                ),
                baseCentavos: $this->moneyCents($base),
            );
        }

        return $retentions;
    }

    private function supportDocumentDate(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $date = DateTimeImmutable::createFromFormat('!d/m/Y', $value);

        if ($date === false || $date->format('d/m/Y') !== $value) {
            throw SriXmlException::unreadable();
        }

        return $date->format('Y-m-d');
    }

    /**
     * Formas de pago del bloque `<pagos>`.
     *
     * El lector del paquete no interpreta este bloque; el 104 necesita el
     * plazo de cada pago para separar ventas de contado (480) y a crédito
     * (481). Un período sin pagos no se asume de contado: queda sin dato.
     *
     * @return list<SriFiscalDocumentPaymentData>
     */
    private function payments(string $xml, string $issueDate): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            if (! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                return [];
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new DOMXPath($document);
        $nodes = $xpath->query('//*[local-name()="pagos"]/*[local-name()="pago"]');

        if ($nodes === false) {
            return [];
        }

        $payments = [];

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $total = $this->optionalText($xpath, 'total', $node);

            if ($total === null) {
                continue;
            }

            $termDays = $this->termDays($xpath, $node);

            $payments[] = new SriFiscalDocumentPaymentData(
                paymentMethod: $this->optionalText($xpath, 'formaPago', $node) ?? '',
                totalCents: $this->moneyCents($total),
                termDays: $termDays,
                dueDate: $this->dueDate($issueDate, $termDays),
            );
        }

        return $payments;
    }

    /**
     * Plazo en días. El SRI expresa los meses como unidad de tiempo; se
     * convierten a 30 días para clasificar contado/crédito, no para cobrar.
     */
    private function termDays(DOMXPath $xpath, DOMElement $node): int
    {
        $plazo = $this->optionalText($xpath, 'plazo', $node);

        if ($plazo === null || ! is_numeric($plazo)) {
            return 0;
        }

        $days = (int) $plazo;

        if ($days <= 0) {
            return 0;
        }

        $unit = strtolower($this->optionalText($xpath, 'unidadTiempo', $node) ?? '');

        return str_starts_with($unit, 'mes') ? $days * 30 : $days;
    }

    private function dueDate(string $issueDate, int $termDays): ?string
    {
        if ($termDays <= 0) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $issueDate);

        return $date === false ? null : $date->modify("+{$termDays} days")->format('Y-m-d');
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
