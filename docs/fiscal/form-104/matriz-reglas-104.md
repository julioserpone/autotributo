# Matriz de reglas · Formulario 104 (IVA)

> Base: especificación técnica v4 (`especificacion-tecnica-104-v4.md`) + manual versionado v2 (`manual-contable-104-referencia-v2.md`) + formulario vigente del SRI.
> Numeración: formulario vigente (609/620, 413/414, 425/435/445, 540/550/560).
> Los casilleros marcados `?` deben confirmarse contra el XLS vigente antes de implementarse.

## Versiones del formulario

El catálogo de casilleros y las fórmulas dependen del período fiscal. El motor resuelve el ruleset antes de calcular:

| Ruleset | Desde | Hasta | Cambio |
| :-- | :-- | :-- | :-- |
| `FORM_104_V2025_02_CURRENT` | 2025-02-01 | vigente | Ventas 5 % en 425/435/445; compras 5 % en 540/550/560 |
| `FORM_104_V2024_04_TO_2025_01` | 2024-04-01 | 2025-01-31 | Ventas 5 % en 425/435/445; compras 5 % agrupadas en 500/510/520 |
| `FORM_104_V2016_NAC_0210_PRE_5PCT` | 2016-06-01 | 2024-03-31 | Sin bloques 425/435/445 ni 540/550/560 |
| `LEGACY_PRE_2016` | — | 2016-05-31 | Pendiente de mapa de casilleros (607/619) |

Regla: la versión se elige por la fecha del período, no por la fecha de presentación. Un ruleset deshabilitado no debe aceptar valores en sus casilleros.

## Vigencias de tarifas

| Tarifa / código | Desde | Hasta | Estado |
| :-- | :-- | :-- | :-- |
| 12 % (`2`) | 2017-06-01 | 2024-03-31 | Confirmado por la v4 |
| 14 % (`3`) | 2016-06-01 | 2017-05-31 | Confirmado por la v4 |
| 15 % (`4`) | 2024-04-01 | vigente (abierta) | Confirmado por la v4 (Decreto Ejecutivo 198) y por la Circular SRI NAC-DGECCGC25-00006: una sola franja continua, sin corte en 2025 ni fila aparte para 2026 |
| 13 % (`10`) | — | 2024-03-31 | Base legal no efectiva: el Decreto 198 fijó 15 % desde el mismo 2024-04-01. Filas posteriores del código `10` se conservan solo como nota de control técnica y nunca mandan sobre la tarifa del ruleset (Directiva del contador 2026-12-09) |
| 5 % (`5`) ventas | 2024-04-01 | vigente | Confirmado por la v4 |
| 5 % (`5`) compras | 2025-02-01 | vigente | Confirmado por la v4 |
| 8 % (`8`) | por decreto | por decreto | Ventana de feriado turístico; requiere calendario, no rango |

El motor no debe aceptar un `codigoPorcentaje` fuera de la ventana de la declaración. Un XML de 2023 con código `4` (15 %) es inconsistente aunque el catálogo lo conozca. El código `8` solo es válido si el comprobante cae en una ventana de decreto publicada.

## Códigos de origen

| Código | Significado | Estado en la UI |
|---|---|---|
| `X` | Suma directa desde XML | Calculado |
| `F` | Fórmula sobre otros casilleros | Calculado y auditable |
| `C` | Criterio contable: el XML no lo determina | Editable + confirmación |
| `E` | Fuente externa o dato aún no integrado | Bloquea hasta ingresar o marcar "no aplica" |
| `N` | No aplica al contribuyente | Cero confirmado |

## Sección 400 · Ventas

