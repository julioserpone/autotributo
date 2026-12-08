# Formulario 104 · Errata de numeración para el contador

**Para:** contador(a) responsable de la validación fiscal

**De:** equipo Autotributo

**Fecha:** 2026-12-08

**Asunto:** ocho precisiones de casilleros antes de automatizar el Formulario 104 · estado tras la versión 2 del manual

---

La lógica contable del *Manual técnico contable del Formulario 104* es correcta y se usará tal cual: notas de crédito que restan solo en neto e IVA, notas de débito que suman en bruto y neto, liquidaciones de compra con retención del 100 %, y separación entre retenciones recibidas y practicadas. La aritmética de sus escenarios también cierra.

La **versión 2** del manual (2026-12-08) incorpora el eje de versiones del formulario, las vigencias de la tarifa del 5 % y el catálogo de campos abiertos. Con ello **corrige los ocho puntos** de esta errata. La tabla de las cuatro causas se conserva para trazabilidad; ya no describe el manual vigente.

| Causa | Puntos | Explicación |
| :-- | :-- | :-- |
| **Campos nuevos** | 1 | El bloque del 5 % no existía cuando se fijó la regla: 425/435/445 en ventas (abril-2024) y 540/550/560 en compras (febrero-2025). Antes se agrupaba en 401/500/520. |
| **Numeración anterior a 2016** | 5, 6 | La sección 600 del manual (607 retenciones, 619 subtotal, 801 = 699+799, 859 = pago previo) no coincide con la resolución de 2016 que el propio manual cita: ese formulario ya usaba 609, 620 y la cadena 859/890/902. |
| **Desplazamiento de bloque** | 2, 3, 4 | El manual colapsa las seis filas de ventas 0 % y exportaciones en cuatro: pone el 0 % con derecho en 404/414 (que es 405/415), corre las exportaciones a 405/406 (que son 407/408) y mezcla 508/518 (RIMPE) con no objeto/exentas (531/532 y 541/542). Eso no corresponde a ninguna versión oficial. |
| **Simplificación de fórmula** | 7, 8 | 601 se explica como 429−564 (oficial: 499−564) y 564 como (520+521)×563 (oficial: incluye 523-526). El ejemplo del 563 usa 414/415/416 en lugar de 415/416/417/418. Son equivalentes solo si no hay diferimiento ni importaciones. |

La versión 2 ya aplica estas correcciones en su texto. Se mantienen aquí como registro de la diferencia entre la versión 1 y el formulario oficial.

## 1. Correcciones

| # | En la versión 1 | En el formulario vigente | Estado en la v2 |
| :-- | :-- | :-- | :-- |
| 1 | El 5 % se agrupa en 401/411/421 y 500/510/520 | Ventas 5 %: **425/435/445**. Compras 5 %: **540/550/560** | Resuelto con corte abril-2024 (ventas) y febrero-2025 (compras) |
| 2 | 404/414 = ventas 0 % con derecho a crédito | 0 % con derecho = **405/415**. 404/414 = activos fijos y otros 0 % **sin** derecho | Resuelto: separa 403/413, 404/414, 405/415, 406/416 |
| 3 | Exportaciones en 405/406 y 415/416 | Exportaciones = **407/408** y **417/418** | Resuelto |
| 4 | 508/518 = adquisiciones no objeto o exentas | 508/518 = **RISE / RIMPE Negocio Popular**. No objeto/exentas = **531/532** y **541/542** | Resuelto |
| 5 | 607 = retenciones recibidas; 619 = subtotal a pagar | Retenciones recibidas = **609**. Subtotal a pagar = **620**. 619 = saldo de zonas afectadas | Resuelto |
| 6 | 801 = 699 + 799; 859 = pago previo | 801 = **799 − 800**. 859 = **699 + 801**. 890 = pago previo. 902 = 859 − 898 | Resuelto |
| 7 | 601 = 429 − 564 | **499 − 564** | Resuelto |
| 8 | 564 = (520+521)×563; 563 con 414/415/416 | 564 = **(520+521+523+524+525+526)×563**. 563 = **(411+412+415+416+417+418)/419** | Resuelto; queda abierta la inclusión del bloque 560 |

