# **Manual Técnico Contable: Construcción y Liquidación del Formulario 104 (IVA) del SRI a partir de Comprobantes Electrónicos (XML)**

Guía operativa, tributaria y procedimental para Contadores Públicos Autorizados (CPA) y auditores fiscales sobre el procesamiento de comprobantes electrónicos autorizados por el SRI, determinación de bases imponibles brutas y netas, factor de proporcionalidad, liquidación impositiva y conciliación de casilleros de criterio contable.

> **Versión 4 (2026-12-08).** Consolida la v3 con el manual de origen que aportó el contador y **corrige** los cuatro defectos detectados en esa entrega:
>
> 1. El bloque de diferimiento **480–499** venía con las etiquetas de 483 y 485 intercambiadas respecto del XLS oficial; aquí se fija la lectura del formulario: `482 = 429`, `483` = arrastre del mes anterior, `484` = porción exigible del mes, `485 = 482 − 484`, `499 = 483 + 484`.
> 2. La tarifa **13 % (código 10)** figuraba vigente desde 2024-04-01, en colisión con el 15 % (código 4) desde la misma fecha. Es tarifa **base legal**, sustituida por el Decreto Ejecutivo 198 antes de regir: nunca fue tarifa efectiva.
> 3. La tarifa **8 % (código 8)** no es un rango de vigencia continua: aplica solo en los feriados que el Ejecutivo decrete para el sector turístico. Se modela como calendario de decretos, no como `valid_from` fijo.
> 4. La sección 3.1 **omitía 406/416**; se restauran y se alinean con el 563, el 419 y el catálogo oficial.
>
> Se agrega además el **contrato JSON versionado** (§5.4) que usa el motor, con los nombres de ruleset que ya operan en la aplicación (`FORM_104_*`).

# **1\. Base Legal y Criterios Contables Generales (NAC-DGERCGC16-00000210)**

## **1.1 Fundamento Normativo, Periodicidad y Principio de Devengo**

La Resolución N° NAC-DGERCGC16-00000210 emitida por el Servicio de Rentas Internas (SRI) establece las directrices reglamentarias para la declaración y pago del Impuesto al Valor Agregado (IVA) mediante el Formulario 104\. Desde el punto de vista contable y tributario, la declaración puede presentarse bajo dos modalidades de periodicidad:

* **Declaración Mensual:** Obligatoria para personas naturales obligadas a llevar contabilidad y sociedades que comercialicen bienes o presten servicios gravados con tarifa diferente de 0%, así como para sujetos pasivos que actúen como agentes de retención de IVA.  
* **Declaración Semestral:** Aplicable a contribuyentes cuyas transferencias de bienes o prestaciones de servicios estén exclusivamente gravadas con tarifa 0% o no se encuentren sujetas al impuesto, salvo que exista la obligación de actuar como agente de retención, en cuyo caso deben declarar mensualmente.

En el régimen tributario ecuatoriano, el IVA opera bajo el **principio de devengo**: el impuesto se causa y se vuelve exigible en el momento en que se efectúe la transferencia de dominio del bien mueble o se preste el servicio, momento en el cual debe emitirse obligatoriamente el comprobante de venta, con independencia de si la contraprestación se percibe de contado o a crédito. Asimismo, el formulario exige una segregación contable estricta entre:

* **Valores Brutos:** Corresponden a la suma consolidada de las bases imponibles facturadas en el mes sin descontar devoluciones ni rescisiones (Facturas, Liquidaciones de Compra y Notas de Débito).  
* **Valores Netos:** Resultan de restar de los valores brutos las Notas de Crédito autorizadas por el SRI emitidas o recibidas en el mismo período fiscal.

## **1.2 Tratamiento de Tarifas Variables en el Tiempo e Identificación en XML**

La normativa tributaria ecuatoriana ha experimentado sucesivas reformas en las alícuotas de IVA: tarifa general del 12%, incremento al 15% (con alícuota básica temporal del 13%), tarifa reducida al 8% en feriados turísticos y tarifa del 5% para transferencias locales de materiales de construcción. Para garantizar la consistencia fiscal sin importar el año o período examinado, el profesional contable debe constatar la lectura de los siguientes nodos dentro de los comprobantes electrónicos XML:

* `<codigo>`: Debe ser exactamente igual a **2**, que identifica el impuesto IVA en las tablas del SRI.  
* `<codigoPorcentaje>`: Código oficial asignado por el SRI que define la tarifa aplicable.  
* `<tarifa>`: Alícuota porcentual explícita aplicada a la operación (ej. 15.00, 12.00, 8.00, 5.00, 0.00).  
* `<baseImponible>`: Monto neto de la transacción sujeto a imposición sobre el cual se liquida la alícuota.  
* `<valor>`: Impuesto liquidado resultante de multiplicar la base imponible por la alícuota correspondiente.

La siguiente tabla resume las equivalencias oficiales de las tarifas de IVA del SRI y su consolidación en el Formulario 104:

| Código SRI | Tarifa Legal | Concepto y Base Normativa | Tratamiento en Formulario 104 |
| :---- | :---- | :---- | :---- |
| **0** | 0% | Transferencias gravadas con tarifa 0% (bienes de primera necesidad, insumos agrícolas, etc.) | Ventas: **403/413** (sin derecho), **404/414** (activos fijos y otros sin derecho), **405/415** (con derecho) y **406/416** (activos fijos y otros con derecho). Compras: 507/517. |
| **2** | 12% | Tarifa general histórica, vigente desde `2017-06-01` hasta `2024-03-31` | Se agrupa en casilleros de tarifa diferente de 0% (401/411/421 en ventas; 500/510/520 en compras). |
| **3** | 14% | Tarifa temporal de la Ley de Solidaridad, vigente desde `2016-06-01` hasta `2017-05-31` | Se agrupa en casilleros de tarifa diferente de 0%. |
| **4** | 15% | Tarifa general vigente desde `2024-04-01` (Decreto Ejecutivo 198, dentro de la franja 13–15 % de la LRTI). Se mantiene en 2026 mientras no exista otro decreto. | Se agrupa en casilleros de tarifa diferente de 0% (401/411/421 en ventas; 500/510/520 en compras). |
| **5** | 5% | Tarifa reducida para materiales de construcción: ventas en 425/435/445 desde `2024-04-01`; compras en 540/550/560 desde `2025-02-01` | Bloque diferenciado vigente: ventas en 425/435/445; adquisiciones en 540/550/560. |
| **6** | No Objeto | Operaciones que no configuran el hecho generador del impuesto | Ventas: 431/441. Compras: **531/532**. |
| **7** | Exento | Operaciones exentas expresamente por la Ley de Régimen Tributario Interno | Ventas: 431/441. Compras: **541/542**. |
| **8** | 8% | Tarifa reducida para servicios turísticos **solo en los feriados que decrete el Ejecutivo** para establecimientos del Catastro Turístico del MINTUR. No es una vigencia continua. | Se agrupa en casilleros de tarifa diferente de 0% (401/411/421 en ventas; 500/510/520 en compras). La ventana se valida contra el calendario de decretos o contra `<tarifa>8.00</tarifa>` del comprobante. |
| **10** | 13% | **Tarifa base legal, no efectiva.** La LRTI reformada (2024) fijó el 13 % como piso de la franja 13–15 %, pero el Decreto Ejecutivo 198 elevó la tarifa a 15 % con la misma fecha de entrada en vigencia (`2024-04-01`). | Se agrupa en casilleros de tarifa diferente de 0%. Su vigencia termina el `2024-03-31`: un comprobante de períodos posteriores con código 10 es inconsistente y debe revisarse. |

## **1.3 Matriz de Decisión por Tipo de Contribuyente y Régimen Tributario (Reglas para Agentes de IA)**

Desde la unificación del Formulario 104 en línea del SRI (que absorbió formalmente al antiguo Formulario 104A para personas no obligadas a llevar contabilidad), la **estructura de casilleros del Formulario 104 es única**. No obstante, las **reglas de obligatoriedad, periodicidad de presentación, habilitación de bloques y tratamiento de comprobantes XML varían sustancialmente** según el perfil tributario del contribuyente. Para un motor de cálculo o agente de IA, es imperativo clasificar el RUC del declarante antes de procesar el pool de comprobantes electrónicos:

| Perfil y Régimen del Contribuyente | Periodicidad | Contabilidad | Bloques Habilitados en Formulario 104 | Reglas de Negocio para el Agente / Motor de IA |
| :---- | :---- | :---- | :---- | :---- |
| **Sociedades** (Personas Jurídicas \- Régimen General / RIMPE Emprendedor) | Mensual obligatoria (Rég. General) o Semestral / Mensual opcional (RIMPE Emprendedor) | **Sí** (Siempre obligadas) | Todos los bloques activos: Ventas (400), Adquisiciones (500), Resumen Impositivo (600) y Retenciones efectuadas (700). | Procesa facturas emitidas y recibidas. Aplica retenciones en Sección 700 si ostenta designación como agente de retención o emite Liquidaciones de Compra (03). En RIMPE semestral agrupa comprobantes en bloques semestrales (Ene-Jun / Jul-Dic). |
| **Personas Naturales Obligadas a Llevar Contabilidad** (Rég. General / RIMPE) | Mensual (ventas \> 0% o agente de retención) o Semestral (100% ventas 0% y no retiene) | **Sí** | Estructura completa idéntica a sociedades (Secciones 400, 500, 600 y Sección 700 si aplica retención). | Mapeo integral de activos fijos (402, 501), proporcionalidad y arrastres contables auditados de casilleros 615 y 617\. |
| **Personas Naturales NO Obligadas a Llevar Contabilidad** (Régimen General) | Mensual (ventas \> 0%) o Semestral (solo ventas 0%) | **No** | Vista simplificada en SRI en línea: Secciones 400, 500 y 600\. Sección 700 oculta salvo emisión de Liquidación (03) o exterior. | El crédito tributario (500/510 vs 502/512) se restringe rígidamente a adquisiciones con causalidad directa en la actividad del RUC (excluye gastos personales como alimentación, vestimenta o salud no conexos). |
| **RIMPE – Emprendedor** (Ingresos brutos anuales de \$20,000.01 a \$300,000) | Semestral por defecto (Julio y Enero) u opción voluntaria Mensual | Según su condición jurídica (sociedades sí, personas naturales según volumen) | Secciones 400, 500 y 600 activas. Sección 700 solo si emite Liquidaciones de Compra (no son agentes de retención generales). | Emiten facturas desglosando IVA (15%, 5%, etc.). **Alerta de ventana temporal:** El motor debe consolidar XMLs de los 6 meses del semestre cuando la periodicidad es semestral. Registra retenciones sufridas en casillero 609\. |
| **RIMPE – Negocio Popular** (Personas naturales con ingresos brutos hasta \$20,000) | **No presentan** Formulario 104 por su actividad RIMPE | **No** | Inactivo por actividades exclusivas de negocio popular. | **1\. Regla general:** Emiten Notas de Venta sin desglose de IVA (tarifa 0% legal); no declaran 104\. **2\. Excepción Híbrida:** Si ejercen actividades excluidas del RIMPE (ej. servicios profesionales, arriendos), presentan 104 exclusivamente por esas operaciones excluidas. **3\. Error XML:** Si facturan IVA por error, se activa la obligación de declarar 104 para liquidar el impuesto cobrado. |

# **2\. Anatomía Contable de los Comprobantes Electrónicos (XML Emitidos y Recibidos)**

Para elaborar el Formulario 104, el contador no requiere programar sistemas, sino auditar e interpretar con exactitud la información contenida en las etiquetas de los comprobantes electrónicos autorizados por el SRI. A continuación se detalla la estructura operativa de cada uno de los 5 tipos de XML reglamentarios:

## **2.1 Facturas Electrónicas (codDoc \= 01\)**

Constituyen el comprobante principal de transferencias de bienes o prestación de servicios. Se extraen los siguientes campos fundamentales:

* `<fechaEmision>`: Determina el período fiscal (mes y año) de la declaración bajo el principio de devengo.  
* `<totalSinImpuestos>` y `<totalDescuento>`: Reflejan el subtotal global antes de impuestos y los descuentos concedidos en la transacción.  
* `<totalConImpuestos>`: Bloque iterativo que desagrega las bases por impuesto y tarifa. Se filtran aquellos con `<codigo>2</codigo>` para obtener la `<baseImponible>`, la `<tarifa>` y el `<valor>` del IVA.  
* `<pagos>`: Permite clasificar la venta entre operaciones de contado (`<formaPago>01</formaPago>` sin utilización del sistema financiero o plazo igual a cero) y operaciones a crédito (plazo mayor a cero con unidad de tiempo en días o meses), dato requerido para los casilleros 480 y 481\.

## **2.2 Liquidaciones de Compra de Bienes y Prestación de Servicios (codDoc \= 03\)**

Son emitidas por el propio contribuyente al adquirir bienes o servicios de personas naturales no obligadas a llevar contabilidad ni inscritas en el RUC (por ejemplo, trabajadores agrícolas ocasionales o artesanos de subsistencia). Desde la óptica contable del Formulario 104:

* **Tratamiento de Compras:** La base imponible y el impuesto se registran como compras del período en los casilleros 500 y 520 (o 507 si la operación fuere tarifa 0%).  
* **Retención en la Fuente del 100%:** El contribuyente actúa obligatoriamente como agente de retención del 100% del IVA liquidado, emitiendo de forma simultánea un comprobante de retención que se declarará en el casillero 731\.

## **2.3 Notas de Crédito (codDoc \= 04\) y Notas de Débito (codDoc \= 05\)**

Las Notas de Crédito modifican comprobantes previamente autorizados por anulaciones, devoluciones o descuentos posteriores. En la estructura del Formulario 104 **nunca se restan de los casilleros de valor bruto** (401, 500, etc.), sino que reducen exclusivamente los casilleros de **valor neto** (411, 510, etc.) y descuentan el impuesto generado en ventas (casillero 421\) o el IVA soportado en compras (casillero 520). Por su parte, las Notas de Débito representan aumentos de valor (por ejemplo, cobro de intereses de mora comercial o gastos adicionales); se suman de forma directa tanto en las columnas de valor bruto como en las columnas de valor neto del mes en que fueron emitidas o recibidas.

## **2.4 Comprobantes de Retención (codDoc \= 07): Retenciones Recibidas vs. Emitidas**

En comprobantes de retención, tanto en versión 1.0.0 como en versión 2.0.0 (con contenedor `<docsSustento>`), el contador debe diferenciar con rigor el rol tributario:

1. **Retenciones Recibidas (Clientes efectúan la retención):** Comprobantes emitidos por clientes donde el contribuyente figura como sujeto retenido. Los valores retenidos por concepto de IVA (`<codigo>2</codigo>`) constituyen un **crédito tributario líquido e inmediato** a favor del contribuyente, consolidándose en el casillero 609\.  
2. **Retenciones Emitidas (Contribuyente actúa como Agente de Retención):** Comprobantes emitidos por el contribuyente a sus proveedores. Representan **obligaciones tributarias directas por pagar al fisco**, las cuales se desglosan por alícuota en la Sección 700 (casilleros 721 al 731: 10%, 20%, 30%, 50%, 70% y 100%) y se totalizan en el casillero 799\.

## **2.5 Tratamiento Especial de Compras a Contribuyentes RIMPE Negocio Popular (Notas de Venta \- codDoc \= 02\)**

Cuando el sujeto pasivo que elabora el Formulario 104 adquiere bienes o contrata servicios con proveedores catalogados como RIMPE Negocio Popular, el tratamiento contable y la extracción de datos presentan particularidades críticas:

* **Comprobante Recibido (Nota de Venta \- codDoc \= 02):** Los contribuyentes de Negocio Popular emiten notas de venta autorizadas en las cuales el importe total de la operación no contiene desglose de IVA (`tarifa = 0%` o `valor IVA = 0.00` por disposición expresa de la LRTI).  
* **Mapeo en Formulario 104 (Casillero 508 / 518):** En la declaración del adquirente, el valor total neto de la nota de venta recibida debe consolidarse en los **Casilleros 508 (Bruto) y 518 (Neto)**, correspondientes específicamente a adquisiciones a contribuyentes RISE / RIMPE Negocio Popular.  
* **Efecto Tributario:** Estas compras **no generan crédito tributario de IVA** ni causan retención en la fuente de IVA por parte del comprador, dado que el impuesto no fue trasladado ni devengado en la transacción (salvo retenciones aplicables por emisores de tarjetas de crédito o débito).