| Casillero | Origen | Regla / depende de | Default por perfil | Firma |
|---|---|---|---|---|
| 203 | E | Tarifa reducida seleccionada (turismo / variable) | ninguna | sí |
| 401 | X | Base IVA tarifa ≠ 0 de facturas (01) y ND (05) emitidas, sin activo fijo | todo no activo fijo | no |
| 402 | C | Reclasificación de facturas de activo fijo gravadas | 0 | sí |
| 403 | C | Ventas locales 0 % sin derecho a crédito | 0 % sin derecho | sí |
| 404 | C | Ventas de activos fijos y otros 0 % sin derecho | 0 | sí |
| 405 | C | Ventas locales 0 % con derecho a crédito | ninguna | sí |
| 406 | C | Transferencias de bienes o servicios 0 % con derecho (casos especiales/paquetes) | 0 | sí |
| 407 | C | Exportaciones de bienes | 0 (no exporta) | sí |
| 408 | C | Exportaciones de servicios | 0 (no exporta) | sí |
| 409 | F | 401+402+403+404+405+406+407+408+425; 431/441 no se suman | — | no |
| 410 | E | Ventas locales tarifa variable (temporal o reducida por decreto) | 0 (no aplica) | sí |
| 411 | F | 401 − NC (04) tarifa ≠ 0; sin notas relacionadas coincide con el bruto del período | — | no |
| 412 | F | 402 − NC (04) de activo fijo | — | no |
| 413 | F | 403 − NC (04) 0 % sin derecho | — | no |
| 414 | F | 404 − NC (04) activo fijo 0 % sin derecho | — | no |
| 415 | F | 405 − NC (04) 0 % con derecho | — | no |
| 416 | F | 406 − NC (04) transferencias 0 % con derecho | — | no |
| 417 | F | 407 − NC (04) exportaciones de bienes | — | no |
| 418 | F | 408 − NC (04) exportaciones de servicios | — | no |
| 419 | F | 411+412+413+414+415+416+417+418+435 (denominador del 563); calculado como bruto del período menos notas relacionadas por tarifa | — | no |
| 421 | X/F | IVA de 01+05 − IVA de NC (04) tarifa ≠ 0 | — | no |
| 422 | F | IVA de ventas de activo fijo (o 412 × tarifa) | — | no |
| 423 | F | Ajuste a pagar por NC con tarifa menor | — | no |
| 424 | F | Ajuste a favor por NC con tarifa mayor | — | no |
| 425 | X | Base 5 % de ventas locales (materiales de construcción) | 0 (no 5 %) | sí |
| 429 | F | 421+422+445 (423/424 pendientes de confirmar); neto de notas relacionadas | — | no |
| 430 | F | 410 − NC (04) tarifa variable (neto) | — | sí |
| 431 | X | Base de comprobantes emitidos con código 6/7 | — | no |
| 434 | E | Ingresos por reembolso como intermediario (bruto) | 0 | sí |
| 435 | F | 425 − NC (04) 5 % | — | no |
| 441 | F | 431 − NC (04) código 6/7 | — | no |
| 442 | E | NC 0 % por compensar próximo mes | 0 | sí |
| 443 | E | NC tarifa ≠ 0 por compensar próximo mes | 0 | sí |
| 444 | E | Reembolsos como intermediario (neto) | 0 | sí |
| 445 | X | IVA 5 % de ventas locales | — | no |
| 453 | E | IVA de NC por compensar próximo mes | 0 | sí |
| 454 | E | IVA de reembolsos como intermediario | 0 | sí |
| 480 | X/E | Base gravada a contado: suma de ventas con `<pagos>` sin plazo (tarifa ≠ 0, 6, 7) | sin dato → pendiente (no 0), no se asume contado | sí |
| 481 | X/E | Base gravada a crédito: suma de ventas con plazo > 0 (tarifa ≠ 0, 6, 7) | sin dato → pendiente (no 0); pagos mixtos no se reparten | sí |
| 482 | F | Trasládese 429 | — | no |
| 483 | E/F | 485 de la declaración anterior (arrastre del mes previo) | 0 confirmado | sí |
| 484 | F | Sin diferimiento: 429. Con diferimiento: IVA de la base de contado por tarifa (Σ tarifa × base contado). Fallback: 429 × 480/(480+481), marcado como estimación | — | no |
| 485 | F | 482 − 484 (diferido al mes siguiente) | — | no |
| 486 | E ? | Diferimiento / ajuste de ventas a crédito | 0 | sí |
| 487 | E ? | Diferimiento / ajuste de ventas a crédito | 0 | sí |
| 499 | F | 483 + 484 | — | no |

> **Resuelto en la v4:** 406/416 existen en el formulario, se restauran y permanecen en el 419 y el 563. El 0 % con derecho va a 405/415 y 406/416; 403/413 y 404/414 son sin derecho.

## Sección 500 · Adquisiciones