## 2. Criterios que se mantienen

- La nota de crédito **no resta del valor bruto** (401, 500): reduce el neto (411, 510) y el IVA (421, 520).
- La nota de débito **suma** en bruto y en neto.
- La liquidación de compra (03) se registra como compra (500/520) y su retención del 100 % en **731**.
- Retenciones recibidas (crédito) en **609**; retenciones practicadas por tarifa en **721-731** y total en **799**.
- Los códigos 6 y 7 del XML alimentan **431/441** en ventas y **531/532** en compras; no son RIMPE.
- Los campos abiertos al criterio contable de la sección 4 del manual se implementan como campos editables y confirmables, nunca como ceros automáticos.

## 3. Puntos que la versión 2 deja abiertos

La v2 corrige la numeración, pero su JSON tiene cinco contradicciones que deben resolverse contra el formulario oficial antes de codificar:

| # | Punto | Qué dice la v2 | Qué hay que confirmar |
| :-- | :-- | :-- | :-- |
| 1 | Fórmula del **615** | JSON: `MAX(0, 602 + 605 - 499 - 608)`. En su escenario 3B (602 = 400, 605 = 100, 499 = 800) el resultado sería 0, pero el texto concluye 500. | Fórmula oficial. La forma consistente con el escenario es `MAX(0, 602 + 605 - 608)`, más los ajustes que correspondan. |
| 2 | **564 y el bloque 560** | JSON: `(520+521+523+524+525+526) × 563`. El texto dice "más la proporción aplicable del bloque 5 % 560 si corresponde". | ¿El IVA del 5 % de compras (560) se multiplica por 563 o entra completo? |
| 3 | Fórmula del **499** | JSON: `IF(difiere, 482 + 483 + 484 + 485, 429)`. Si 482 = 429, sumar los cuatro duplica el impuesto. | Composición oficial de 482-485 y 499; la matriz usa `483 + 484`. |
| 4 | Signo de **610-614** en el 620 | JSON: `... + 610 + 611 + 612 + 613 + 614`. | Si son ajustes por IVA devuelto o rechazado, ¿restan en lugar de sumar? |
| 5 | Vigencia de tarifas | El catálogo del ruleset vigente acepta 12 %, 14 %, 15 %, 13 % y 8 % sin fecha. | Cortes exactos: 12 % hasta 2024-03-31, 15 % desde 2024-04-01, 14 % solo 2016, 13 % temporal y 8 % turístico por feriados. |

Además, el JSON de ruteo está incompleto: no cubre ventas 0 % (403/413, 404/414, 405/415), exportaciones (407/417, 408/418), compras sin derecho (502/512/522), activos fijos de compra (501/511/521) ni importaciones (503-506/523-526). Esos casos deben resolverse con la decisión del contador (`C`) o con un campo externo (`E`), no con un cero.

## 4. Necesitamos que nos confirme

1. ¿La empresa presenta el formulario vigente (609/620) o conserva la versión anterior (607/619)?
2. ¿Difiere el IVA de las ventas a crédito? Si no, 499 = 429.
3. ¿Qué fórmula usa para el 615 y para el subtotal a pagar (620)? ¿Cómo entran 608 y 610-614?
4. ¿Vende o compra materiales de construcción al 5 %? Si no, los bloques 425/435/445 y 540/550/560 se confirman en cero.
5. ¿El crédito del 5 % de compras (560) se proporcionaliza con el factor 563?

## 5. Referencias

- Manual vigente: `docs/fiscal/form-104/manual-contable-104-referencia-v2.md`
- Manual anterior (histórico): `docs/fiscal/form-104/manual-contable-104-referencia.md`
- Matriz de reglas por casillero: `docs/fiscal/form-104/matriz-reglas-104.md`
- Formulario oficial: Resolución NAC-DGERCGC16-00000210 y guía de llenado vigente del SRI.

---

**Confirmado por:** ______________________________

**Fecha:** ______________________________

**Observaciones:** ______________________________