# **3\. Guía Detallada de Construcción por Sección y Casillero con Escenarios Prácticos**

En esta sección se analiza cada segmento del Formulario 104 mediante tablas de mapeo y se desarrollan escenarios numéricos integrales paso a paso a partir de datos extraídos directamente de comprobantes electrónicos XML.

## **3.1 Sección 400: Resumen de Ventas y Otras Operaciones del Período**

| Casillero | Concepto Oficial SRI | Tipo de Origen | Regla Contable y Extracción XML |
| :---- | :---- | :---- | :---- |
| **401** | Ventas locales (excluidos activos fijos) gravadas tarifa diferente de 0% (Valor Bruto) | Automático XML | Suma de baseImponible de Facturas (01) y ND (05) emitidas con tarifa general (15%, 12%, 8%). |
| **411** | Ventas locales gravadas tarifa diferente de 0% (Valor Neto) | Fórmula Contable | Casillero 401 menos baseImponible de Notas de Crédito (04) emitidas con tarifa diferente de 0%. |
| **402 / 412** | Ventas de activos fijos gravadas tarifa diferente de 0% (Bruto / Neto) | Abierto a Criterio Contable | Reclasificación del contador de facturas emitidas por enajenación de bienes de uso institucional. |
| **403 / 413** | Ventas locales gravadas 0% que no dan derecho a crédito tributario (Bruto / Neto) | Abierto a Criterio Contable | Facturas emitidas con tarifa 0% cuya actividad económica no otorga derecho a crédito tributario. |
| **404 / 414** | Ventas de activos fijos y otros gravados tarifa 0% sin derecho a crédito (Bruto / Neto) | Abierto a Criterio Contable | Facturas emitidas tarifa 0% de activos fijos u operaciones sin derecho a crédito tributario. |
| **405 / 415** | Ventas locales gravadas tarifa 0% que dan derecho a crédito tributario (Bruto / Neto) | Abierto a Criterio Contable | Facturas emitidas tarifa 0% amparadas legalmente con derecho a crédito tributario (Art. 65 LRTI). |
| **406 / 416** | Transferencias de activos fijos y otros 0% que dan derecho a crédito tributario (Bruto / Neto) | Abierto a Criterio Contable | Facturas de activos fijos u operaciones 0% con derecho a crédito. Existe en el formulario oficial: no puede omitirse mientras el 419 y el 563 lo incluyan. |
| **407 / 417** | Exportaciones de bienes (Bruto / Neto) | Abierto a Criterio Contable | Facturas de exportación de bienes vinculadas y conciliadas con la Declaración Aduanera (DAE). |
| **408 / 418** | Exportaciones de servicios (Bruto / Neto) | Abierto a Criterio Contable | Facturación de servicios prestados y aprovechados íntegramente en el exterior. |
| **425 / 435** | Ventas locales gravadas tarifa 5% materiales de construcción (Bruto / Neto) | Automático XML | Suma de baseImponible en comprobantes emitidos con codigoPorcentaje 5 (menos NC en 435). |
| **409** | Total Ventas y Otras Operaciones (Valor Bruto) | Fórmula Contable | 401 \+ 402 \+ 403 \+ 404 \+ 405 \+ 406 \+ 407 \+ 408 \+ 425. No suma 431/441: las transferencias no objeto o exentas se informan por separado. La etiqueta impresa del XLS enumera solo 401–408; el bloque 425 se agrega porque de lo contrario el total omitiría las ventas al 5 %. |
| **419** | Total Ventas y Otras Operaciones (Valor Neto) | Fórmula Contable | 411 \+ 412 \+ 413 \+ 414 \+ 415 \+ 416 \+ 417 \+ 418 \+ 435. Es el denominador del 563. |
| **421** | Impuesto generado en ventas gravadas tarifa diferente de 0% | Automático XML / Fórmula | Suma de valor de IVA en facturas/ND menos IVA en Notas de Crédito de ventas tarifa general. |
| **422** | Impuesto generado en ventas de activos fijos gravadas | Fórmula Contable | Casillero 412 multiplicado por la tarifa de IVA aplicada en la enajenación del activo fijo. |
| **445** | Impuesto generado en ventas gravadas tarifa 5% materiales de construcción | Automático XML / Fórmula | Suma de IVA facturado al 5% menos IVA de sus Notas de Crédito emitidas. |
| **429** | Total Impuesto Generado en Ventas | Fórmula Contable | 421 \+ 422 \+ 445. (Los ajustes 423/424 por NC con tarifa distinta siguen pendientes de confirmación contra el XLS.) |
| **431 / 441** | Transferencias No Objeto o Exentas de IVA (Bruto / Neto) | Automático XML | Suma de bases imponibles en comprobantes emitidos con codigoPorcentaje 6 o 7\. |
| **480** | Transferencias gravadas tarifa diferente de 0% **a contado** en el período | Automático XML / Criterio | Base gravada con forma de pago de contado o plazo cero, según el bloque `<pagos>`. |
| **481** | Transferencias gravadas tarifa diferente de 0% **a crédito** en el período | Automático XML / Criterio | Base gravada con plazo mayor a cero. 480 \+ 481 = 411 \+ 412 \+ 435 (neto). |
| **482** | Total impuesto generado | Fórmula Contable | Trasládese el **429**. |
| **483** | Impuesto a liquidar **del mes anterior** | Externo / Fórmula | Arrastre del **485** de la declaración del período anterior. Si no hay declaración previa, 0 confirmado. |
| **484** | Impuesto a liquidar **en este mes** | Fórmula Contable | Porción exigible del período: IVA de las ventas de contado. Se calcula por tarifa como Σ(tarifa × base de contado de esa tarifa). Si solo existe el total 480, la estimación es `429 × 480 / (480 + 481)` y debe marcarse como tal. |
| **485** | Impuesto a liquidar **en el próximo mes** | Fórmula Contable | 482 − 484. Es el diferido que arrastra el próximo período. |
| **499** | Total impuesto a liquidar en este mes | Fórmula Contable | **483 \+ 484**. Sin diferimiento, 484 = 429 y 499 = 483 \+ 429. La v3 usaba `499 = 429` como atajo: es válido solo si 483 = 0. |

### **Escenario Práctico 1: Ventas Mixtas, Tarifas Diferenciadas y Notas de Crédito**

Para ilustrar la mecánica contable de la Sección 400, consideremos una empresa comercializadora durante el período fiscal con los siguientes comprobantes emitidos en los XML del SRI:

* **Factura 001-001-00000101:** Mercadería con tarifa general del 15%. Base imponible: \$3,000.00; IVA: \$450.00.  
* **Factura 001-001-00000102:** Mercadería con tarifa general del 15%. Base imponible: \$2,000.00; IVA: \$300.00.  
* **Factura 001-001-00000103:** Materiales de construcción con tarifa diferenciada del 5% (`codigoPorcentaje = 5`). Base imponible: \$1,000.00; IVA: \$50.00. En el formulario vigente se mapea a los casilleros 425 (Bruto), 435 (Neto) y 445 (Impuesto generado al 5%).  
* **Nota de Crédito 001-001-00000015:** Devolución parcial sobre la factura 101 al 15%. Base imponible: \$500.00; IVA: \$75.00.  
* **Facturas 104 y 105 (Tarifa 0%):** Bienes primarios gravados con 0% amparados con derecho a crédito tributario. Base consolidada: \$2,000.00; IVA: \$0.00 (Casilleros 405 y 415 en el formulario vigente).  
* **Factura 001-001-00000106:** Venta de una camioneta usada registrada en la cuenta contable de Activo Fijo de la empresa por \$8,000.00 \+ IVA 15% (\$1,200.00). El sistema informático extrae preliminarmente este XML en el casillero 401 por tener tarifa 15%; sin embargo, el contador público ejerce su criterio contable y reclasifica dicha base imponible y su impuesto a los casilleros 402 y 422\.

