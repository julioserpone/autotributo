# Formulario 104 · Errata de numeración para el contador

**Para:** contador(a) responsable de la validación fiscal

**De:** equipo Autotributo

**Fecha:** 2026-12-08

**Asunto:** ocho precisiones de casilleros antes de automatizar el Formulario 104 · estado tras la especificación v3

---

La lógica contable del *Manual técnico contable del Formulario 104* es correcta y se usará tal cual: notas de crédito que restan solo en neto e IVA, notas de débito que suman en bruto y neto, liquidaciones de compra con retención del 100 %, y separación entre retenciones recibidas y practicadas. La aritmética de sus escenarios también cierra.

La **versión 2** del manual y la **especificación v3** (2026-12-08) incorporan el eje de versiones del formulario, las vigencias de la tarifa del 5 % y el catálogo de campos abiertos. Con ello **corrigen los ocho puntos** de esta errata. La tabla de las cuatro causas se conserva para trazabilidad; ya no describe el manual vigente.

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
| 8 | 564 = (520+521)×563; 563 con 414/415/416 | 564 = **(520+521+523+524+525+526)×563**. 563 = **(411+412+415+416+417+418)/419** | Resuelto; queda abierta la inclusión del bloque 560 |

## 2. Criterios que se mantienen

- La nota de crédito **no resta del valor bruto** (401, 500): reduce el neto (411, 510) y el IVA (421, 520).
- La nota de débito **suma** en bruto y en neto.
- La liquidación de compra (03) se registra como compra (500/520) y su retención del 100 % en **731**.
- Retenciones recibidas (crédito) en **609**; retenciones practicadas por tarifa en **721-731** y total en **799**.
- Los códigos 6 y 7 del XML alimentan **431/441** en ventas y **531/532** en compras; no son RIMPE.
- Los campos abiertos al criterio contable de la sección 4 del manual se implementan como campos editables y confirmables, nunca como ceros automáticos.

## 3. Estado de los cinco puntos abiertos tras la especificación v3

La **especificación técnica v3** (2026-12-08) actualiza el manual y responde los cinco puntos. Este es el estado real:

| # | Punto | Estado | Qué queda |
| :-- | :-- | :-- | :-- |
| 1 | Fórmula del **615** | **Resuelto** | La v3 fija `MAX(0, 602 + 605 - 608)`, que sí coincide con su escenario 3B (400 + 100 = 500). |
| 2 | **564 y el bloque 560** | **Parcial** | La v3 incluye `560` en la fórmula: `(520+521+523+524+525+526+560) × 563`, pero admite "derecho pleno del 5 % en 560 según la actividad y régimen". Falta la regla objetiva para decidir proporcional vs. pleno. |
| 3 | Fórmula del **499** | **Parcial** | La v3 define el principio: si no hay diferimiento, `499 = 429`; si hay, liquida la porción exigible del período más las cuotas devengadas de meses previos, sin duplicar. No da la fórmula operativa ni el calendario de diferimiento. |
| 4 | Signo de **608 y 610-614** | **Resuelto** | La v3 confirma: en el 620 se suman `608` y `610-614` (disminuyen crédito) y se restan `603/604/607`; en el 615 se resta `608`. |
| 5 | Vigencia de tarifas | **Parcial** | La v3 fija 12 % hasta 2024-03-31 y 15 % desde 2024-04-01. No da fechas exactas para 14 % (2016), 13 % (temporal) ni 8 % (feriados turísticos). |

### Nuevas observaciones de la v3

1. **Ruteo del código 0 en ventas:** la tabla 1.2 sigue diciendo "403/413 o 404/414 según derecho a crédito". Debe ser **405/415** para el 0 % con derecho; 404/414 es 0 % sin derecho. La tabla 3.1 sí lo separa bien.
2. **Faltan 406/416:** la sección 3.1 salta de 405/415 a 407/417 y no incluye 406/416. Sin embargo, la fórmula del 563 sí incluye 416 y el escenario 2 suma `411+412+415+417+418` sin 416. Hay que decidir: restaurar 406/416 o eliminarlos también del 563 y del 419.
3. **Códigos 6 y 7 en compras:** la tabla 1.2 dice "531/541 (bruto) y 532/542 (neto)". Eso mezcla no objeto con exentas. Lo correcto es **531/532** para no objeto y **541/542** para exentas, como ya está en la sección 3.2 y en la matriz.
4. **La v3 no trae el JSON de versiones:** se conserva el de la v2 (`V2025_02`, `V2024_04`, `V2016`) como esqueleto del motor. La v3 aporta las fórmulas y el criterio contable, no el ruteo por período.

## 4. Necesitamos que nos confirme

1. ¿La empresa presenta el formulario vigente (609/620) o conserva la versión anterior (607/619)?
2. Si difiere el IVA de ventas a crédito, ¿cómo se calcula el 499: qué parte del 429 se declara y cómo se arrastran las cuotas de meses previos?
3. ¿El IVA del 5 % de compras (560) se multiplica siempre por 563 o hay casos de derecho pleno? ¿Cuál es la condición objetiva?
4. ¿Se mantienen los casilleros 406/416 para transferencias 0 % con derecho? Si no, deben salir también del 563 y del 419.
5. ¿Cuáles son las fechas exactas de vigencia de las tarifas 14 %, 13 % y 8 %?

## 5. Referencias

- Especificación vigente: `docs/fiscal/form-104/especificacion-tecnica-104-v3.md`
- Manual versionado: `docs/fiscal/form-104/manual-contable-104-referencia-v2.md`
- Manual anterior (histórico): `docs/fiscal/form-104/manual-contable-104-referencia.md`
- Matriz de reglas por casillero: `docs/fiscal/form-104/matriz-reglas-104.md`
- Formulario oficial: Resolución NAC-DGERCGC16-00000210 y guía de llenado vigente del SRI.

---

**Confirmado por:** ______________________________

**Fecha:** ______________________________

**Observaciones:** ______________________________