| Casillero | Origen | Regla / depende de | Default por perfil | Firma |
|---|---|---|---|---|
| 500 | X | Base IVA ≠ 0 con derecho a crédito (01+05) | con derecho | no |
| 501 | C | Activo fijo gravado con derecho | 0 | sí |
| 502 | C | Gravadas sin derecho a crédito | 0 | sí |
| 503 | E | Importación de servicios | 0 | sí |
| 504 | E | Importación de bienes (sin activo fijo) | 0 | sí |
| 505 | E | Importación de activo fijo | 0 | sí |
| 506 | E | Importación 0 % | 0 | sí |
| 507 | X | Base 0 % (incluye activo fijo) | — | no |
| 508 | X | Nota de venta (02) de RIMPE Negocio Popular | 0 (no RIMPE) | no |
| 509 | F ? | 500+501+502+503+504+505+506+507+508 (+540 y no objeto/exentas según XLS) | — | no |
| 510 | F | 500 − NC (04) | — | no |
| 511 | F | 501 − NC (04) | — | no |
| 512 | F | 502 − NC (04) | — | no |
| 513 | F | 503 − NC (04) | — | no |
| 514 | F | 504 − NC (04) | — | no |
| 515 | F | 505 − NC (04) | — | no |
| 516 | F | 506 − NC (04) | — | no |
| 517 | F | 507 − NC (04) | — | no |
| 518 | F | 508 − NC (02) | — | no |
| 519 | F ? | Total neto (510…518 + 550; confirmar no objeto/exentas) | — | no |
| 520 | X/F | IVA ≠ 0 con derecho − IVA de NC (04) | — | no |
| 521 | F | IVA de activo fijo con derecho | — | no |
| 522 | C/F | IVA de compras sin derecho | — | no |
| 523 | F | IVA de importación de servicios | — | no |
| 524 | F | IVA de importación de bienes | — | no |
| 525 | F | IVA de importación de activo fijo | — | no |
| 526 | F | Ajuste por NC con distinta tarifa | — | no |
| 527 | C | Adquisiciones locales netas gravadas ≠ 0 sin derecho a crédito | 0 | sí |
| 529 | F ? | 520+521+522+523+524+525+526+560 (fórmula v2; confirmar contra XLS) | — | no |
| 530 | E | Adquisiciones locales gravadas tarifa variable (bruta) | 0 (no aplica) | sí |
| 531 | X | Adquisiciones no objeto de IVA (código 6), bruto | — | no |
| 532 | X | Adquisiciones exentas del pago de IVA (código 7), bruto | — | no |
| 533 | F | 530 − NC (04) tarifa variable (neto) | — | sí |
| 534 | E ? | Adquisiciones tarifa variable | 0 | sí |
| 535 | E | Reembolsos como intermediario (bruto) | 0 | sí |
| 540 | X | Base 5 % de compras locales | 0 (no 5 %) | sí |
| 541 | F | 531 − NC (04) no objeto (neto) | — | no |
| 542 | F | 532 − NC (04) exentas del pago de IVA (neto) | — | no |
| 543 | E | NC 0 % por compensar próximo mes | 0 | sí |
| 544 | E | NC tarifa ≠ 0 por compensar próximo mes | 0 | sí |
| 545 | F | 535 − NC (04) | — | no |
| 550 | F | 540 − NC (04) 5 % | — | no |
| 554 | E | NC tarifa ≠ 0 neta por compensar | 0 | sí |
| 555 | F | 545 − NC (04) | — | no |
| 560 | X | IVA 5 % de compras locales | — | no |
| 563 | F | (411+412+415+416+417+418) / 419, 6 decimales HALF_UP; 0.000000 si 419 = 0 | — | no |
| 564 | F | Regla general `(520+521+523+524+525+526+560) × 563`; 560 a derecho pleno solo si `563 = 1` o `full_credit_560 = true` (contabilidad separada) | — | sí (flag) |
| 565 | F | IVA de adquisiciones tarifa variable o 5 % (neto); confirmar contra XLS | — | sí |

## Sección 600 · Resumen impositivo

| Casillero | Origen | Regla / depende de | Default por perfil | Firma |
|---|---|---|---|---|
| 601 | F | max(0, 499 − 564) | — | no |
| 602 | F | max(0, 564 − 499) | — | no |
| 603 | C/E | Compensación por ventas con medio electrónico | 0 | sí |
| 604 | C/E | Compensación por zonas afectadas | 0 | sí |
| 605 | E/F | Saldo de 615 de la declaración anterior | 0 confirmado | sí |
| 606 | E/F | Saldo de 617 de la declaración anterior | 0 confirmado | sí |
| 607 | C/E | Compensación de IVA por uso de medios electrónicos | 0 | sí |
| 608 | C/E | Ajuste por IVA devuelto o rechazado imputable a crédito | 0 | sí |
| 609 | X | Retenciones de IVA recibidas en el período | — | no |
| 610 | C/E | Ajuste por IVA devuelto/descontado (medio electrónico) | 0 | sí |
| 611 | C/E | Ajuste por IVA devuelto/descontado (zonas afectadas) | 0 | sí |
| 612 | C/E | Ajuste por devoluciones de IVA | 0 | sí |
| 613 | C/E | Ajuste por retenciones devueltas o rechazadas | 0 | sí |
| 614 | C/E | Ajuste por otras instituciones del sector público | 0 | sí |
| 615 | F | Crédito no consumido: máx(0, 602 + 605 − 608) (fórmula v3, coincide con el escenario 3B) | — | no |
| 617 | F ? | Retenciones no compensadas: máx(0, 606 + 609 − remanente) | — | no |
| 618 | F/E | Saldo por compensación con medio electrónico | 0 | sí |
| 619 | F/E | Saldo por zonas afectadas | 0 | sí |
| 620 | F | máx(0, 601 − 605 − 606 − 609 + 608 − 603 − 604 − 607 + 610…614) (fórmula v3) | — | no |
| 621 | N | IVA presuntivo (solo ejercicios anteriores a 2013) | 0 (no aplica) | sí |
| 622 | E ? | IVA pagado y no compensado que se carga al gasto | 0 | sí |
| 623 | E ? | IVA pagado y no compensado que se carga al gasto | 0 | sí |
| 624 | E ? | IVA pagado y no compensado que se carga al gasto | 0 | sí |
| 625 | E ? | IVA pagado y no compensado que se carga al gasto | 0 | sí |
| 699 | F | 620 + 621 | — | no |