La liquidación técnica de la Sección 400 queda conformada de la siguiente manera:

* **Casillero 401 (Ventas Brutas Tarifa Diferente 0% \- General):** \$3,000.00 \+ \$2,000.00 \= **\$5,000.00**. \| **Casillero 425 (Ventas Brutas Tarifa 5% Construcción):** **\$1,000.00**.  
* **Casillero 411 (Ventas Netas Tarifa Diferente 0%):** \$5,000.00 \- \$500.00 (Nota de Crédito) \= **\$4,500.00**. \| **Casillero 435 (Ventas Netas Tarifa 5%):** **\$1,000.00**.  
* **Casilleros 402 y 412 (Activos Fijos Gravados Bruto / Neto):** Reclasificación contable por **\$8,000.00** y **\$8,000.00**.  
* **Casilleros 405 y 415 (Ventas Tarifa 0% con Crédito Bruto / Neto):** **\$2,000.00** y **\$2,000.00**.  
* **Casillero 409 (Total Ventas Brutas):** \$5,000 (401) \+ \$8,000 (402) \+ \$2,000 (405) \+ \$1,000 (425) \= **\$16,000.00**.  
* **Casillero 419 (Total Ventas Netas):** \$4,500 (411) \+ \$8,000 (412) \+ \$2,000 (415) \+ \$1,000 (435) \= **\$15,500.00**.  
* **Casillero 421 (Impuesto Generado Ventas Normales Tarifa General):** (\$450.00 \+ \$300.00) \- \$75.00 \= **\$675.00**. \| **Casillero 445 (Impuesto Generado Tarifa 5%):** **\$50.00**.  
* **Casillero 422 (Impuesto Generado Activo Fijo):** **\$1,200.00**.  
* **Casillero 429 (Total Impuesto Generado en Ventas):** \$675.00 (421) \+ \$1,200.00 (422) \+ \$50.00 (445) \= **\$1,925.00**. Sin diferimiento: 482 = \$1,925.00; 483 = \$0.00; 484 = \$1,925.00; 485 = \$0.00; **499 = 483 \+ 484 = \$1,925.00**.

## **3.2 Sección 500: Resumen de Adquisiciones y Pagos y Factor de Proporcionalidad**

| Casillero | Concepto Oficial SRI | Tipo de Origen | Regla Contable y Extracción XML |
| :---- | :---- | :---- | :---- |
| **500** | Adquisiciones locales gravadas tarifa diferente de 0% con crédito (Bruto) | Automático XML / Criterio | Compras recibidas tarifa general \> 0% destinadas a la actividad ordinaria con derecho a crédito. |
| **510** | Adquisiciones locales gravadas tarifa diferente de 0% con crédito (Neto) | Fórmula Contable | Casillero 500 menos baseImponible de Notas de Crédito recibidas imputadas a compras con crédito. |
| **501 / 511** | Adquisiciones de activos fijos gravadas tarifa diferente de 0% con crédito (Bruto / Neto) | Abierto a Criterio Contable | Facturas de proveedores clasificadas contablemente como propiedades, planta y equipo productivos. |
| **502 / 512** | Adquisiciones locales gravadas tarifa diferente de 0% sin derecho a crédito (Bruto / Neto) | Abierto a Criterio Contable | Compras gravadas que no cumplen los requisitos de deducibilidad para crédito (gastos no deducibles). |
| **507 / 517** | Adquisiciones y pagos gravados con tarifa 0% (Bruto / Neto) | Automático XML | Suma de bases imponibles en compras recibidas con codigoPorcentaje 0 (menos NC en el neto). |
| **508 / 518** | Adquisiciones a contribuyentes RISE / RIMPE Negocio Popular (Bruto / Neto) | Automático XML | Compras sustentadas en Notas de Venta (codDoc 02\) emitidas por RIMPE Negocio Popular. |
| **531 / 532** | Adquisiciones locales No Objeto de IVA (Bruto / Neto) | Automático XML | Suma de bases imponibles en comprobantes de compras recibidos con codigoPorcentaje 6\. |
| **541 / 542** | Adquisiciones locales Exentas de IVA (Bruto / Neto) | Automático XML | Suma de bases imponibles en comprobantes de compras recibidos con codigoPorcentaje 7\. |
| **540 / 550 / 560** | Adquisiciones locales gravadas tarifa 5% materiales de construcción (Bruto / Neto / IVA) | Automático XML | Bloque diferenciado vigente desde febrero de 2025 para compras al 5% (codigoPorcentaje 5): 540 (Bruto), 550 (Neto) y 560 (IVA generado), integrándose al crédito tributario del casillero 564\. |
| **509 / 519** | Total Adquisiciones y Pagos (Bruto / Neto) | Fórmula Contable | Consolidación de todas las adquisiciones locales e importaciones del período. |
| **520** | Impuesto generado en compras locales con derecho a crédito tributario | Automático XML / Fórmula | Suma de valor de IVA de facturas clasificadas en 510 menos IVA de sus Notas de Crédito. |
| **521** | Impuesto generado en compras de activos fijos con derecho | Fórmula Contable | Valor de IVA asociado a las compras de activos fijos clasificadas en 511\. |
| **522** | Impuesto generado en adquisiciones sin derecho a crédito | Automático XML / Fórmula | IVA soportado en compras sin derecho a crédito (se registra al gasto/costo, no como crédito tributario). |
| **529** | Total Impuesto Generado en Adquisiciones | Fórmula Contable | 520 \+ 521 \+ 522 \+ 560 (más casilleros de importaciones en caso de existir). |
| **563** | Factor de proporcionalidad para crédito tributario | Fórmula Contable | (411 \+ 412 \+ 415 \+ 416 \+ 417 \+ 418\) / 419\. Ratio acotado entre 0.000000 y 1.000000, redondeado a seis decimales HALF_UP. Si 419 = 0, el factor es 0.000000. |
| **564** | Crédito Tributario aplicable en este período por adquisiciones | Fórmula Contable | **Regla general:** `(520 + 521 + 523 + 524 + 525 + 526 + 560) × 563`. **Derecho pleno del 560:** solo si `563 = 1.000000` (no hay ventas 0 % sin derecho) **o** el contribuyente tiene contabilidad separada con centros de costo exclusivos para ventas gravadas y lo declara con el parámetro `full_credit_560 = true`; entonces `564 = ((520 + 521 + 523 + 524 + 525 + 526) × 563) + 560`. El parámetro se confirma por declaración con evidencia; no se infiere del XML. |

### **Escenario Práctico 2: Clasificación de Compras y Factor de Proporcionalidad**

Los esquemas XML del SRI no informan el destino contable de una adquisición (si es mercadería deducible, activo fijo o consumo no deducible). En este escenario, el contador procesa el pool de facturas recibidas de proveedores del mes:

* **Facturas de Inventarios/Operación (Giro del Negocio):** Base imponible: \$4,000.00; IVA 15%: \$600.00.  
* **Nota de Crédito Recibida de Proveedor:** Devolución de mercadería. Base imponible: \$400.00; IVA 15%: \$60.00.  
* **Factura de Activo Fijo (Laptop de Oficina):** Factura recibida por \$1,000.00 \+ IVA 15% (\$150.00). El contador reclasifica este comprobante como Activo Fijo con derecho a crédito.  
* **Factura de Gastos Personales / Consumo no Justificado:** Factura de restaurante por \$200.00 \+ IVA 15% (\$30.00). El contador determina que no cumple con el principio de causalidad con la actividad productiva; se clasifica como **Sin Derecho a Crédito Tributario**.  
* **Facturas Recibidas Tarifa 0%:** Compras de insumos básicos y arriendos no gravados por \$500.00.

Resolución técnica de la Sección 500:

* **Casillero 500 (Bruto Compras con Crédito):** \$4,000.00. \| **Casillero 510 (Neto):** \$4,000.00 \- \$400.00 \= **\$3,600.00**.  
* **Casillero 520 (IVA Compras con Crédito):** \$600.00 \- \$60.00 \= **\$540.00**.  
* **Casilleros 501 / 511 (Activos Fijos Bruto / Neto):** \$1,000.00. \| **Casillero 521 (IVA Activo Fijo):** **\$150.00**.  
* **Casilleros 502 / 512 (Compras Sin Crédito Bruto / Neto):** \$200.00. \| **Casillero 522 (IVA Sin Crédito):** **\$30.00** (se cargará al gasto deducible de Impuesto a la Renta).  
* **Casilleros 507 / 517 (Compras Tarifa 0%):** \$500.00.  
* **Cálculo del Factor de Proporcionalidad (Casillero 563):** Aplicando la fórmula oficial (411 \+ 412 \+ 415 \+ 416 \+ 417 \+ 418\) / 419\. Asumiendo una empresa cuyas ventas netas con derecho a crédito suman \$13,500.00 (411 \+ 412 \+ 415 \+ 417 \+ 418\) y su total de ventas netas es de \$15,000.00 (casillero 419, debido a \$1,500.00 de ventas 0% sin derecho en el casillero 413):

\$\$\\text{Factor 563} \= \\frac{\\\$13,500.00}{\\\$15,000.00} \= 0.900000\$\$

* **Cálculo del Crédito Tributario Aplicable (Casillero 564):** Aplica la fórmula legal \$(520 \+ 521\) \\times 563\$:

\$\$\\text{Casillero 564} \= (\\\$540.00 \+ \\\$150.00) \\times 0.900000 \= \\\$690.00 \\times 0.90 \= \\\$621.00\$\$  
Los \$69.00 restantes de IVA pagado en adquisiciones que no pueden utilizarse como crédito tributario debido a la proporción del 10% de ventas tarifa 0% sin derecho, deben enviarse contablemente como gasto deducible en la declaración de Impuesto a la Renta de conformidad con el Art. 66 de la LRTI.

## **3.3 Sección 600: Resumen Impositivo (Liquidación del IVA y Arrastre de Saldos)**

| Casillero | Concepto Oficial SRI | Tipo de Origen | Regla Contable y Condición Lógica |
| :---- | :---- | :---- | :---- |
| **601** | Impuesto causado | Fórmula Contable | Diferencia positiva según fórmula oficial: MAX(0, 499 \- 564). (Donde 499 \= 429 si no hay diferimiento). |
| **602** | Crédito tributario aplicable en este período por adquisiciones | Fórmula Contable | Diferencia positiva si el crédito supera al impuesto liquidado: MAX(0, 564 \- 499). |
| **605** | Saldo crédito tributario mes anterior por adquisiciones | Abierto a Criterio Contable | Arrastre exacto del Casillero 615 de la declaración del mes anterior o saldo inicial auditado. |
| **606** | Saldo crédito tributario mes anterior por retenciones | Abierto a Criterio Contable | Arrastre exacto del Casillero 617 de la declaración del mes anterior o saldo inicial auditado. |
| **607** | Compensación de IVA por uso de medios electrónicos | Abierto a Criterio Contable | Compensación aplicable por pagos efectuados con dinero electrónico / medios autorizados. |
| **609** | (-) Retenciones en la fuente de IVA que le han sido efectuadas | Automático XML | Suma de valor de IVA en comprobantes de retención recibidos (07) en el período fiscal. |
| **608** | (-) Ajuste por IVA devuelto o rechazado imputable a crédito | Abierto a Criterio Contable | Valores devueltos formalmente por el SRI o resoluciones de rechazo en reclamos tributarios. |
| **615** | Saldo crédito tributario para el próximo mes por adquisiciones | Fórmula Contable | Crédito remanente acumulado de adquisiciones para el período siguiente: MAX(0, 602 \+ 605 \- 608\) (donde 602 \= MAX(0, 564 \- 499\) si las compras superan a las ventas, trasladando íntegramente dicho crédito más el saldo anterior 605 neto de ajustes 608). |
| **617** | Saldo crédito tributario para el próximo mes por retenciones | Fórmula Contable | Retenciones acumuladas no compensadas: MAX(0, 606 \+ 609 \- remanente de impuesto debido). |
| **620** | Subtotal a pagar | Fórmula Contable | Saldo neto a pagar al fisco: MAX(0, 601 \- 605 \- 606 \- 609 \+ 608 \- compensaciones autorizadas 603/604/607 \+ ajustes que disminuyen crédito 610-614). |
| **621** | IVA presuntivo por salas de juego y otros | Abierto a Criterio Contable | Liquidación especial para actividades con presunción legal de causación impositiva. |
| **699** | Total Impuesto a Pagar por Percepción | Fórmula Contable | Suma del subtotal a pagar y el IVA presuntivo: 620 \+ 621\. |

### **Escenario Práctico 3A: Liquidación con Impuesto a Pagar y Absorción Escalonada**

Supongamos que en el período corriente una empresa presenta los siguientes valores consolidados:

* **Total Impuesto Liquidado en Ventas (Casillero 499 / 429):** \$1,500.00.  
* **Crédito Tributario de Compras del Período (Casillero 564):** \$600.00.  
* **Saldo Crédito Adquisiciones Mes Anterior (Casillero 605):** \$200.00 (trasladado del casillero 615 del mes previo).  
* **Saldo Crédito Retenciones Mes Anterior (Casillero 606):** \$150.00 (trasladado del casillero 617 del mes previo).  
* **Retenciones de IVA Recibidas en el Mes (Casillero 609):** \$300.00 (suma extraída de comprobantes electrónicos de retención recibidos en casillero 609).

El orden de absorción y cálculo estipulado por el SRI se ejecuta cronológica y matemáticamente así:

3. **Determinación del Impuesto Causado (Casillero 601):** \$1,500.00 (499) \- \$600.00 (564) \= **\$900.00**. (Casillero 602 \= \$0.00).  
4. **Compensación por Saldo Anterior de Adquisiciones (Casillero 605):** El impuesto causado de \$900.00 absorbe los \$200.00 de adquisiciones anteriores. Saldo adeudado remanente: \$700.00. El saldo de adquisiciones para el próximo mes (Casillero 615\) queda en **\$0.00**.  
5. **Compensación por Retenciones Anteriores y del Período (Casilleros 606 y 609):** El total de retenciones disponibles suma \$450.00 (\$150.00 previas en 606 \+ \$300.00 del mes en 609). Como el saldo adeudado es de \$700.00, se absorben íntegramente los \$450.00 de retenciones, reduciendo la obligación a pagar.  
6. **Subtotal a Pagar (Casillero 620 / 699):** \$700.00 \- \$450.00 \= **\$250.00**.  
7. **Saldos para el Próximo Mes (Casilleros 615 y 617):** Ambos quedan en **\$0.00**, dado que fueron consumidos en su totalidad contra el impuesto del período.

### **Escenario Práctico 3B: Liquidación con Crédito Tributario a Favor**

En caso de que las compras superen a las ventas (por ejemplo, adquisición de inventarios para temporada):

* Impuesto Generado en Ventas (429): \$800.00 \| Crédito en Adquisiciones (564): \$1,200.00.  
* Saldo Anterior Adquisiciones (605): \$100.00 \| Saldo Anterior Retenciones (606): \$50.00 \| Retenciones del Mes (609): \$70.00.

Resultados de la liquidación:

* **Casillero 601 (Impuesto causado):** \$0.00. \| **Casillero 602 (Crédito del mes):** \$1,200 \- \$800 \= **\$400.00**.  
* **Casillero 615 (Crédito Adquisiciones Próximo Mes):** \$400.00 (mes actual) \+ \$100.00 (mes anterior) \= **\$500.00**.  
* **Casillero 617 (Crédito Retenciones Próximo Mes):** \$50.00 \+ \$70.00 \= **\$120.00** intactos (no hubo impuesto que los absorbiera).  
* **Casillero 620 / 699 (Impuesto a Pagar):** **\$0.00**.

## **3.4 Secciones 700, 800 y 900: Agentes de Retención, Sustitutivas y Totales**

