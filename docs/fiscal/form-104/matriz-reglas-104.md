# Matriz de reglas · Formulario 104 (IVA)

> Base: especificación técnica v3 (`especificacion-tecnica-104-v3.md`) + manual versionado v2 (`manual-contable-104-referencia-v2.md`) + formulario vigente del SRI.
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
| 12 % (`2`) | — | 2024-03-31 | Confirmado por la v3 |
| 15 % (`4`) | 2024-04-01 | vigente | Confirmado por la v3 |
| 5 % (`5`) ventas | 2024-04-01 | vigente | Confirmado por la v3 |
| 5 % (`5`) compras | 2025-02-01 | vigente | Confirmado por la v3 |
| 14 % (`3`) | 2016 | 2016 | Fechas exactas por confirmar |
| 13 % (`10`) | — | — | Temporal; fechas por confirmar |
| 8 % (`8`) | — | — | Feriados turísticos; fechas por confirmar |

El motor no debe aceptar un `codigoPorcentaje` fuera de la ventana de la declaración. Un XML de 2023 con código `4` (15 %) es inconsistente aunque el catálogo lo conozca.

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
| 409 | F ? | 401+402+403+404+405+406+407+408+425+431 (fórmula v2; confirmar contra XLS) | — | no |
| 411 | F | 401 − NC (04) tarifa ≠ 0 | — | no |
| 412 | F | 402 − NC (04) de activo fijo | — | no |
| 413 | F | 403 − NC (04) 0 % sin derecho | — | no |
| 414 | F | 404 − NC (04) activo fijo 0 % sin derecho | — | no |
| 415 | F | 405 − NC (04) 0 % con derecho | — | no |
| 416 | F | 406 − NC (04) transferencias 0 % con derecho | — | no |
| 417 | F | 407 − NC (04) exportaciones de bienes | — | no |
| 418 | F | 408 − NC (04) exportaciones de servicios | — | no |
| 419 | F ? | 411+412+413+414+415+416+417+418+435+441 (fórmula v2; confirmar contra XLS) | — | no |
| 421 | X/F | IVA de 01+05 − IVA de NC (04) tarifa ≠ 0 | — | no |
| 422 | F | IVA de ventas de activo fijo (o 412 × tarifa) | — | no |
| 423 | F | Ajuste a pagar por NC con tarifa menor | — | no |
| 424 | F | Ajuste a favor por NC con tarifa mayor | — | no |
| 425 | X | Base 5 % de ventas locales (materiales de construcción) | 0 (no 5 %) | sí |
| 429 | F ? | 421+422+445 (+423/424 según v2; confirmar) | — | no |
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
| 480 | X/E | Base gravada a contado (bloque `pagos`) | sin dato → E | sí |
| 481 | X/E | Base gravada a crédito (plazo > 0) | sin dato → E | sí |
| 482 | F | Trasládese 429 | — | no |
| 483 | E/F | 485 de la declaración anterior | 0 confirmado | sí |
| 484 | F | min(480 × tarifa, 429) | — | no |
| 485 | F | 482 − 484 | — | no |
| 486 | E ? | Diferimiento / ajuste de ventas a crédito | 0 | sí |
| 487 | E ? | Diferimiento / ajuste de ventas a crédito | 0 | sí |
| 499 | F ? | Si no difiere: 429. Si difiere: porción exigible del período + cuotas devengadas de meses previos, sin duplicar (v3). Falta fórmula operativa y calendario | — | no |

> **Conflicto v3:** la sección 3.1 omite 406/416, pero el 563 y el 419 los incluyen. La matriz los mantiene hasta que el contador confirme si existen para su caso.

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
| 529 | F ? | 520+521+522+523+524+525+526+560 (fórmula v2; confirmar contra XLS) | — | no |
| 531 | C/E | Adquisiciones no objeto de IVA (bruto) | 0 | sí |
| 532 | F | 531 − NC (04) no objeto (neto) | — | no |
| 534 | E ? | Adquisiciones tarifa variable | 0 | sí |
| 535 | E | Reembolsos como intermediario (bruto) | 0 | sí |
| 540 | X | Base 5 % de compras locales | 0 (no 5 %) | sí |
| 541 | C/E | Adquisiciones exentas de IVA (bruto) | 0 | sí |
| 542 | F | 541 − NC (04) exentas (neto) | — | no |
| 543 | E | NC 0 % por compensar próximo mes | 0 | sí |
| 544 | E | NC tarifa ≠ 0 por compensar próximo mes | 0 | sí |
| 545 | F | 535 − NC (04) | — | no |
| 550 | F | 540 − NC (04) 5 % | — | no |
| 554 | E | NC tarifa ≠ 0 neta por compensar | 0 | sí |
| 555 | F | 545 − NC (04) | — | no |
| 560 | X | IVA 5 % de compras locales | — | no |
| 563 | F | (411+412+415+416+417+418) / 419, 6 decimales HALF_UP | — | no |
| 564 | F ? | (520+521+523+524+525+526+560) × 563 (v3); el 560 puede ir a derecho pleno según actividad/régimen. Falta la condición objetiva | — | no |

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
5. **Los códigos 6/7 no son RIMPE.** 431/441 para ventas; 531/532 y 541/542 para compras. 508/518 es solo RIMPE Negocio Popular.
6. **La retención recibida va en 609; la practicada en 721-731/799.**
7. **563 y 564 tienen fórmula v3.** El 564 incluye el 560; falta la regla objetiva de derecho pleno vs. proporcional. No reabrir el resto sin motivo formal.
8. **Toda diferencia entre el valor calculado y el declarado exige motivo** antes de aprobar (F5-06).

## Pendiente de confirmar contra el XLS vigente

- Corregir en la v3 el ruteo del 0 % (405/415 para con derecho) y la redacción de 6/7 en compras (531/532 y 541/542).
- Fórmula operativa y calendario del 499 cuando hay diferimiento de ventas a crédito.
- Condición objetiva para que el 560 vaya a derecho pleno en lugar de multiplicarse por 563.
- Decisión sobre 406/416: restaurarlos en la sección 3.1 de la v3 o eliminarlos también del 563 y del 419.
- Fórmula exacta del 617 ("remanente de impuesto debido").
- Cómo entran 425/435/445 en 409/419/429 y 540/550/560 en 509/519/529.
- Vigencia exacta de las tarifas 14 %, 13 % y 8 %.
- Denominación y fórmula exacta de 410/420/430 y 534 (tarifa variable).
- 434/442/443/444/453/454 (reembolsos y NC por compensar).
- 486/487, 527, 622-625, 700-702, 802.
- Mapa de casilleros de `LEGACY_PRE_2016` (607/619) si se soportan declaraciones anteriores a 2016.
- Periodicidad semestral y habilitación de bloques por perfil (RIMPE Emprendedor / Negocio Popular).