## Sección 700 · Agente de retención

| Casillero | Origen | Regla / depende de | Default por perfil | Firma |
|---|---|---|---|---|
| 700 | E ? | ISD exportadores | 0 | sí |
| 701 | E ? | ISD exportadores | 0 | sí |
| 702 | E ? | ISD exportadores | 0 | sí |
| 721 | X | Retención IVA 10 % practicada | — | no |
| 723 | X | Retención IVA 20 % practicada | — | no |
| 725 | X | Retención IVA 30 % practicada | — | no |
| 727 | X | Retención IVA 50 % practicada | — | no |
| 729 | X | Retención IVA 70 % practicada | — | no |
| 731 | X | Retención IVA 100 % practicada (incluye liquidación 03) | — | no |
| 799 | F | 721+723+725+727+729+731 | — | no |
| 800 | C | Devolución provisional por compensación con retenciones | 0 | sí |
| 801 | F | 799 − 800 | — | no |
| 802 | C/E | Compensación con retenciones (límite legal) | 0 | sí |

## Sección 900 · Pago

| Casillero | Origen | Regla / depende de | Default por perfil | Firma |
|---|---|---|---|---|
| 859 | F | 699 + 801 (total consolidado) | — | no |
| 890 | E | Pago previo (informativo en sustitutivas) | 0 | sí |
| 897 | E | Interés imputado al pago (sustitutivas) | 0 | sí |
| 898 | E | Impuesto imputado al pago (sustitutivas) | 0 | sí |
| 899 | E | Multa imputada al pago (sustitutivas) | 0 | sí |
| 902 | F | máx(0, 859 − 890) (fórmula v3) | — | no |
| 903 | E | Interés por mora | 0 | sí |
| 904 | E | Multa | 0 | sí |
| 907 | E | Total pagado mediante notas de crédito | 0 | sí |
| 999 | F | 902 + 897 + 898 (fórmula v3); confirmar el rol de 899/903/904 | — | no |

## Reglas transversales

1. **Un campo, una regla.** `catalogs:validate` debe fallar si un casillero oficial no tiene exactamente una fila en esta matriz.
2. **Nunca un cero por defecto.** `E` bloquea la aprobación; `N` exige confirmación explícita de "no aplica".
3. **La NC no resta del bruto.** Solo reduce neto e IVA. La ND suma en bruto y neto.
4. **El 5 % no se agrupa con la tarifa general.** Ventas en 425/435/445 desde abril-2024; compras en 540/550/560 desde febrero-2025. Antes se agrupan en 401/500/520.
5. **Los códigos 6/7 no son RIMPE.** 431/441 para ventas; en compras, 531/541 (no objeto) y 532/542 (exentas) usan columnas verticales: el bruto termina en `31/32` y el neto en `41/42`. 508/518 es solo RIMPE Negocio Popular.
6. **La retención recibida va en 609; la practicada en 721-731/799.**
7. **563 y 564 tienen fórmula cerrada.** El 564 incluye el 560 prorrateado; el derecho pleno exige `563 = 1` o `full_credit_560` firmado. No reabrir el resto sin motivo formal.
8. **Toda diferencia entre el valor calculado y el declarado exige motivo** antes de aprobar (F5-06).

## Réplica visual del formulario

La UI no inventa la distribución: `Form104OfficialForm::layout()` expone el
formulario del SRI fila por fila y `BuildForm104Draft` lo publica en
`official_form.layout`. Cada grupo conserva el orden del portal
(`tarifa_variable`, `ventas`, `compras`, `resumen`, `devolucion_isd`,
`retenciones`, `pago`) y cada bloque declara `kind`, columnas y filas.

- **Celdas de código** (`401`, `429`, …) en azul claro; la cifra va en una caja
  blanca con dos decimales y separador de miles, alineada a la derecha.
- **Filas grises (`muted`)**: casilleros que el SRI bloquea o que no aplican al
  perfil (autocalculados, activos fijos, 5 %, ajustes, saldos). Se dibujan con
  `0.00` cuando el perfil las excluye y con `—` cuando el dato aún no tiene
  fuente; nunca se convierten en cero tácito.
- **Filas naranjas (`total`)**: totales del formulario (409/419/429, 499, 529,
  699, 801, 902). **Fila subtotal** (620) en gris claro con la cifra en negrita.
  **Barras azul oscuro (`bar`)**: «TOTAL CONSOLIDADO…» y «VALORES A PAGAR».