| Casillero | Concepto Oficial SRI | Tipo de Origen | Regla Contable y Extracción XML |
| :---- | :---- | :---- | :---- |
| **721 \- 731** | Retenciones de IVA efectuadas (10%, 20%, 30%, 50%, 70%, 100%) | Automático XML | Suma de valor de IVA en comprobantes de retención emitidos por el contribuyente (codDoc 07). |
| **799** | Total Impuesto Retenido | Fórmula Contable | Suma de los casilleros 721 \+ 723 \+ 725 \+ 727 \+ 729 \+ 731\. |
| **801** | Total Retenciones a Pagar | Fórmula Contable | 801 \= 799 \- 800 (donde 800 corresponde a retenciones devueltas o compensadas). |
| **859** | Subtotal a Pagar (Consolidado Percepción y Retención) | Fórmula Contable | 859 \= 699 \+ 801 (Suma total de liquidación antes de pagos previos e intereses). |
| **890** | Pago previo (en declaraciones sustitutivas) | Abierto a Criterio Contable | Monto efectivamente cancelado en la declaración original que se sustituye. |
| **902** | Total Impuesto a Pagar | Fórmula Contable | MAX(0, 859 \- 890\) (Diferencia de impuesto a cancelar tras deducir pago previo). |
| **897 / 898** | Intereses por mora y Multas | Abierto a Criterio Contable | Cálculo conforme a la fecha de vencimiento según noveno dígito del RUC y tasas oficiales del BCE. |
| **999** | Total Pagado | Fórmula Contable | 902 \+ 897 \+ 898\. |

### **Escenario Práctico 4: Retenciones Emitidas en Comprobantes Electrónicos y Sustitutivas**

Una sociedad calificada por el SRI como Agente de Retención emitió en el período tres comprobantes electrónicos de retención:

* **Retención 1 (Bienes Muebles):** Compra de suministros a persona jurídica. Base IVA: \$600.00. Retención 30% (`codigoRetencion = 725`): **\$180.00** \-\> Casillero 725\.  
* **Retención 2 (Servicios Profesionales):** Honorarios profesionales gravados a persona natural. Base IVA: \$300.00. Retención 70% (`codigoRetencion = 729`): **\$210.00** \-\> Casillero 729\.  
* **Retención 3 (Liquidación de Compra):** Prestación de servicios con liquidación de compra. Base IVA: \$100.00. Retención 100% (`codigoRetencion = 731`): **\$100.00** \-\> Casillero 731\.

Consolidación impositiva:

* **Casillero 799 (Total Impuesto Retenido):** \$180.00 \+ \$210.00 \+ \$100.00 \= **\$490.00**.  
* **Casillero 801 (Total Retenciones a Pagar):** \$490.00 (799) \- \$0.00 (800) \= **\$490.00**. \| **Casillero 859 (Subtotal a Pagar):** Si del Casillero 699 la empresa debía pagar \$250.00 de percepción: \$250.00 (699) \+ \$490.00 (801) \= **\$740.00**.  
* **Declaración Sustitutiva:** Si esta declaración corresponde a una sustitutiva y en la original se cancelaron \$500.00, el contador digita \$500.00 en el **Casillero 890** (Pago Previo). Por ende, el impuesto neto a cancelar (**Casillero 902**) será de: \$740.00 (859) \- \$500.00 (890) \= **\$240.00**.

# **4\. Catálogo Consolidado de Casilleros Abiertos a Criterio del Contador**

La siguiente matriz recopila exhaustivamente aquellos casilleros que ningún motor automatizado puede derivar únicamente a partir de los XML del SRI, detallando la causa técnica y el soporte contable que debe contrastar el profesional contable:

| Casillero | Nombre Oficial SRI | ¿Por qué el XML no lo determina? | Soporte Contable y Documental a Revisar |
| :---- | :---- | :---- | :---- |
| **402 / 412 / 422** | Ventas de Activos Fijos Gravadas | El XML sólo tiene tarifa y base, no sabe si el bien vendido era un activo fijo o mercadería. | Kardex, Libro Mayor de Propiedades, Planta y Equipo y acta de baja o enajenación. |
| **403 / 413 vs. 405 / 415** | Ventas Tarifa 0% Sin / Con Derecho a Crédito | El XML indica tarifa 0%, pero no define si la actividad económica da o no derecho a crédito tributario. | RUC del contribuyente, Art. 65 de la LRTI y giros comerciales autorizados con crédito. |
| **407 / 417** | Exportaciones de Bienes | La factura de exportación en XML debe correlacionarse obligatoriamente con el trámite aduanero. | Declaración Aduanera de Exportación (DAE) regularizada emitida por el SENAE y documento de embarque. |
| **408 / 418** | Exportaciones de Servicios | Se requiere constatar que el aprovechamiento económico del servicio se dé íntegramente en el exterior. | Contratos de prestación de servicios internacionales, facturas emitidas e ingresos de divisas bancarias. |
| **501 / 511 / 521** | Adquisiciones de Activos Fijos Gravadas con Crédito | La factura del proveedor no distingue si la compra es inventario, gasto operacional o activo fijo. | Política contable de capitalización, órdenes de compra y asiento contable en cuentas del grupo de activos fijos. |
| **502 / 512 / 522** | Adquisiciones Locales Sin Derecho a Crédito | El XML contiene IVA válido, pero el gasto puede ser no deducible para la actividad generadora de renta. | Criterio de deducibilidad del Art. 10 y Art. 66 de la LRTI (gastos no relacionados con el giro del negocio). |
| **605** | Saldo Crédito Adquisiciones Mes Anterior | Los comprobantes del mes actual no contienen información histórica de meses precedentes. | Formulario 104 del mes fiscal anterior presentado ante el SRI, verificando el Casillero 615\. |
| **606** | Saldo Crédito Retenciones Mes Anterior | Corresponde a saldos acumulados de períodos fiscales anteriores que no constan en los XML corrientes. | Formulario 104 del mes fiscal anterior presentado ante el SRI, verificando el Casillero 617\. |
| **608** | Ajuste por IVA Devuelto o Rechazado | Deriva de resoluciones administrativas emitidas por el SRI y no de comprobantes estándar. | Resoluciones administrativas de devolución de IVA o notas de crédito desmaterializadas del SRI. |
| **890** | Pago Previo en Declaraciones Sustitutivas | Aplica sólo en sustitutivas para acreditar el desembolso efectuado en la declaración original. | Comprobante de pago o débito bancario de la declaración original de IVA que se sustituye. |
| **897 / 898** | Intereses por Mora y Multas | Dependen de la fecha efectiva de presentación y no de la fecha de emisión de los comprobantes. | Calendario tributario del SRI según el noveno dígito del RUC y tablas de tasas de mora publicadas por el BCE. |

# **5\. Validación de Versiones, Criterios Conservados y Checklist de Confirmación Contable**

## **5.1 Origen Técnico de las Diferencias entre Versiones del Formulario 104**

Las discrepancias en la numeración y estructura de casilleros observadas en la práctica tributaria ecuatoriana obedecen a tres causas principales:

* **Reformas Tributarias y Nuevas Tarifas:** La incorporación de la tarifa reducida del 5% para materiales de construcción mediante reformas legales generó la necesidad de crear un bloque propio e independiente (casilleros 425/435/445 en ventas y 540/550/560 en compras), separándolo del casillero general 401/500.  
* **Evolución Tecnológica del Formulario Web del SRI:** Respecto a modelos previos a 2016 y la resolución NAC-DGERCGC16-00000210, la plataforma del SRI reordenó las exportaciones hacia los casilleros 407/408 y 417/418, y asignó 405/415 para ventas con derecho a crédito. En la liquidación impositiva, el casillero 607 se reservó para compensaciones por medios electrónicos y el casillero 609 absorbió las retenciones de IVA efectuadas al contribuyente.  
* **Cadena de Totales y Sustitutivas:** En la sección de liquidación, 801 consolida las retenciones líquidas a pagar (799 \- 800), 859 es el subtotal a pagar (699 \+ 801), 890 alberga el pago previo en sustitutivas y 902 es el saldo impositivo a liquidar (859 \- 890).

## **5.2 Criterios Contables que se Mantienen Intactos**

A pesar de las adecuaciones de numeración, la lógica contable y de auditoría se mantiene inalterada:

* **Notas de Crédito (codDoc \= 04):** Nunca restan de los casilleros brutos (401, 500, etc.); reducen exclusivamente los valores netos (411, 510, etc.) y descuentan el IVA (421, 520).  
* **Notas de Débito (codDoc \= 05):** Se suman directamente en el valor bruto y en el valor neto en el período de emisión o recepción.  
* **Liquidaciones de Compra (codDoc \= 03):** Se registran como compras locales en casilleros 500 y 520, y causan obligatoriamente la retención en la fuente del 100% en el casillero 731\.  
* **Retenciones de IVA:** Las recibidas constituyen crédito tributario y van al casillero 609; las emitidas por el contribuyente se desglosan por alícuota en los casilleros 721 al 731 y se totalizan en el casillero 799\.  
* **Códigos 6 y 7 de Comprobantes XML:** Alimentan transferencias No Objeto y Exentas en casilleros 431/441 en ventas y 531/532 y 541/542 en compras; no corresponden al régimen RIMPE.  
* **Campos Abiertos a Criterio Contable:** Permanecen como campos editables y confirmables por el profesional contable, sin que ningún sistema deba forzar ceros automáticos.

## **5.3 Checklist de Preguntas de Confirmación Contable para Automatización**

Antes de parametrizar o ejecutar motores de cálculo automatizados, el contador debe responder y validar las siguientes preguntas clave:

1. **¿El formulario en uso es el vigente (609 retenciones recibidas, 620 subtotal a pagar, 607 medios electrónicos)?** El motor asume el esquema vigente; la versión anterior solo se soporta si se carga su mapa de casilleros.
2. **¿El sujeto pasivo difiere el IVA de ventas a crédito (bloque 480–499)?** Sin diferimiento: `482 = 429`, `484 = 429`, `485 = 0`, `483 = 0`, `499 = 429`. Con diferimiento: `499 = 483 + 484`; el 484 se calcula por tarifa sobre la base de contado y el 485 arrastra al mes siguiente. Confirmar si el contribuyente aplica el Art. 67 LRTI.
3. **¿Existen compensaciones (603, 604, 607) o ajustes por IVA devuelto/rechazado (608, 610–614)?** En el 620, 608 y 610–614 suman al valor a pagar y 603/604/607 se restan; en el 615, 608 se resta del crédito.
4. **¿La empresa transfiere o adquiere al 5 % (materiales de construcción)?** Ventas en 425/435/445 desde 2024-04; compras en 540/550/560 desde 2025-02. Antes se agrupan en 401/500/520.
5. **¿El IVA del 5 % de compras (560) tiene derecho pleno o se prorratea por 563?** Solo es pleno con `563 = 1.000000` o con contabilidad separada y centros de costo exclusivos de ventas gravadas (`full_credit_560 = true`). La respuesta se documenta por contribuyente y período.
6. **¿El contribuyente opera en feriados con tarifa 8 % (turismo)?** Si sí, indicar los decretos y fechas aplicables al período; el 8 % no es vigencia continua.
7. **¿Se confirma la fórmula del total 409/419 con el bloque 5 %?** La v4 suma 425/435 al total y deja 431/441 fuera; debe validarse contra el XLS vigente antes de cerrar la primera declaración.
8. **¿Se mantienen 406/416?** Sí: existen en el formulario y el 419/563 los incluyen. La v4 los restaura.


## **5.4 Contrato versionado del motor (JSON)**

Este bloque es la referencia normativa del cálculo; el código debe implementarlo sin reinterpretarlo. Los nombres de ruleset son los que usa la aplicación.

```json
{
  "engine_version": "4.2.0",
  "rulesets": {
    "FORM_104_V2025_02_CURRENT": {
      "period_from": "2025-02-01",
      "period_to": null,
      "five_percent_sales": true,
      "five_percent_purchases": true
    },
    "FORM_104_V2024_04_TO_2025_01": {
      "period_from": "2024-04-01",
      "period_to": "2025-01-31",
      "five_percent_sales": true,
      "five_percent_purchases": false
    },
    "FORM_104_V2016_NAC_0210_PRE_5PCT": {
      "period_from": "2016-06-01",
      "period_to": "2024-03-31",
      "five_percent_sales": false,
      "five_percent_purchases": false
    },
    "LEGACY_PRE_2016": {
      "period_from": null,
      "period_to": "2016-05-31",
      "five_percent_sales": false,
      "five_percent_purchases": false,
      "map": null
    }
  },
  "tariffs": [
    { "sri_percentage_code": "0",  "rate": "0.00",  "valid_from": null,         "valid_to": null,         "window_kind": "open" },
    { "sri_percentage_code": "2",  "rate": "12.00", "valid_from": "2017-06-01", "valid_to": "2024-03-31", "window_kind": "range" },
    { "sri_percentage_code": "3",  "rate": "14.00", "valid_from": "2016-06-01", "valid_to": "2017-05-31", "window_kind": "range" },
    { "sri_percentage_code": "4",  "rate": "15.00", "valid_from": "2024-04-01", "valid_to": null,         "window_kind": "open" },
    { "sri_percentage_code": "5",  "rate": "5.00",  "valid_from": "2024-04-01", "valid_to": null,         "window_kind": "open", "purchases_from": "2025-02-01" },
    { "sri_percentage_code": "6",  "rate": "0.00",  "valid_from": null,         "valid_to": null,         "window_kind": "open" },
    { "sri_percentage_code": "7",  "rate": "0.00",  "valid_from": null,         "valid_to": null,         "window_kind": "open" },
    { "sri_percentage_code": "8",  "rate": "8.00",  "valid_from": null,         "valid_to": null,         "window_kind": "decree" },
    { "sri_percentage_code": "10", "rate": "13.00", "valid_from": null,         "valid_to": "2024-03-31", "window_kind": "range", "effective": false, "note": "Tarifa base legal sustituida por el Decreto 198 antes de regir" }
  ],
  "routing": {
    "sales": {
      "zero_without_credit": ["403", "413"],
      "zero_asset_without_credit": ["404", "414"],
      "zero_with_credit": ["405", "415"],
      "zero_asset_with_credit": ["406", "416"],
      "general": ["401", "411", "421"],
      "five": ["425", "435", "445"],
      "not_object_or_exempt": ["431", "441"]
    },
    "purchases": {
      "general": ["500", "510", "520"],
      "five": ["540", "550", "560"],
      "rimpe_popular": ["508", "518"],
      "not_object": ["531", "532"],
      "exempt": ["541", "542"]
    }
  },
  "formulas": {
    "409": "401 + 402 + 403 + 404 + 405 + 406 + 407 + 408 + 425",
    "419": "411 + 412 + 413 + 414 + 415 + 416 + 417 + 418 + 435",
    "429": "421 + 422 + 445",
    "482": "429",
    "483": "previous_declaration_485",
    "484": "sum(rate * cash_base(rate))",
    "485": "max(0, 482 - 484)",
    "499": "483 + 484",
    "563": "419 > 0 ? min(1.000000, max(0.000000, round((411 + 412 + 415 + 416 + 417 + 418 + 420) / 419, 6))) : 0.000000",
    "564": "(563 == 1.000000 || full_credit_560) ? round(((520 + 521 + 523 + 524 + 525 + 526) * 563) + 560, 2) : round((520 + 521 + 523 + 524 + 525 + 526 + 560) * 563, 2)",
    "601": "max(0.00, round(499 - 564, 2))",
    "602": "max(0.00, round(564 - 499, 2))",
    "615": "max(0.00, round(602 + 605 - 608, 2))",
    "617": "max(0.00, round(606 + 609 - max(0.00, 601 - 605), 2))",
    "620": "max(0.00, round(601 - 605 - 606 - 609 + 608 - (603 + 604 + 607) + (610 + 611 + 612 + 613 + 614), 2))",
    "699": "round(620 + 621, 2)",
    "799": "round(721 + 723 + 725 + 727 + 729 + 731, 2)",
    "801": "max(0.00, round(799 - 800, 2))",
    "859": "round(699 + 801, 2)",
    "902": "max(0.00, round(859 - 890, 2))",
    "999": "round(902 + 897 + 898, 2)"
  },
  "context_parameters": {
    "fiscal_period": "YYYY-MM",
    "ruleset": "resolved by period date",
    "difiere_credito": "boolean",
    "full_credit_560": "boolean",
    "carried_forward_483": "decimal",
    "carried_forward_605": "decimal",
    "carried_forward_606": "decimal",
    "previous_payment_890": "decimal"
  }
}
```

