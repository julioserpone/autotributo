# Formulario 104 · Errata de numeración para el contador

**Para:** contador(a) responsable de la validación fiscal

**De:** equipo Autotributo

**Fecha:** 2026-12-08

**Asunto:** ocho precisiones de casilleros antes de automatizar el Formulario 104 · estado tras la especificación v4

---

La lógica contable del *Manual técnico contable del Formulario 104* es correcta y se usará tal cual: notas de crédito que restan solo en neto e IVA, notas de débito que suman en bruto y neto, liquidaciones de compra con retención del 100 %, y separación entre retenciones recibidas y practicadas. La aritmética de sus escenarios también cierra.

La **especificación v4** (2026-12-08) consolida la v3 con el manual entregado y **corrige los defectos de esa entrega**: el bloque 480–499 tenía 483 y 485 intercambiados, el 13 % y el 15 % colisionaban en la misma fecha de vigencia, el 8 % se modelaba como vigencia continua y faltaban 406/416. Con ello los cinco puntos abiertos quedan resueltos o reducidos a una decisión de firma.

Las ocho diferencias entre la versión 1 del manual y el formulario oficial se agrupan en cuatro causas. Se conservan como registro; el texto vigente (v4) ya las aplica.

| Causa | Puntos | Explicación |
| :-- | :-- | :-- |
| **Campos nuevos** | 1 | El bloque del 5 % no existía cuando se fijó la regla: 425/435/445 en ventas (abril-2024) y 540/550/560 en compras (febrero-2025). Antes se agrupaba en 401/500/520. |
| **Numeración anterior a 2016** | 5, 6 | La sección 600 del manual (607 retenciones, 619 subtotal, 801 = 699+799, 859 = pago previo) no coincide con la resolución de 2016 que el propio manual cita: ese formulario ya usaba 609, 620 y la cadena 859/890/902. |
| **Desplazamiento de bloque** | 2, 3, 4 | El manual colapsa las seis filas de ventas 0 % y exportaciones en cuatro: pone el 0 % con derecho en 404/414 (que es 405/415), corre las exportaciones a 405/406 (que son 407/408) y mezcla 508/518 (RIMPE) con no objeto/exentas (531/532 y 541/542). Eso no corresponde a ninguna versión oficial. |
| **Simplificación de fórmula** | 7, 8 | 601 se explica como 429−564 (oficial: 499−564) y 564 como (520+521)×563 (oficial: incluye 523-526). El ejemplo del 563 usa 414/415/416 en lugar de 415/416/417/418. Son equivalentes solo si no hay diferimiento ni importaciones. |

La versión 2 y la v3 ya aplican estas correcciones en su texto. Se mantienen aquí como registro de la diferencia entre la versión 1 y el formulario oficial.

## 1. Correcciones

| # | En la versión 1 | En el formulario vigente | Estado actual |
| :-- | :-- | :-- | :-- |
| 1 | El 5 % se agrupa en 401/411/421 y 500/510/520 | Ventas 5 %: **425/435/445**. Compras 5 %: **540/550/560** | Resuelto con corte abril-2024 (ventas) y febrero-2025 (compras) |
| 2 | 404/414 = ventas 0 % con derecho a crédito | 0 % con derecho = **405/415**. 404/414 = activos fijos y otros 0 % **sin** derecho | Resuelto: separa 403/413, 404/414, 405/415, 406/416 |
| 3 | Exportaciones en 405/406 y 415/416 | Exportaciones = **407/408** y **417/418** | Resuelto |
| 4 | 508/518 = adquisiciones no objeto o exentas | 508/518 = **RISE / RIMPE Negocio Popular**. No objeto/exentas = **531/532** y **541/542** | Resuelto |
| 5 | 607 = retenciones recibidas; 619 = subtotal a pagar | Retenciones recibidas = **609**. Subtotal a pagar = **620**. 619 = saldo de zonas afectadas | Resuelto |
| 6 | 801 = 699 + 799; 859 = pago previo | 801 = **799 − 800**. 859 = **699 + 801**. 890 = pago previo. 902 = **máx(0, 859 − 890)** | Resuelto |
| 7 | 601 = 429 − 564 | **499 − 564** | Resuelto |
| 8 | 564 = (520+521)×563; 563 con 414/415/416 | 564 = **(520+521+523+524+525+526)×563**. 563 = **(411+412+415+416+417+418)/419** | Resuelto; la v4 fija la regla del 560 (prorrateo salvo `full_credit_560`) |

## 2. Criterios que se mantienen