- **Filas condicionales** (`hidden_unless_visible`): diferimiento, zonas
  afectadas, pago previo, interés/multa y notas de crédito solo se dibujan si el
  cuestionario habilita sus casilleros. Los bloques de turismo, exportaciones y
  retenciones desaparecen completos cuando no aplican.
- **Móvil:** la grilla conserva la tabla y su distribución exacta con scroll
  horizontal (no se apila). La barra del 104 deja visibles «Declaraciones» y
  «Guardar borrador»; «Recalcular agregados» y «Revisar hallazgos» viven en el
  menú «Acciones».

Campos cubiertos: 144 de los 148 del borrador. Los cuatro restantes (`530`,
`533`, `534`, `565`) son exclusivos de la tarifa variable de turismo y se
incorporarán a la grilla cuando se cierre ese bloque condicional.

## Pendiente de confirmar contra el XLS vigente

Resuelto en la v4: ruteo del 0 % con derecho (405/415 y 406/416), códigos 6/7 en
compras (531/541 no objeto y 532/542 exentas), fórmula y calendario del 499
(483 + 484), condición del 560 (`full_credit_560`), decisión sobre 406/416 (se
mantienen) y vigencia de las tarifas 12/14/15/13/8.

La discrepancia `531/541` vs `532/542` queda cerrada a favor del
XLS: `531`/`541` son la fila de **adquisiciones no objeto de IVA** (bruto/neto)
y `532`/`542` la de **adquisiciones exentas del pago de IVA**. El catálogo, el
layout y el cálculo usan ese mapeo; **firmado por el contador el 2026-12-15**
(`docs/fiscal-signoff.md`, etapa `form104-official-lines` v4).

Queda abierto:

- Fórmula exacta del 617 ("remanente de impuesto debido"): cerrada por la Directiva D7 (`617 = max(0, 606 + 609 − max(0, 601 − 605))`).
- Alcance del total 409/419 con el bloque 5 % y con 431/441: cerrado por la Directiva D4 (425/435 dentro, 431/441 informativos) y confirmado por el contador el 2026-12-15.
- 423/424 (ajustes por NC con tarifa distinta) y su entrada en 429.
- Denominación y fórmula exacta de 410/420/430 y 534 (tarifa variable): el 420 entra en el numerador del 563 (D3), confirmado el 2026-12-15.
- 434/442/443/444/453/454 (reembolsos y NC por compensar).
- 486/487, 527, 622-625, 700-702, 802.
- Calendario de decretos del 8 % turismo por período declarado.
- Mapa de casilleros de `LEGACY_PRE_2016` (607/619) si se soportan declaraciones anteriores a 2016.
- Etiquetas de los códigos 6 (no objeto), 7 (exento) y 10 (13 % base legal) en `tax_rates`: rectificadas el 2026-12-09 y confirmadas contra la ficha técnica del SRI el 2026-12-15.
- Periodicidad semestral y habilitación de bloques por perfil (RIMPE Emprendedor / Negocio Popular): implementadas en F5-09b/F5-09g (ver más abajo); queda la firma del contador sobre el detalle de habilitación por perfil.

## Perfil del período y visibilidad de bloques (F5-09b)

El asistente del SRI pregunta por el perfil de la operación antes de mostrar el formulario. `IvaDeclarationProfile` guarda una fila por empresa y período (`year` + mes de inicio + `period_kind`) con el mapa `pregunta → bool`. Las preguntas 1 a 1.6 se **determinan automáticamente** desde los agregados y los comprobantes del período; 1 (valores), 1.4 (ventas), 1.4.1 (ventas 0 %), 1.4.2 (ventas gravadas) y 1.5 (compras) se bloquean y no se editan. Comercio exterior/activos fijos (1.1), notas de crédito (1.2), turismo (1.3) y retenciones (1.6) se determinan también automáticamente pero el usuario puede corregirlas: la respuesta guardada prevalece. Las preguntas 1.7 (materiales de construcción) y 1.8 (sustitutiva) nacen en «No» y el usuario puede cambiarlas.

La numeración visible es la del portal: 1, 1.1 … 1.8; las subpreguntas 1.4.1 y 1.4.2 cuelgan de 1.4 y se muestran solo cuando 1.4 = Sí.