**Reglas del contrato.** (a) El ruleset se resuelve por la fecha del período fiscal, no por la fecha de presentación. (b) Un `codigoPorcentaje` fuera de su ventana es un hallazgo, no una tarifa válida. (c) El 8 % exige ventana de decreto; un `valid_from` fijo es un error. (d) Ningún casillero sin fuente se devuelve como cero: se marca externo o editable. (e) `full_credit_560` y `difiere_credito` se confirman por declaración. (f) Sin diferimiento, `483 = 485 = 0`, `484 = 429` y `499 = 429`; con diferimiento se usa la base de contado por tarifa y el arrastre del `485` anterior.

# **6\. Consolidación v4: cambios y puntos de firma**

## **6.1 Cambios de la v3 a la v4**

| # | Tema | v3 | v4 |
| :-- | :-- | :-- | :-- |
| 1 | Etiquetas 480–499 | Principio sin fórmula; 499 = 429 si no difiere | 482 = 429; 483 = arrastre previo; 484 = porción de contado del mes; 485 = 482 − 484; 499 = 483 + 484 |
| 2 | Tarifa 13 % | Vigente desde 2024-04-01, sin cierre | Base legal no efectiva; cierra el 2024-03-31 |
| 3 | Tarifa 8 % | "Se agrupa"; sin fecha | Ventana por decreto de feriado; no es vigencia continua |
| 4 | 406/416 | Omitidos en 3.1 | Restaurados en tabla, ruteo, 409/419 y 563 |
| 5 | 0 % con derecho | 403/413 o 404/414 | 405/415 y 406/416 |
| 6 | 560 | "derecho pleno según actividad" | Regla objetiva con `full_credit_560` y `563 = 1` |
| 7 | 409/419 | Incluían 431/441 | Incluyen 425/435; 431/441 quedan informativos |
| 8 | Contrato del motor | Sin JSON | JSON versionado con rulesets `FORM_104_*` |
| 9 | 480/481 | Pendiente de captura manual | Derivados del bloque `<pagos>` del comprobante; sin pagos quedan pendientes, no en cero |
| 10 | Casilleros confirmados | Solo cálculo automático | Tabla de overrides con motivo y autor; el valor confirmado reemplaza el cálculo y viaja en la declaración |

## **6.2 Puntos que requieren firma del contador**

**Nota de control:** la fórmula de 563 varía en documentos internos y no existe aquí copia de la guía/XLS oficial del período que permita certificar el campo 420. No se debe presentar como fórmula firmada. Mantener 563 no disponible hasta comparar su numerador con la fuente primaria oficial vigente y registrar el resultado de la prueba independiente.

> **Directiva del contador (2026-12-09).** Se admite la lectura de la v4: el numerador del 563 incluye el campo 420 (ventas netas con tarifa variable o reducida por decreto que dan derecho a crédito). El 420 **no** entra en el 419 porque no es una operación adicional; es una porción de la base neta que ya está en el denominador. El campo se expone como dato manual del borrador y el factor **no se estima**: con la clasificación de naturaleza IVA pendiente, cualquier factor parcial tendería a 1,000000 y sobreestimaría el 564. El 563 se muestra como pendiente con su fórmula y se confirma por override al cerrar la declaración.

> **Directiva del contador (2026-12-09) — tarifa 15 %.** El 15 % (código 4) es una sola franja continua desde 2024-04-01 hasta hoy, confirmada para 2026 por la Circular NAC-DGECCGC25-00006; no se abre fila adicional. El código 10 (13 %) cierra el 2024-03-31 como tarifa base legal no efectiva; cualquier fila posterior del código 10 se conserva solo como nota de control técnica y un comprobante que lo traiga se marca para revisión.

**Estado de las 5 decisiones (Directiva del contador 2026-12-09):** (1) `full_credit_560` — cerrada, se interpreta como parámetro de contribuyente con contabilidad separada y se confirma por declaración; (2) diferimiento 480–499 — cerrada, sin diferimiento `483 = 485 = 0`, `484 = 429` y `499 = 429`, y con diferimiento se usa la base de contado por tarifa; (3) total 409/419 — cerrada, el bloque 5 % entra y 431/441 queda fuera; (4) 8 % turismo — abierta por período, se administra con el calendario de decretos; (5) remanente 617 — cerrada con la fórmula de la tabla. Las decisiones cerradas no requieren nueva firma, solo su registro en cada declaración cuando el contribuyente use la excepción.

> **Directiva del contador (2026-12-09).** Se admite la lectura de la v4: el numerador del 563 incluye el campo 420 (ventas netas con tarifa variable o reducida por decreto que dan derecho a crédito). El 420 **no** entra en el 419 porque no es una operación adicional; es una porción de la base neta que ya está en el denominador. El campo se expone como dato manual del borrador y el factor **no se estima**: con la clasificación de naturaleza IVA pendiente, cualquier factor parcial tendería a 1,000000 y sobreestimaría el 564. El 563 se muestra `pending` con su fórmula y se confirma por override al cerrar la declaración.

> **Directiva del contador (2026-12-09) — tarifa 15 %.** El 15 % (código 4) es una sola franja continua desde 2024-04-01 hasta hoy, confirmada para 2026 por la Circular NAC-DGECCGC25-00006; no se abre fila adicional. El código 10 (13 %) cierra el 2024-03-31 como tarifa base legal no efectiva; cualquier fila posterior del código 10 se conserva solo como nota de control técnica y un comprobante que lo traiga se marca para revisión.

| # | Punto | Qué se firma | Efecto si no se firma |
| :-- | :-- | :-- | :-- |
| 1 | 5 % con derecho pleno | Criterio de contabilidad separada / centros de costo exclusivos (`full_credit_560`) | El 560 se prorratea siempre por 563 |
| 2 | Diferimiento 480–499 | Si aplica Art. 67 LRTI y la base de contado por tarifa | 484 se estima y se marca como estimación |
| 3 | Total 409/419 | Si el bloque 5 % entra en el total y si 431/441 queda fuera | 409/419 se muestran como provisionales |
| 4 | 8 % turismo | Decretos y fechas que aplican a los períodos declarados | Los comprobantes al 8 % se marcan para revisión |
| 5 | 617 | Fórmula del remanente de retenciones: `617 = max(0, 606 + 609 − max(0, 601 − 605))`. Se confirma como la interpretación vigente: el remanente de retenciones solo existe si las retenciones disponibles superan lo que no absorbió el crédito del mes anterior. | 617 queda como pendiente, no como cero |

## **6.3 Captura de 480/481 y confirmación de casilleros**

**480/481 desde el XML.** El motor lee el bloque `<pagos>` de cada factura y conserva una fila por forma de pago con su plazo en días (los meses se convierten a 30 días). La operación se clasifica como `cash` (todas las formas sin plazo), `credit` (todas con plazo), `mixed` (conviven ambas) o `unspecified` (el comprobante no informa pagos). `480` suma la base gravada de operaciones `cash` y `481` la de operaciones `credit`; solo entran tarifas distintas de 0 %, no objeto (6) y exento (7).

- Una factura sin `<pagos>` **no se asume de contado**: no suma a `480` ni a `481` y el casillero se muestra pendiente si no hay otra base clasificada.
- Una factura `mixed` tampoco se reparte: va a `unspecified` porque el agregado no puede separar el impuesto por forma de pago.
- Cuando hay base clasificada y base sin dato en el mismo período, el casillero muestra la cifra parcial con una advertencia explícita.

**Confirmación manual.** Mientras el período esté abierto (`fiscal_periods.locked_at` nulo y estado distinto de `locked`/`closed`), el contador puede confirmar cualquier casillero con `PUT /v1/companies/{company}/form-104/overrides/{lineCode}`. Cada confirmación exige `reason` y deja autor y fecha; `DELETE` sobre la misma ruta retira la confirmación y el borrador vuelve al cálculo automático. Un valor confirmado en cero es una decisión válida y se conserva como fuente manual en la declaración; un cero calculado no se registra.