- La nota de crédito **no resta del valor bruto** (401, 500): reduce el neto (411, 510) y el IVA (421, 520).
- La nota de débito **suma** en bruto y en neto.
- La liquidación de compra (03) se registra como compra (500/520) y su retención del 100 % en **731**.
- Retenciones recibidas (crédito) en **609**; retenciones practicadas por tarifa en **721-731** y total en **799**.
- Los códigos 6 y 7 del XML alimentan **431/441** en ventas y **531/532** en compras; no son RIMPE.
- Los campos abiertos al criterio contable de la sección 4 del manual se implementan como campos editables y confirmables, nunca como ceros automáticos.

## 3. Estado de los cinco puntos abiertos tras la especificación v4

La **especificación técnica v4** (2026-12-08) consolida la v3 y cierra cuatro de los cinco puntos. El quinto queda como decisión de firma, no como vacío de fórmula.

| # | Punto | Estado | Qué queda |
| :-- | :-- | :-- | :-- |
| 1 | Fórmula del **615** | **Resuelto** | `MAX(0, 602 + 605 - 608)`, coincide con el escenario 3B (400 + 100 = 500). Sin cambios respecto de la v3. |
| 2 | **564 y el bloque 560** | **Resuelto con firma** | Regla general: `(520+521+523+524+525+526+560) × 563`. Derecho pleno solo si `563 = 1.000000` o `full_credit_560 = true` (contabilidad separada con centros de costo exclusivos de ventas gravadas). El contador firma el flag por contribuyente y período. |
| 3 | Fórmula del **499** | **Resuelto** | `482 = 429`; `483` = arrastre del 485 anterior; `484` = IVA de la base de contado por tarifa; `485 = 482 − 484`; `499 = 483 + 484`. Es la lectura del XLS oficial. Sin diferimiento: `483 = 0`, `484 = 429`, `499 = 429`. |
| 4 | Signo de **608 y 610-614** | **Resuelto** | En el 620 se suman `608` y `610-614` y se restan `603/604/607`; en el 615 se resta `608`. |
| 5 | Vigencia de tarifas | **Resuelto** | 12 %: 2017-06-01 → 2024-03-31. 14 %: 2016-06-01 → 2017-05-31. 15 %: desde 2024-04-01 (Decreto 198), vigente en 2026. 13 % (código 10): base legal no efectiva, cierra 2024-03-31. 8 % (código 8): solo por decreto de feriado turístico, no es rango continuo. |

### Correcciones aplicadas por la v4

1. **Bloque 480–499:** la entrega del contador traía 483 y 485 intercambiados y calculaba el 484 como porción diferida. La v4 usa las etiquetas del XLS y conserva la aritmética: el 484 es la porción exigible del mes.
2. **13 %:** ya no colisiona con el 15 %; termina el 2024-03-31.
3. **8 %:** pasa de `valid_from` fijo a ventana por decreto; el motor valida la fecha o lee `<tarifa>8.00</tarifa>`.
4. **406/416:** restaurados en la tabla, el ruteo, el 409/419 y el 563.
5. **Totales 409/419:** incluyen el bloque 5 % (425/435); 431/441 quedan informativos. Pendiente de validación formal contra el XLS.

## 4. Necesitamos que nos confirme

1. **560 con derecho pleno:** ¿el contribuyente tiene contabilidad separada y centros de costo exclusivos de ventas gravadas? Sin esa confirmación, el 560 se prorratea por 563.
2. **Diferimiento 480–499:** ¿aplica el Art. 67 LRTI? Si aplica, ¿la base de contado se toma del bloque `<pagos>` por tarifa?
3. **Total 409/419:** ¿el bloque 5 % entra en el total y las transferencias no objeto/exentas (431/441) quedan fuera, como asume la v4?
4. **8 % turismo:** ¿qué decretos y fechas cubren los períodos que va a declarar la empresa?
5. **617:** ¿la fórmula `606 + 609 − max(0, 601 − 605)` refleja el orden de absorción que usa el SRI?

## 5. Referencias

- Especificación vigente: `docs/fiscal/form-104/especificacion-tecnica-104-v4.md`
- Especificación anterior (histórica): `docs/fiscal/form-104/especificacion-tecnica-104-v3.md`
- Manual versionado: `docs/fiscal/form-104/manual-contable-104-referencia-v2.md`
- Manual anterior (histórico): `docs/fiscal/form-104/manual-contable-104-referencia.md`
- Matriz de reglas por casillero: `docs/fiscal/form-104/matriz-reglas-104.md`
- Formulario oficial: Resolución NAC-DGERCGC16-00000210 y guía de llenado vigente del SRI.

---

**Confirmado por:** ______________________________

**Fecha:** ______________________________

**Observaciones:** ______________________________