| Pregunta | Derivada / sugerida | Bloque que habilita |
| :-- | :-- | :-- |
| `requires_values` | Derivada bloqueada (hay ventas o compras) | — (control) |
| `foreign_trade_or_fixed_assets` | Determinada automáticamente, editable: contraparte no ecuatoriana o ítem clasificado en `activo_fijo` | Comercio exterior y activos fijos: `402/412/422`, `501/511/521`, `503-506/513-516/523-526` |
| `credit_notes` | Determinada automáticamente, editable: agregados de notas de crédito (04) o débito (05) en el período | Ajustes por NC/ND: `424`, `443/453`, `544/554` |
| `tourism` | Determinada automáticamente, editable: tarifa 8 % en ventas o compras | Tarifa variable turística: `203`, `410/420/430`, `530/533/534/565` |
| `has_sales` | Derivada bloqueada | — (control) |
| `zero_rate_sales` | Derivada bloqueada (subpregunta de 1.4) | — (control) |
| `taxed_sales` | Derivada bloqueada (subpregunta de 1.4) | — (control) |
| `has_purchases` | Derivada bloqueada | — (control) |
| `withholdings` | Determinada automáticamente, editable: comprobante de retención emitido con monto | Agente de retención: `721-731`, `799-802` |
| `construction_materials` | No; nace en «No» y es editable | 5 % materiales de construcción: `425/435/445` y `540/550/560` |
| `substitute_declaration` | No; nace en «No» y es editable | Pago previo, imputaciones, intereses, multas y notas de crédito: `890`, `897-899`, `903/904/907`, `999` |

Reglas:

1. La visibilidad **no oculta la cifra**: el casillero viaja con `visible = false` y la vista plana (`/declarations/104/datos`) lo muestra.
2. Las respuestas derivadas se recalculan aunque el cliente las envíe.
3. Las preguntas determinadas automáticamente parten del dato del período, pero aceptan la corrección del usuario; el perfil guardado conserva la respuesta confirmada y expone el cálculo en paralelo (`suggestion`).
4. Las 1.7 y 1.8 nacen en «No» y se muestran con `USwitch`; el contribuyente las activa si aplica.
5. Un perfil confirmado se conserva; una declaración aprobada o presentada bloquea el cambio de perfil (`409 profile-locked`) y exige versión nueva.

Casilleros de retención de IVA (721-731): el casillero se identifica por la **tasa** efectiva de la retención (10 → 721, 20 → 723, 30 → 725, 50 → 727, 70 → 729, 100 → 731), no por el código ATS del comprobante (1, 2, 3…). 609 suma las retenciones de IVA recibidas y 799 las practicadas; las retenciones de IR no entran en el 104.

Compras al 0 %: `507` (bruto) y `517` (neto) salen de los agregados de compras con tarifa 0 %, netos de notas de crédito/débito relacionadas. Las adquisiciones gravadas (`500/510/520`) siguen pendientes de la clasificación de naturaleza IVA (D9).

## Tabla de declaraciones previas (F5-09b)

`GET /companies/{company}/form-104/declarations` alimenta la pantalla de entrada del formulario. Devuelve una fila por declaración con `period_label`, `period_kind`, `version`, `status`, `status_label`, `editable`, `tax_caused_cents` (`601`) y `total_cents` (`902`), además de las fechas de creación, aprobación y presentación. Los totales salen de la **foto guardada** en `tax_declarations.payload`, no del recálculo actual, para que la tabla muestre lo que se declaró.

- Filtros combinables: `search` (año, mes o referencia de presentación), `year`, `period_kind` y `status`; `page` y `per_page` (máximo 50) controlan la paginación.
- `GET /companies/{company}/form-104/declarations/{id}` devuelve la declaración completa con su `payload`, su historial y el detalle del período.
- `editable` es verdadero **solo** para `draft`. Una declaración `in_review`, `approved`, `filed` o `superseded` se consulta pero no se modifica; corregirla exige generar la versión siguiente con motivo.
- El asistente abre un borrador con la foto persistida en modo consulta; la acción «Editar» recalcula el borrador del período y permite guardarlo. Una declaración cerrada muestra el historial y deshabilita los botones de guardado.
- La tabla y la vista de detalle respetan el aislamiento por empresa: una declaración de otra empresa responde `404`.

## Naturaleza IVA por ítem (F5-09c, 2026-12-17)

Cada línea de `fiscal_document_items` puede llevar una naturaleza IVA confirmada por una persona con permiso `fiscal_documents.review` (nunca inferida del código de porcentaje ni de la tarifa). El catálogo depende de la dirección comercial del comprobante: `SalesIvaNature` (12 valores) para ventas y `PurchaseIvaNature` (13) para compras. Las cabeceras y los buckets por naturaleza se guardan por separado (`period_aggregates.iva_nature = ''` en cabecera).

