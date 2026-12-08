# Formulario 104 · Errata de numeración para el contador

**Para:** contador(a) responsable de la validación fiscal

**De:** equipo Autotributo

**Fecha:** 2026-12-08

**Asunto:** ocho precisiones de casilleros antes de automatizar el Formulario 104

---

La lógica contable del *Manual técnico contable del Formulario 104* es correcta y se usará tal cual: notas de crédito que restan solo en neto e IVA, notas de débito que suman en bruto y neto, liquidaciones de compra con retención del 100 %, y separación entre retenciones recibidas y practicadas. La aritmética de sus escenarios también cierra.

El manual, sin embargo, mezcla versiones del formulario. No es que toda la numeración sea “anterior a 2024”: hay cuatro causas distintas.

| Causa | Puntos | Explicación |
| :-- | :-- | :-- |
| **Campos nuevos** | 1 | El bloque del 5 % no existía cuando se fijó la regla: 425/435/445 en ventas (abril-2024) y 540/550/560 en compras (febrero-2025). Antes se agrupaba en 401/500/520. |
| **Numeración anterior a 2016** | 5, 6 | La sección 600 del manual (607 retenciones, 619 subtotal, 801 = 699+799, 859 = pago previo) no coincide con la resolución de 2016 que el propio manual cita: ese formulario ya usaba 609, 620 y la cadena 859/890/902. |
| **Desplazamiento de bloque** | 2, 3, 4 | El manual colapsa las seis filas de ventas 0 % y exportaciones en cuatro: pone el 0 % con derecho en 404/414 (que es 405/415), corre las exportaciones a 405/406 (que son 407/408) y mezcla 508/518 (RIMPE) con no objeto/exentas (531/532 y 541/542). Eso no corresponde a ninguna versión oficial. |
| **Simplificación de fórmula** | 7, 8 | 601 se explica como 429−564 (oficial: 499−564) y 564 como (520+521)×563 (oficial: incluye 523-526). El ejemplo del 563 usa 414/415/416 en lugar de 415/416/417/418. Son equivalentes solo si no hay diferimiento ni importaciones. |

Por eso necesitamos corregir ocho números. Si se transcriben literales, unas cifras quedan en campos equivocados y otras cambian el impuesto: el 0 % con derecho entra en el factor 563 y, por tanto, en el crédito 564.

## 1. Correcciones

| # | En el manual | En el formulario vigente | Por qué importa |
| :-- | :-- | :-- | :-- |
| 1 | El 5 % se agrupa en 401/411/421 y 500/510/520 | Ventas 5 %: **425/435/445**. Compras 5 %: **540/550/560** | Desde abril de 2024 el SRI tiene un bloque propio para materiales de construcción. En 401 el portal recibe la cifra en el campo equivocado. |
| 2 | 404/414 = ventas 0 % con derecho a crédito | 0 % con derecho = **405/415**. 404/414 = activos fijos 0 % **sin** derecho | El factor 563 incluiría ventas sin derecho en el numerador y quedaría inflado. |
| 3 | Exportaciones en 405/406 y 415/416 | Exportaciones = **407/408** y **417/418** | Se declararían como ventas 0 % con derecho, no como exportación. |
| 4 | 508/518 = adquisiciones no objeto o exentas | 508/518 = **RISE / RIMPE Negocio Popular**. No objeto/exentas = **531/532** y **541/542** | Se mezclan dos conceptos distintos y se descuadra el cruce con el ATS. |
| 5 | 607 = retenciones recibidas; 619 = subtotal a pagar | Retenciones recibidas = **609**. Subtotal a pagar = **620**. 619 = saldo de zonas afectadas | 607 es una compensación por medio electrónico, no una retención. |
| 6 | 801 = 699 + 799; 859 = pago previo | 801 = **799 − 800**. 859 = **699 + 801**. 890 = pago previo. 902 = 859 − 898 | Los valores quedan corridos un casillero en la cadena de pago. |
| 7 | 601 = 429 − 564 | **499 − 564** | Solo difiere si se difiere el IVA de ventas a crédito (bloque 480-485). |
| 8 | 564 = (520+521)×563; 563 con 414/415/416 | 564 = **(520+521+523+524+525+526)×563**. 563 = **(411+412+415+416+417+418)/419** | Ya validados el 28-11-2026; el manual no debe contradecirlos. |

## 2. Criterios que se mantienen

- La nota de crédito **no resta del valor bruto** (401, 500): reduce el neto (411, 510) y el IVA (421, 520).
- La nota de débito **suma** en bruto y en neto.
- La liquidación de compra (03) se registra como compra (500/520) y su retención del 100 % en **731**.
- Retenciones recibidas (crédito) en **609**; retenciones practicadas por tarifa en **721-731** y total en **799**.
- Los códigos 6 y 7 del XML alimentan **431/441** en ventas y **531/532** en compras; no son RIMPE.
- Los campos abiertos al criterio contable de la sección 4 del manual se implementan como campos editables y confirmables, nunca como ceros automáticos.

## 3. Necesitamos que nos confirme

1. ¿La empresa presenta el formulario vigente (609/620) o conserva la versión anterior (607/619)?
2. ¿Difiere el IVA de las ventas a crédito? Si no, 499 = 429 y el punto 7 no altera cifras.
3. ¿Qué fórmula usa para el subtotal a pagar (620)? ¿Incluye las compensaciones 603/604 y los ajustes 610-614?
4. ¿Vende o compra materiales de construcción al 5 %? Si no, los bloques 425/435/445 y 540/550/560 se confirman en cero.

## 4. Referencias

- Manual del contador: `docs/fiscal/form-104/manual-contable-104-referencia.md`
- Matriz de reglas por casillero: `docs/fiscal/form-104/matriz-reglas-104.md`
- Formulario oficial: Resolución NAC-DGERCGC16-00000210 y guía de llenado vigente del SRI.

---

**Confirmado por:** ______________________________

**Fecha:** ______________________________

**Observaciones:** ______________________________