| Casillero | Dirección | Naturaleza(s) | Medida | Nota |
| :-- | :-- | :-- | :-- | :-- |
| `402` | ventas | `fixed_asset_general` | base | Activos fijos gravados tarifa general |
| `403` | ventas | `zero_without_credit` | base | Ventas 0 % sin derecho a crédito |
| `404` | ventas | `fixed_asset_zero_without_credit` | base | Activos fijos 0 % sin derecho |
| `405` | ventas | `zero_with_credit` | base | Ventas 0 % con derecho a crédito |
| `406` | ventas | `fixed_asset_zero_with_credit` | base | Activos fijos 0 % con derecho |
| `407` | ventas | `export_goods` | base | Exportación de bienes |
| `408` | ventas | `export_services` | base | Exportación de servicios |
| `431` | ventas | `not_object`, `exempt` | base | Suma no objeto + exentas (bruto) |
| `500` | compras | `general_with_credit` | base | Adquisiciones gravadas general con derecho |
| `501` | compras | `fixed_asset_with_credit` | base | Activos fijos gravados con derecho |
| `502` | compras | `general_without_credit` | base | Adquisiciones gravadas sin derecho |
| `503` | compras | `import_services` | base | Importación de servicios |
| `504` | compras | `import_goods` | base | Importación de bienes |
| `505` | compras | `import_fixed_asset` | base | Importación de activo fijo |
| `506` | compras | `import_zero` | base | Importación 0 % |
| `507` | compras | `zero_percent` | base | Adquisición 0 % (usa naturaleza si existe; si no, agregado 0 %) |
| `508` | compras | `rimpe_popular` | base | RIMPE Negocio Popular |
| `520` | compras | `general_with_credit` | IVA | IVA de adquisiciones general con derecho |
| `521` | compras | `fixed_asset_with_credit` | IVA | IVA de activos fijos con derecho |
| `522` | compras | `general_without_credit` | IVA | IVA de adquisiciones sin derecho |
| `531` | compras | `not_object` | base | No objeto (bruto) |
| `532` | compras | `exempt` | base | Exentas (bruto) |

- **Estados:** la línea nace `pending`; al confirmar pasa a `confirmed` con revisor, fecha y nota opcional. Los endpoints individual y en lote (máx. 100, parcial) bloquean períodos cerrados (`409 period-locked`) y recalculan los agregados del período.
- **Sin inferencias:** `iva_nature` del borrador expone `items_total`, `confirmed`, `pending`, `complete`, `pending_base_cents`, buckets por dirección y conciliación contra la cabecera. Si faltan líneas, los casilleros sin bucket quedan `unavailable` y los calculados se marcan `incomplete`; cuando hay dígitos confirmados pero no concilian con la cabecera, la UI lo advierte.
- **Pendiente:** los valores netos por naturaleza con notas de crédito/débito relacionadas (`413-418`, `443`, `453`, `510-516`, `527`, `543`, `554`) y los casilleros que dependen de activos/exportación/cierre no se estiman en esta entrega.

### Reglas explícitas y bandeja de pendientes (2026-12-18)

- **`iva_nature_rules`:** regla del estudio con `direction` (`purchases`/`sales`), `match_type` (`main_code` o `description`) y `pattern` normalizado, más la `iva_nature` destino. La identidad `(tenant_id, direction, match_type, pattern)` es única; no existe columna `name`.
- **Endpoints:** `GET/POST /api/v1/iva-nature-rules` (consulta con `fiscal_documents.view`; crear/actualizar con `rules.manage`), `POST /api/v1/iva-nature-rules/{id}/apply` y `DELETE /api/v1/iva-nature-rules/{id}` (también `rules.manage`). `store` acepta `apply_pending` y devuelve `meta.created/applied/skipped_locked`.
- **Precedencia y límites:** primero reglas `main_code` y después `description`; solo líneas `pending` en períodos editables (abiertos y no bloqueados). Nunca pisa una línea confirmada. Aplicar una regla informa `applied`, `documents` y `skipped_locked`; eliminar una regla no revierte líneas ya confirmadas y deja `iva_nature_rule_id = null`.
- **Trazabilidad:** la línea aplicada guarda `iva_nature_source = rule` e `iva_nature_rule_id`; la captura humana guarda `source = manual` y `rule_id = null`. Se auditan `iva_nature_rule.created`, `iva_nature_rule.updated`, `iva_nature_rule.deleted` y `fiscal_document.iva_nature_rule_applied`. La reimportación conserva origen y regla por identidad de línea.
- **Confirmación con regla:** `PATCH .../items/{line_number}/iva-nature` con `create_rule = true` guarda/actualiza la regla explícita a partir de la línea (usa `main_code` si existe y la descripción normalizada exacta si no) y la aplica a pendientes abiertas; requiere `rules.manage`. La línea confirmada por la persona conserva `source = manual`.
- **Bandeja:** el listado expone `iva_nature` (`status`: `pending`, `partial`, `complete` o `not_applicable`; `items_total`, `confirmed`, `pending`) y filtra con `iva_nature=pending|complete`. El detalle permite revertir una línea confirmada a pendiente con `DELETE .../items/{line_number}/iva-nature` (auditado y bloqueado en períodos cerrados).

## Periodicidad y rango del período (F5-09g)

`fiscal_periods`, `tax_declarations` y `form104_line_overrides` incorporan `period_kind` (`monthly`, `semestral`, `annual`). `month` sigue siendo el **mes de inicio** del período: enero o julio para semestral y enero para anual. El rango de fechas se deriva del tipo, no se guarda duplicado.

- Los agregados del semestre se recalculan sobre enero-junio o julio-diciembre de una sola pasada; no se suman agregados mensuales (sumar meses duplicaría las notas de crédito entre períodos).
- La clave única de declaraciones y overrides incorpora `period_kind`, de modo que un período mensual y uno semestral del mismo año pueden coexistir.
- Los registros existentes heredan `monthly`: ninguna declaración histórica cambia de período ni de cifras.
- La declaración definitiva encadena `draft → in_review → approved` en una sola operación (`POST .../form-104/finalize`), conservando los eventos del ciclo de vida; el contenido queda bloqueado.

## Estructura del asistente (grupos del formulario)

`Form104OfficialForm::groups()` organiza los casilleros en los acordeones del portal: `tarifa_variable` (condicional por turismo), `ventas` (incluye liquidación `480-499` y conteos), `compras` (incluye factor `563/564` y conteos), `resumen`, `devolucion_isd` (condicional por exportaciones), `retenciones` (condicional) y `pago`. Cada bloque declara columnas (`bruto`, `neto`, `impuesto`, `value` o `rate`) y cada campo `row`, `column` y `span` para reproducir las celdas fusionadas del XLS.

Casilleros informativos que el borrador expone como `unavailable` hasta que exista la fuente: `444` y `454` (reembolsos como intermediario, dependen del dato de la operación). Los conteos `111`, `113`, `115`, `117` y `119` se calculan desde `fiscal_documents` (emitidos, emitidos anulados, recibidos, recibidos anulados y retenciones recibidas; `data_type = count`, F5-09h).

La UI usa el `UStepper` de Nuxt UI: horizontal en escritorio y vertical en pantallas pequeñas. El avance y la selección directa de un paso quedan bloqueados mientras la etapa no cumpla su condición (período agregado, cuestionario obligatorio respondido y confirmado, formulario listo). Los botones «Atrás»/«Continuar» son los controles explícitos del asistente. Si el período elegido no existe o está pendiente de agregación, el paso 1 ofrece «Recalcular agregados», que crea el período y consolida sus comprobantes antes de habilitar el avance; el bloque «Período seleccionado» indica el rango y el estado del período.

## Arrastre de saldos y validaciones del SRI (F5-09f, 2026-12-15)

Fuente: última declaración 104 **cerrada** (`approved`/`filed`) del período anterior del mismo contribuyente y periodicidad. Los borradores, declaraciones en revisión y versiones reemplazadas no son fuente. los casilleros de arrastre son de solo lectura en el período actual (`readonly: true`), no se editan ni exigen firma.

| Destino | Origen | Nota |
| :-- | :-- | :-- |
| `483` | `485` | Impuesto a liquidar del período anterior; entra en `499 = 483 + 484`. |
| `605` | `615` | Crédito tributario no consumido (medios electrónicos). |
| `606` | `617` | Retenciones no compensadas. |
| `607` | `618` | Compensación con medio electrónico. |
| `608` | `619` | Compensación de zonas afectadas. |

- **Sin fuente no hay cero:** si no existe declaración cerrada anterior o el casillero de origen no se confirmó, el casillero queda `unavailable` (`carry_forward.status = pending`) y el contador puede confirmarlo por override.
- **Validaciones:** `605 ≤ 615`, `606 ≤ 617`, `608 ≤ 619`, `802 ≤ 731` y `≤ 522`, `700 > 0 ⇒ 702 > 0`, `601`/`602` mutuamente excluyentes, `890 > 0 ⇒ 104` (declaración sustitutiva, pregunta 11). Solo se comparan casilleros con cifra conocida.
- **Bloqueo:** una declaración con hallazgos `error` persistidos no se aprueba (422 `declaration-lifecycle-violation`).
- **Pendiente de firma:** criterio de arrastre y validaciones; `563 = (411+412+415+416+417+418+420)/419` y `564` siguen sin estimarse en el borrador.
## Diagnóstico de cobertura (F5-09h)

`DiagnoseForm104Coverage` no cambia reglas ni cifras: clasifica los casilleros visibles del borrador para mostrar qué falta antes del cierre.

| Estado | Significado |
| :-- | :-- |
| `calculated` | Tiene valor y no requiere firma ni confirmación manual. |
| `provisional` | Tiene valor pero depende de firma del contador o de naturaleza IVA incompleta. |
| `manual` | Confirmado por override con motivo, o pendiente de captura manual. |
| `no_source` | Sin fuente de datos (incluye naturaleza IVA, arrastre, forma de pago o conciliación pendientes). |
| `not_applicable` | El ruleset del período no usa el casillero. |

Los bloqueos de cierre (`closure.blockers`) son orientativos para el operador: período sin agregados completos, naturaleza IVA o clasificación pendientes, arrastre o perfil incompletos, validaciones con error, casilleros sin fuente o provisionales y descuadre de naturaleza IVA.

