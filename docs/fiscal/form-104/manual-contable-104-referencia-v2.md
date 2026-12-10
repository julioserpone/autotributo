# Manual Técnico Contable y Esquema de Reglas: Construcción y Liquidación del Formulario 104 (IVA) del SRI a partir de Comprobantes Electrónicos (XML)

Guía operativa, tributaria, contable y de parametrización de reglas versionadas para Contadores Públicos Autorizados (CPA), auditores fiscales y el motor de cálculo de **Autotributo**. Este documento unifica la normativa de la Resolución **NAC-DGERCGC16-00000210**, las reformas de tarifas vigentes (2024–2025), el tratamiento de comprobantes XML emitidos y recibidos, las ocho precisiones oficiales de casilleros vigentes y el esquema estructurado de reglas por versión y vigencia para motores de IA.

---

## 1. Base Legal y Criterios Contables Generales (NAC-DGERCGC16-00000210)

### 1.1 Fundamento Normativo, Periodicidad y Principio de Devengo

La Resolución N° **NAC-DGERCGC16-00000210** emitida por el Servicio de Rentas Internas (SRI) establece las directrices reglamentarias para la declaración y pago del Impuesto al Valor Agregado (IVA) mediante el **Formulario 104**. Desde el punto de vista contable y tributario, la declaración puede presentarse bajo dos modalidades de periodicidad:

* **Declaración Mensual:** Obligatoria para personas naturales obligadas a llevar contabilidad y sociedades que comercialicen bienes o presten servicios gravados con tarifa diferente de $0\%$, así como para sujetos pasivos que actúen como agentes de retención de IVA.
* **Declaración Semestral:** Aplicable a contribuyentes cuyas transferencias de bienes o prestaciones de servicios estén exclusivamente gravadas con tarifa $0\%$ o no se encuentren sujetas al impuesto, salvo que exista la obligación de actuar como agente de retención, en cuyo caso deben declarar mensualmente. También aplica por defecto a los contribuyentes sujetos al Régimen RIMPE – Emprendedor (salvo que opten por declaración mensual).

En el régimen tributario ecuatoriano, el IVA opera bajo el **principio de devengo**: el impuesto se causa y se vuelve exigible en el momento en que se efectúe la transferencia de dominio del bien mueble o se preste el servicio, momento en el cual debe emitirse obligatoriamente el comprobante de venta, con independencia de si la contraprestación se percibe de contado o a crédito. Asimismo, el formulario exige una segregación contable estricta entre:

* **Valores Brutos:** Corresponden a la suma consolidada de las bases imponibles facturadas en el período sin descontar devoluciones ni rescisiones (Facturas, Liquidaciones de Compra y Notas de Débito).
* **Valores Netos:** Resultan de restar de los valores brutos las Notas de Crédito autorizadas por el SRI emitidas o recibidas en el mismo período fiscal.

### 1.2 Tratamiento de Tarifas Variables en el Tiempo e Identificación en XML

La normativa tributaria ecuatoriana ha experimentado sucesivas reformas en las alícuotas de IVA: tarifa general del $12\%$, incremento al $15\%$ (con alícuota básica temporal del $13\%$), tarifa reducida al $8\%$ en feriados turísticos y tarifa del $5\%$ para transferencias locales de materiales de construcción. Para garantizar la consistencia fiscal sin importar el año o período examinado, se debe constatar la lectura de los siguientes nodos dentro de los comprobantes electrónicos XML:

* `<codigo>`: Debe ser exactamente igual a `2`, que identifica el impuesto IVA en las tablas del SRI.
* `<codigoPorcentaje>`: Código oficial asignado por el SRI que define la tarifa aplicable.
* `<tarifa>`: Alícuota porcentual explícita aplicada a la operación (ej. `15.00`, `12.00`, `8.00`, `5.00`, `0.00`).
* `<baseImponible>`: Monto neto de la transacción sujeto a imposición sobre el cual se liquida la alícuota.
* `<valor>`: Impuesto liquidado resultante de multiplicar la base imponible por la alícuota correspondiente.

La siguiente tabla resume las equivalencias oficiales de las tarifas de IVA del SRI y su consolidación en el Formulario 104 vigente:

| Código SRI | Tarifa Legal | Concepto y Base Normativa | Tratamiento en Formulario 104 Vigente |
| :--- | :--- | :--- | :--- |
| **0** | $0\%$ | Transferencias gravadas con tarifa $0\%$ (bienes de primera necesidad, insumos agrícolas, etc.) | Ventas: Casilleros `403`/`413`, `404`/`414` o `405`/`415` según derecho a crédito y naturaleza del bien. Compras: Casilleros `507`/`517`. |
| **2** | $12\%$ | Tarifa general histórica (vigente hasta el 31 de marzo de 2024) | Se agrupa en casilleros de tarifa diferente de $0\%$ (`401`/`411`/`421` en ventas; `500`/`510`/`520` en compras). |
| **3** | $14\%$ | Tarifa temporal histórica (Ley de Solidaridad de 2016) | Se agrupa en casilleros de tarifa diferente de $0\%$. |
| **4** | $15\%$ | Tarifa general vigente desde el 1 de abril de 2024 | Se agrupa en casilleros de tarifa diferente de $0\%$ (`401`/`411`/`421` en ventas; `500`/`510`/`520` en compras). |
| **5** | $5\%$ | Tarifa reducida para materiales de construcción (Ley de Eficiencia Económica) | Bloque diferenciado vigente: Ventas en casilleros `425`/`435`/`445` (desde abril-2024); Adquisiciones en casilleros `540`/`550`/`560` (desde febrero-2025). Antes de esas fechas se agrupaba en `401`/`500`/`520`. |
| **6** | No Objeto | Operaciones que no configuran el hecho generador del impuesto | Ventas: Casilleros `431`/`441`. Compras: Casilleros `531`/`532`. (No corresponde a RIMPE). |
| **7** | Exento | Operaciones exentas expresamente por la Ley de Régimen Tributario Interno | Ventas: Casilleros `431`/`441`. Compras: Casilleros `541`/`542`. (No corresponde a RIMPE). |
| **8** | $8\%$ | Tarifa reducida en feriados para el sector turístico registrado | Se agrupa en casilleros de tarifa diferente de $0\%$ (`401`/`411`/`421` en ventas; `500`/`510`/`520` en compras). |
| **10** | $13\%$ | Tarifa base fijada por el Ejecutivo sujeta a modificación | Se agrupa en casilleros de tarifa diferente de $0\%$. |

### 1.3 Matriz de Decisión por Tipo de Contribuyente y Régimen Tributario

Desde la unificación del Formulario 104 en línea del SRI (que absorbió formalmente al antiguo Formulario 104A para personas no obligadas a llevar contabilidad), la **estructura de casilleros del Formulario 104 es única**. No obstante, las **reglas de obligatoriedad, periodicidad de presentación, habilitación de bloques y tratamiento de comprobantes XML varían sustancialmente** según el perfil tributario del contribuyente:

| Perfil y Régimen del Contribuyente | Periodicidad | Contabilidad | Bloques Habilitados en Formulario 104 | Reglas de Negocio para el Agente / Motor de IA |
| :--- | :--- | :--- | :--- | :--- |
| **Sociedades** (Personas Jurídicas - Régimen General / RIMPE Emprendedor) | Mensual obligatoria (Rég. General) o Semestral / Mensual opcional (RIMPE Emprendedor) | **Sí** (Siempre obligadas) | Todos los bloques activos: Ventas (`400`), Adquisiciones (`500`), Resumen Impositivo (`600`) y Retenciones efectuadas (`700`). | Procesa facturas emitidas y recibidas. Aplica retenciones en Sección `700` si ostenta designación como agente de retención o emite Liquidaciones de Compra (`03`). En RIMPE semestral agrupa comprobantes en bloques semestrales (Ene-Jun / Jul-Dic). |
| **Personas Naturales Obligadas a Llevar Contabilidad** (Rég. General / RIMPE) | Mensual (ventas $> 0\%$ o agente de retención) o Semestral ($100\%$ ventas $0\%$ y no retiene) | **Sí** | Estructura completa idéntica a sociedades (Secciones `400`, `500`, `600` y Sección `700` si aplica retención). | Mapeo integral de activos fijos (`402`, `501`), proporcionalidad y arrastres contables auditados de casilleros `615` y `617`. |
| **Personas Naturales NO Obligadas a Llevar Contabilidad** (Régimen General) | Mensual (ventas $> 0\%$) o Semestral (solo ventas $0\%$) | **No** | Vista simplificada en SRI en línea: Secciones `400`, `500` y `600`. Sección `700` oculta salvo emisión de Liquidación (`03`) o exterior. | El crédito tributario (`500`/`510` vs `502`/`512`) se restringe rígidamente a adquisiciones con causalidad directa en la actividad del RUC (excluye gastos personales como alimentación, vestimenta o salud no conexos). |
| **RIMPE – Emprendedor** (Ingresos brutos anuales de $\$20,000.01$ a $\$300,000$) | Semestral por defecto (Julio y Enero) u opción voluntaria Mensual | Según su condición jurídica (sociedades sí, personas naturales según volumen) | Secciones `400`, `500` y `600` activas. Sección `700` solo si emite Liquidaciones de Compra (no son agentes de retención generales). | Emiten facturas desglosando IVA ($15\%$, $5\%$, etc.). **Alerta de ventana temporal:** El motor debe consolidar XMLs de los 6 meses del semestre cuando la periodicidad es semestral. Registra retenciones sufridas en casillero `609`. |
| **RIMPE – Negocio Popular** (Personas naturales con ingresos brutos hasta $\$20,000$) | **No presentan** Formulario 104 por su actividad RIMPE | **No** | Inactivo por actividades exclusivas de negocio popular. | **1. Regla general:** Emiten Notas de Venta sin desglose de IVA (tarifa $0\%$ legal); no declaran 104.<br>**2. Excepción Híbrida:** Si ejercen actividades excluidas del RIMPE (ej. servicios profesionales, arriendos), presentan 104 exclusivamente por esas operaciones excluidas.<br>**3. Error XML:** Si facturan IVA por error, se activa la obligación de declarar 104 para liquidar el impuesto cobrado. |

---

## 2. Anatomía Contable de los Comprobantes Electrónicos (XML Emitidos y Recibidos)

Para elaborar el Formulario 104, se debe auditar e interpretar con exactitud la información contenida en las etiquetas de los comprobantes electrónicos autorizados por el SRI:

### 2.1 Facturas Electrónicas (`codDoc = 01`)

* `<fechaEmision>`: Determina el período fiscal (mes y año) de la declaración bajo el principio de devengo.
* `<totalSinImpuestos>` y `<totalDescuento>`: Reflejan el subtotal global antes de impuestos y los descuentos concedidos en la transacción.
* `<totalConImpuestos>`: Bloque iterativo que desagrega las bases por impuesto y tarifa. Se filtran aquellos con `<codigo>2</codigo>` para obtener la `<baseImponible>`, la `<tarifa>` y el `<valor>` del IVA.
* `<pagos>`: Permite clasificar la venta entre operaciones de contado (`<formaPago>01</formaPago>` sin utilización del sistema financiero o plazo igual a cero) y operaciones a crédito (plazo mayor a cero con unidad de tiempo en días o meses), dato requerido para los casilleros `480` y `481`.

### 2.2 Liquidaciones de Compra de Bienes y Prestación de Servicios (`codDoc = 03`)

Son emitidas por el propio contribuyente al adquirir bienes o servicios de personas naturales no obligadas a llevar contabilidad ni inscritas en el RUC:

* **Tratamiento de Compras:** La base imponible y el impuesto se registran como compras del período en los casilleros `500` y `520` (o `507` si la operación fuere tarifa $0\%$).
* **Retención en la Fuente del $100\%$:** El contribuyente actúa obligatoriamente como agente de retención del $100\%$ del IVA liquidado, emitiendo de forma simultánea un comprobante de retención que se declarará en el casillero `731`.

### 2.3 Notas de Crédito (`codDoc = 04`) y Notas de Débito (`codDoc = 05`)

* **Notas de Crédito (`04`):** Nunca se restan de los casilleros de valor bruto (`401`, `500`, `425`, `540`, etc.); reducen exclusivamente los casilleros de **valor neto** (`411`, `510`, `435`, `550`, etc.) y descuentan el impuesto generado en ventas (`421`, `445`) o el IVA soportado en compras (`520`, `560`).
* **Notas de Débito (`05`):** Representan aumentos de valor (intereses de mora comercial o gastos adicionales); se suman de forma directa tanto en las columnas de valor bruto como en las columnas de valor neto del mes en que fueron emitidas o recibidas.

### 2.4 Comprobantes de Retención (`codDoc = 07`): Retenciones Recibidas vs. Emitidas

Tanto en versión `1.0.0` como en versión `2.0.0` (con contenedor `<docsSustento>`), se diferencia el rol tributario:

1. **Retenciones Recibidas (Clientes efectúan la retención):** Comprobantes emitidos por clientes donde el contribuyente figura como sujeto retenido. Los valores retenidos por concepto de IVA (`<codigo>2</codigo>`) constituyen crédito tributario líquido en el **casillero `609`** (en el formulario vigente).
2. **Retenciones Emitidas (Contribuyente actúa como Agente de Retención):** Comprobantes emitidos por el contribuyente a sus proveedores. Se desglosan por alícuota en la Sección 700 (**casilleros `721` al `731`**: $10\%$, $20\%$, $30\%$, $50\%$, $70\%$ y $100\%$) y se totalizan en el **casillero `799`**.

### 2.5 Compras a Contribuyentes RIMPE Negocio Popular (Notas de Venta - `codDoc = 02`)

* **Comprobante Recibido (`codDoc = 02`):** Los contribuyentes de Negocio Popular emiten notas de venta autorizadas sin desglose de IVA (tarifa $= 0\%$ o valor IVA $= 0.00$).
* **Mapeo en Formulario 104 (`508` / `518`):** En la declaración del adquirente, el valor total neto de la nota de venta recibida debe consolidarse exclusivamente en los **Casilleros `508` (Bruto) y `518` (Neto)** (Adquisiciones a contribuyentes RISE / RIMPE Negocio Popular). Nunca deben mezclarse con adquisiciones no objeto (`531`/`532`) o exentas (`541`/`542`).
* **Efecto Tributario:** Estas compras **no generan crédito tributario de IVA** ni causan retención en la fuente de IVA por parte del comprador.

---

## 3. Guía Detallada de Construcción por Sección y Casillero Vigente con Escenarios Prácticos

### 3.1 Sección 400: Resumen de Ventas y Otras Operaciones del Período

| Casillero | Concepto Oficial SRI (Formulario Vigente) | Tipo de Origen | Regla Contable y Extracción XML |
| :--- | :--- | :--- | :--- |
| **401** | Ventas locales (excluidos activos fijos) gravadas tarifa diferente de $0\%$ general (Valor Bruto) | Automático XML | Suma de `baseImponible` de Facturas (`01`) y ND (`05`) emitidas con tarifa $> 0\%$ general ($15\%$, $12\%$, $8\%$, $13\%$, $14\%$). |
| **411** | Ventas locales gravadas tarifa diferente de $0\%$ general (Valor Neto) | Fórmula Contable | Casillero `401` menos `baseImponible` de Notas de Crédito (`04`) emitidas con tarifa $> 0\%$ general. |
| **402 / 412** | Ventas de activos fijos gravadas tarifa diferente de $0\%$ (Bruto / Neto) | Abierto a Criterio Contable | Reclasificación del contador de facturas emitidas por enajenación de bienes de uso institucional. |
| **403 / 413** | Ventas locales gravadas $0\%$ que no dan derecho a crédito tributario (Bruto / Neto) | Abierto a Criterio Contable | Facturas emitidas con tarifa $0\%$ cuya actividad económica no otorga derecho a crédito tributario. |
| **404 / 414** | Ventas de activos fijos y otros gravados tarifa $0\%$ sin derecho a crédito (Bruto / Neto) | Abierto a Criterio Contable | Facturas emitidas tarifa $0\%$ de activos fijos u operaciones sin derecho a crédito tributario. |
| **405 / 415** | Ventas locales gravadas tarifa $0\%$ que dan derecho a crédito tributario (Bruto / Neto) | Abierto a Criterio Contable | Facturas emitidas tarifa $0\%$ amparadas legalmente con derecho a crédito tributario (Art. 65 LRTI). |
| **406 / 416** | Transferencias de bienes o servicios gravados $0\%$ con derecho (casos especiales / paquetes) | Abierto a Criterio Contable | Operaciones específicas definidas en la guía del SRI que integran el numerador del factor `563`. |
| **407 / 417** | Exportaciones de bienes (Bruto / Neto) | Abierto a Criterio Contable | Facturas de exportación vinculadas y conciliadas con la Declaración Aduanera de Exportación (DAE). |
| **408 / 418** | Exportaciones de servicios (Bruto / Neto) | Abierto a Criterio Contable | Facturación de servicios prestados y aprovechados íntegramente en el exterior. |
| **425 / 435** | Ventas locales gravadas tarifa $5\%$ materiales de construcción (Bruto / Neto) | Automático XML (Vigencia $\ge$ abr-2024) | Suma de `baseImponible` en comprobantes emitidos con `codigoPorcentaje = 5` (menos NC en `435`). |
| **409** | Total Ventas y Otras Operaciones (Valor Bruto) | Fórmula Contable | `401 + 402 + 403 + 404 + 405 + 406 + 407 + 408 + 425 + 431` |
| **419** | Total Ventas y Otras Operaciones (Valor Neto) | Fórmula Contable | `411 + 412 + 413 + 414 + 415 + 416 + 417 + 418 + 435 + 441` |
| **421** | Impuesto generado en ventas gravadas tarifa diferente de $0\%$ general | Automático XML / Fórmula | Suma de valor de IVA en facturas/ND menos valor de IVA en Notas de Crédito de ventas tarifa general. |
| **422** | Impuesto generado en ventas de activos fijos gravadas | Fórmula Contable | Casillero `412` multiplicado por la tarifa de IVA aplicada en la venta del activo fijo. |
| **445** | Impuesto generado en ventas gravadas tarifa $5\%$ materiales de construcción | Automático XML / Fórmula | Suma de IVA facturado al $5\%$ (`codigoPorcentaje = 5`) menos IVA de sus Notas de Crédito emitidas. |
| **429** | Total Impuesto Generado en Ventas | Fórmula Contable | `421 + 422 + 445` (más casilleros adicionales `423`/`424` en caso de haberlos). |
| **431 / 441** | Transferencias No Objeto o Exentas de IVA (Bruto / Neto) | Automático XML | Suma de bases imponibles en comprobantes emitidos con `codigoPorcentaje` `6` o `7`. |
| **480 / 481** | Transferencias gravadas al contado / a crédito en el período | Automático XML / Criterio | Clasificación según forma de pago y plazos declarados en el bloque `pagos` de las facturas. |
| **482 - 485 / 499** | Impuesto a liquidar en este mes por ventas a crédito y Total impuesto liquidado (`499`) | Abierto a Criterio Contable | Diferimiento fiscal de IVA. Casillero `499` totaliza el impuesto liquidado del período (`499 = 429` si no hay diferimiento). |

#### Escenario Práctico 1: Ventas Mixtas, Tarifas Diferenciadas (15% y 5%) y Notas de Crédito

Consideremos una empresa comercializadora durante un período mensual vigente (posterior a abril de 2024) con los siguientes comprobantes emitidos en los XML del SRI:

* **Factura 001-001-00000101:** Mercadería con tarifa general del $15\%$ (`codigoPorcentaje = 4`). Base imponible: $\$3,000.00$; IVA: $\$450.00$.
* **Factura 001-001-00000102:** Mercadería con tarifa general del $15\%$ (`codigoPorcentaje = 4`). Base imponible: $\$2,000.00$; IVA: $\$300.00$.
* **Factura 001-001-00000103:** Materiales de construcción con tarifa diferenciada del $5\%$ (`codigoPorcentaje = 5`). Base imponible: $\$1,000.00$; IVA: $\$50.00$. Por vigencia posterior a abril de 2024, se mapea al bloque diferenciado `425`/`435`/`445`.
* **Nota de Crédito 001-001-00000015:** Devolución parcial sobre la factura 101 al $15\%$. Base imponible: $\$500.00$; IVA: $\$75.00$.
* **Facturas 104 y 105 (Tarifa $0\%$):** Bienes primarios gravados con $0\%$ amparados con derecho a crédito tributario. Base consolidada: $\$2,000.00$; IVA: $\$0.00$ (Casilleros `405` y `415`).
* **Factura 001-001-00000106:** Venta de una camioneta usada registrada en la cuenta contable de Activo Fijo de la empresa por $\$8,000.00 + \text{IVA } 15\%$ ($\$1,200.00$). El sistema extrae preliminarmente este XML en `401` por tener tarifa $15\%$; sin embargo, el contador público ejerce su criterio contable y reclasifica dicha base imponible y su impuesto a los casilleros `402` y `422`.

La liquidación técnica de la Sección 400 queda conformada de la siguiente manera:

* **Casillero `401` (Ventas Brutas Tarifa Diferente $0\%$ - General):** $\$3,000.00 + \$2,000.00 = \mathbf{\$5,000.00}$.
* **Casillero `425` (Ventas Brutas Tarifa $5\%$ Materiales de Construcción):** $\mathbf{\$1,000.00}$.
* **Casillero `411` (Ventas Netas Tarifa Diferente $0\%$ - General):** $\$5,000.00 - \$500.00 \text{ (Nota de Crédito)} = \mathbf{\$4,500.00}$.
* **Casillero `435` (Ventas Netas Tarifa $5\%$ Materiales de Construcción):** $\mathbf{\$1,000.00}$.
* **Casilleros `402` y `412` (Activos Fijos Gravados Bruto / Neto):** Reclasificación contable por $\mathbf{\$8,000.00}$ y $\mathbf{\$8,000.00}$.
* **Casilleros `405` y `415` (Ventas Tarifa $0\%$ con Crédito Bruto / Neto):** $\mathbf{\$2,000.00}$ y $\mathbf{\$2,000.00}$.
* **Casillero `409` (Total Ventas Brutas):** $\$5,000 \text{ (401)} + \$8,000 \text{ (402)} + \$2,000 \text{ (405)} + \$1,000 \text{ (425)} = \mathbf{\$16,000.00}$.
* **Casillero `419` (Total Ventas Netas):** $\$4,500 \text{ (411)} + \$8,000 \text{ (412)} + \$2,000 \text{ (415)} + \$1,000 \text{ (435)} = \mathbf{\$15,500.00}$.
* **Casillero `421` (Impuesto Generado Ventas Normales Tarifa General):** $(\$450.00 + \$300.00) - \$75.00 = \mathbf{\$675.00}$.
* **Casillero `445` (Impuesto Generado Ventas Tarifa $5\%$):** $\mathbf{\$50.00}$.
* **Casillero `422` (Impuesto Generado Activo Fijo):** $\mathbf{\$1,200.00}$.
* **Casillero `429` (Total Impuesto Generado en Ventas):** $\$675.00 \text{ (421)} + \$1,200.00 \text{ (422)} + \$50.00 \text{ (445)} = \mathbf{\$1,925.00}$.
* **Casillero `499` (Total Impuesto Liquidado en el Período):** Como no existe diferimiento por ventas a crédito (`480-485`), `499 = 429` $=\mathbf{\$1,925.00}$.

---

### 3.2 Sección 500: Resumen de Adquisiciones y Pagos y Factor de Proporcionalidad

| Casillero | Concepto Oficial SRI (Formulario Vigente) | Tipo de Origen | Regla Contable y Extracción XML |
| :--- | :--- | :--- | :--- |
| **500** | Adquisiciones locales gravadas tarifa diferente de $0\%$ general con crédito (Bruto) | Automático XML / Criterio | Compras recibidas tarifa $> 0\%$ general destinadas a la actividad ordinaria con derecho a crédito. |
| **510** | Adquisiciones locales gravadas tarifa diferente de $0\%$ general con crédito (Neto) | Fórmula Contable | Casillero `500` menos `baseImponible` de Notas de Crédito recibidas imputadas a compras con crédito. |
| **501 / 511** | Adquisiciones de activos fijos gravadas tarifa diferente de $0\%$ con crédito (Bruto / Neto) | Abierto a Criterio Contable | Facturas de proveedores clasificadas contablemente como propiedades, planta y equipo productivos. |
| **502 / 512** | Adquisiciones locales gravadas tarifa diferente de $0\%$ sin derecho a crédito (Bruto / Neto) | Abierto a Criterio Contable | Compras gravadas que no cumplen los requisitos de deducibilidad para crédito (gastos no deducibles). |
| **507 / 517** | Adquisiciones y pagos gravados con tarifa $0\%$ (Bruto / Neto) | Automático XML | Suma de bases imponibles en compras recibidas con `codigoPorcentaje` `0` (menos NC en el neto). |
| **508 / 518** | Adquisiciones a contribuyentes RISE / RIMPE Negocio Popular (Bruto / Neto) | Automático XML | Compras sustentadas en Notas de Venta (`codDoc 02`) emitidas por RIMPE Negocio Popular. |
| **531 / 532** | Adquisiciones locales No Objeto de IVA (Bruto / Neto) | Automático XML | Suma de bases imponibles en comprobantes de compras recibidos con `codigoPorcentaje = 6`. |
| **541 / 542** | Adquisiciones locales Exentas de IVA (Bruto / Neto) | Automático XML | Suma de bases imponibles en comprobantes de compras recibidos con `codigoPorcentaje = 7`. |
| **540 / 550 / 560** | Adquisiciones locales gravadas tarifa $5\%$ materiales de construcción (Bruto / Neto / IVA) | Automático XML (Vigencia $\ge$ feb-2025) | Bloque diferenciado para compras con tarifa $5\%$ (`codigoPorcentaje = 5`) y su IVA soportado. |
| **509 / 519** | Total Adquisiciones y Pagos (Bruto / Neto) | Fórmula Contable | Consolidación de todas las adquisiciones locales e importaciones del período. |
| **520** | Impuesto generado en compras locales con derecho a crédito tributario (general) | Automático XML / Fórmula | Suma de valor de IVA de facturas clasificadas en `510` menos IVA de sus Notas de Crédito. |
| **521** | Impuesto generado en compras de activos fijos con derecho | Fórmula Contable | Valor de IVA asociado a las compras de activos fijos clasificadas en `511`. |
| **522** | Impuesto generado en adquisiciones sin derecho a crédito | Automático XML / Fórmula | IVA soportado en compras sin derecho a crédito (se registra al gasto/costo, no como crédito tributario). |
| **523 - 526** | Impuesto generado en importaciones y adquisiciones especiales con derecho a crédito | Abierto a Criterio / Soporte | IVA pagado en importaciones de bienes/servicios y adquisiciones con derecho a crédito adicionales. |
| **529** | Total Impuesto Generado en Adquisiciones | Fórmula Contable | `520 + 521 + 522 + 523 + 524 + 525 + 526 + 560` (más casilleros sin derecho de importaciones). |
| **563** | Factor de proporcionalidad para crédito tributario | Fórmula Contable Oficial | $\dfrac{411 + 412 + 415 + 416 + 417 + 418}{419}$. Ratio acotado entre $0.000000$ y $1.000000$. |
| **564** | Crédito Tributario aplicable en este período por adquisiciones | Fórmula Contable Oficial | $(520 + 521 + 523 + 524 + 525 + 526) \times 563$ (más proporción aplicable del bloque $5\%$ `560` si corresponde). |

#### Escenario Práctico 2: Clasificación de Compras y Factor de Proporcionalidad Oficial

Los esquemas XML del SRI no informan el destino contable de una adquisición (si es mercadería deducible, activo fijo o consumo no deducible). En este escenario, el contador procesa el pool de facturas recibidas de proveedores del mes:

* **Facturas de Inventarios/Operación (Giro del Negocio):** Base imponible: $\$4,000.00$; IVA $15\%$: $\$600.00$.
* **Nota de Crédito Recibida de Proveedor:** Devolución de mercadería. Base imponible: $\$400.00$; IVA $15\%$: $\$60.00$.
* **Factura de Activo Fijo (Laptop de Oficina):** Factura recibida por $\$1,000.00 + \text{IVA } 15\%$ ($\$150.00$). El contador reclasifica este comprobante como Activo Fijo con derecho a crédito (`501`/`511`/`521`).
* **Factura de Gastos Personales / Consumo no Justificado:** Factura de restaurante por $\$200.00 + \text{IVA } 15\%$ ($\$30.00$). El contador determina que no cumple con el principio de causalidad con la actividad productiva; se clasifica como **Sin Derecho a Crédito Tributario** (`502`/`512`/`522`).
* **Facturas Recibidas Tarifa $0\%$:** Compras de insumos básicos y arriendos gravados al $0\%$ por $\$500.00$ (`507`/`517`).
* **Nota de Venta RIMPE Negocio Popular (`codDoc = 02`):** Compra de suministros menores por $\$150.00$ (`508`/`518`).

Resolución técnica de la Sección 500:

* **Casillero `500` (Bruto Compras con Crédito):** $\$4,000.00$. | **Casillero `510` (Neto):** $\$4,000.00 - \$400.00 = \mathbf{\$3,600.00}$.
* **Casillero `520` (IVA Compras con Crédito):** $\$600.00 - \$60.00 = \mathbf{\$540.00}$.
* **Casilleros `501` / `511` (Activos Fijos Bruto / Neto):** $\$1,000.00$. | **Casillero `521` (IVA Activo Fijo):** $\mathbf{\$150.00}$.
* **Casilleros `502` / `512` (Compras Sin Crédito Bruto / Neto):** $\$200.00$. | **Casillero `522` (IVA Sin Crédito):** $\mathbf{\$30.00}$ (se cargará al gasto deducible de Impuesto a la Renta).
* **Casilleros `507` / `517` (Compras Tarifa $0\%$):** $\$500.00$. | **Casilleros `508` / `518` (RIMPE Negocio Popular):** $\$150.00$.
* **Cálculo del Factor de Proporcionalidad (Casillero `563`):** Aplicando la fórmula oficial $\dfrac{411 + 412 + 415 + 416 + 417 + 418}{419}$. Asumiendo una empresa cuyas ventas netas con derecho a crédito suman $\$13,500.00$ (casilleros `411 + 412 + 415 + 416 + 417 + 418`) y su total de ventas netas (`419`) es de $\$15,000.00$ (debido a $\$1,500.00$ de ventas $0\%$ sin derecho en el casillero `413`):

$$\text{Factor } 563 = \frac{\$13,500.00}{\$15,000.00} = 0.900000$$

* **Cálculo del Crédito Tributario Aplicable (Casillero `564`):** Aplica la fórmula oficial $(520 + 521 + 523 + 524 + 525 + 526) \times 563$ (asumiendo $\$0.00$ en importaciones `523-526`):

$$\text{Casillero } 564 = (\$540.00 + \$150.00 + \$0.00) \times 0.900000 = \$690.00 \times 0.90 = \$621.00$$

Los $\$69.00$ restantes de IVA pagado en adquisiciones que no pueden utilizarse como crédito tributario debido a la proporción del $10\%$ de ventas tarifa $0\%$ sin derecho, deben enviarse contablemente como gasto deducible en la declaración de Impuesto a la Renta de conformidad con el Art. 66 de la LRTI.

---

### 3.3 Sección 600: Resumen Impositivo (Liquidación del IVA y Arrastre de Saldos)

| Casillero | Concepto Oficial SRI (Formulario Vigente) | Tipo de Origen | Regla Contable y Condición Lógica |
| :--- | :--- | :--- | :--- |
| **601** | Impuesto causado | Fórmula Contable Oficial | Diferencia positiva si el impuesto liquidado en ventas supera el crédito: $\max(0, 499 - 564)$. (Donde `499 = 429` si no hay diferimiento). |
| **602** | Crédito tributario aplicable en este período por adquisiciones | Fórmula Contable Oficial | Diferencia positiva si el crédito supera al impuesto liquidado: $\max(0, 564 - 499)$. |
| **603 / 604** | Compensaciones de IVA adicionales por ley / zonas especiales | Abierto a Criterio Contable | Compensaciones específicas habilitadas por normativa vigente según perfil del contribuyente. |
| **605** | Saldo crédito tributario mes anterior por adquisiciones | Abierto a Criterio Contable | Arrastre exacto del Casillero `615` de la declaración del mes anterior o saldo inicial auditado. |
| **606** | Saldo crédito tributario mes anterior por retenciones | Abierto a Criterio Contable | Arrastre exacto del Casillero `617` de la declaración del mes anterior o saldo inicial auditado. |
| **607** | Compensación de IVA por uso de medios electrónicos | Abierto a Criterio Contable | Compensación aplicable por operaciones pagadas con medios electrónicos autorizados (no retenciones). |
| **608** | (-) Ajuste por IVA devuelto o rechazado imputable a crédito | Abierto a Criterio Contable | Valores devueltos formalmente por el SRI o resoluciones de rechazo en reclamos tributarios. |
| **609** | (-) Retenciones en la fuente de IVA que le han sido efectuadas | Automático XML | Suma de valor de IVA en comprobantes de retención recibidos (`07`) en el período fiscal. |
| **610 - 614** | Ajustes especiales por IVA devuelto / rechazado de retenciones u otros | Abierto a Criterio Contable | Ajustes administrativos documentados en resoluciones del SRI. |
| **615** | Saldo crédito tributario para el próximo mes por adquisiciones | Fórmula Contable | Crédito remanente no consumido de adquisiciones: $\max(0, 602 + 605 - 499 - 608)$. |
| **617** | Saldo crédito tributario para el próximo mes por retenciones | Fórmula Contable | Retenciones acumuladas no compensadas: $\max(0, 606 + 609 - \text{remanente de impuesto debido})$. |
| **619** | Saldo crédito tributario por compensación en zonas afectadas | Abierto a Criterio Contable | Saldo de arrastre específico para contribuyentes de zonas afectadas (no es el subtotal a pagar). |
| **620** | Subtotal a pagar | Fórmula Contable | Saldo a favor del fisco tras aplicar adquisiciones, compensaciones y retenciones: $\max(0, 601 - 603 - 604 - 605 - 606 - 607 - 609 + 608 + \text{ajustes } 610\text{-}614)$. |
| **621** | IVA presuntivo por salas de juego y otros | Abierto a Criterio Contable | Liquidación especial para actividades con presunción legal de causación impositiva. |
| **699** | Total Impuesto a Pagar por Percepción | Fórmula Contable | Suma del subtotal a pagar y el IVA presuntivo: `620 + 621`. |

#### Escenario Práctico 3A: Liquidación con Impuesto a Pagar y Absorción Escalonada

Supongamos que en el período corriente una empresa presenta los siguientes valores consolidados (sin diferimiento de ventas a crédito, por lo que `499 = 429`, y sin compensaciones `603/604/607` ni ajustes `608/610-614`):

* **Total Impuesto Liquidado en Ventas (Casillero `499` / `429`):** $\$1,500.00$.
* **Crédito Tributario de Compras del Período (Casillero `564`):** $\$600.00$.
* **Saldo Crédito Adquisiciones Mes Anterior (Casillero `605`):** $\$200.00$ (trasladado del casillero `615` del mes previo).
* **Saldo Crédito Retenciones Mes Anterior (Casillero `606`):** $\$150.00$ (trasladado del casillero `617` del mes previo).
* **Retenciones de IVA Recibidas en el Mes (Casillero `609`):** $\$300.00$ (suma extraída de comprobantes electrónicos de retención recibidos).

El orden de absorción y cálculo estipulado por el SRI se ejecuta cronológica y matemáticamente así:

1. **Determinación del Impuesto Causado (Casillero `601`):** $\$1,500.00 \text{ (499)} - \$600.00 \text{ (564)} = \mathbf{\$900.00}$. (Casillero `602` $= \$0.00$).
2. **Compensación por Saldo Anterior de Adquisiciones (Casillero `605`):** El impuesto causado de $\$900.00$ absorbe los $\$200.00$ de adquisiciones anteriores. Saldo adeudado remanente: $\$700.00$. El saldo de adquisiciones para el próximo mes (Casillero `615`) queda en $\mathbf{\$0.00}$.
3. **Compensación por Retenciones Anteriores y del Período (Casilleros `606` y `609`):** El total de retenciones disponibles suma $\$450.00$ ($\$150.00$ previas en `606` $+ \$300.00$ del mes en `609`). Como el saldo adeudado es de $\$700.00$, se absorben íntegramente los $\$450.00$ de retenciones, reduciendo la obligación a pagar.
4. **Subtotal a Pagar (Casillero `620`) y Total Percepción (`699`):** $\$700.00 - \$450.00 = \mathbf{\$250.00}$.
5. **Saldos para el Próximo Mes (Casilleros `615` y `617`):** Ambos quedan en $\mathbf{\$0.00}$, dado que fueron consumidos en su totalidad contra el impuesto del período.

#### Escenario Práctico 3B: Liquidación con Crédito Tributario a Favor

En caso de que las compras superen a las ventas (por ejemplo, adquisición de inventarios para temporada):

* Impuesto Liquidado en Ventas (`499` / `429`): $\$800.00$ | Crédito en Adquisiciones (`564`): $\$1,200.00$.
* Saldo Anterior Adquisiciones (`605`): $\$100.00$ | Saldo Anterior Retenciones (`606`): $\$50.00$ | Retenciones del Mes (`609`): $\$70.00$.

Resultados de la liquidación:

* **Casillero `601` (Impuesto causado):** $\$0.00$. | **Casillero `602` (Crédito del mes):** $\$1,200 - \$800 = \mathbf{\$400.00}$.
* **Casillero `615` (Crédito Adquisiciones Próximo Mes):** $\$400.00 \text{ (mes actual)} + \$100.00 \text{ (mes anterior)} = \mathbf{\$500.00}$.
* **Casillero `617` (Crédito Retenciones Próximo Mes):** $\$50.00 + \$70.00 = \mathbf{\$120.00}$ intactos (no hubo impuesto que los absorbiera).
* **Casillero `620` / `699` (Impuesto a Pagar):** $\mathbf{\$0.00}$.

---

### 3.4 Secciones 700, 800 y 900: Agentes de Retención, Sustitutivas y Totales

| Casillero | Concepto Oficial SRI (Formulario Vigente) | Tipo de Origen | Regla Contable y Extracción XML |
| :--- | :--- | :--- | :--- |
| **721 - 731** | Retenciones de IVA efectuadas ($10\%$, $20\%$, $30\%$, $50\%$, $70\%$, $100\%$) | Automático XML | Suma de valor de IVA en comprobantes de retención emitidos por el contribuyente (`codDoc 07`). |
| **799** | Total Impuesto Retenido | Fórmula Contable | Suma de los casilleros `721 + 723 + 725 + 727 + 729 + 731`. |
| **800** | (-) Devolución / compensación de retenciones de IVA | Abierto a Criterio Contable | Valores compensados o devueltos imputables a retenciones efectuadas. |
| **801** | Total Retenciones a Pagar | Fórmula Contable Oficial | `801 = 799 - 800`. |
| **859** | Subtotal a Pagar (Consolidado Percepción + Retención) | Fórmula Contable Oficial | `859 = 699 + 801`. |
| **890** | Pago previo (en declaraciones sustitutivas) | Abierto a Criterio Contable | Monto efectivamente pagado en la declaración original que se sustituye. |
| **902** | Total Impuesto a Pagar | Fórmula Contable Oficial | $\max(0, 859 - 890)$. |
| **897 / 898** | Intereses por mora y Multas | Abierto a Criterio Contable | Cálculo conforme a la fecha de vencimiento según noveno dígito del RUC y tasas oficiales del BCE. |
| **999** | Total Pagado | Fórmula Contable Oficial | `902 + 897 + 898`. |

#### Escenario Práctico 4: Retenciones Emitidas en Comprobantes Electrónicos y Sustitutivas

Una sociedad calificada por el SRI como Agente de Retención emitió en el período tres comprobantes electrónicos de retención:

* **Retención 1 (Bienes Muebles):** Compra de suministros a persona jurídica. Base IVA: $\$600.00$. Retención $30\%$ (`codigoRetencion = 725`): $\mathbf{\$180.00} \rightarrow$ Casillero `725`.
* **Retención 2 (Servicios Profesionales):** Honorarios profesionales gravados a persona natural. Base IVA: $\$300.00$. Retención $70\%$ (`codigoRetencion = 729`): $\mathbf{\$210.00} \rightarrow$ Casillero `729`.
* **Retención 3 (Liquidación de Compra):** Prestación de servicios con liquidación de compra. Base IVA: $\$100.00$. Retención $100\%$ (`codigoRetencion = 731`): $\mathbf{\$100.00} \rightarrow$ Casillero `731`.

Consolidación impositiva:

* **Casillero `799` (Total Impuesto Retenido):** $\$180.00 + \$210.00 + \$100.00 = \mathbf{\$490.00}$.
* **Casillero `801` (Total Retenciones a Pagar):** $\$490.00 \text{ (799)} - \$0.00 \text{ (800)} = \mathbf{\$490.00}$.
* **Casillero `859` (Subtotal a Pagar Consolidado):** Si del Casillero `699` la empresa debía pagar $\$250.00$ de percepción, entonces: $\$250.00 \text{ (699)} + \$490.00 \text{ (801)} = \mathbf{\$740.00}$.
* **Declaración Sustitutiva:** Si esta declaración corresponde a una sustitutiva y en la original se cancelaron $\$500.00$, el contador digita $\$500.00$ en el **Casillero `890` (Pago Previo)**. Por ende, el impuesto neto a cancelar (**Casillero `902`**) será de: $\$740.00 \text{ (859)} - \$500.00 \text{ (890)} = \mathbf{\$240.00}$.

---

## 4. Catálogo Consolidado de Casilleros Abiertos a Criterio del Contador

La siguiente matriz recopila exhaustivamente aquellos casilleros que ningún motor automatizado puede derivar únicamente a partir de los XML del SRI. En **Autotributo**, estos campos **deben implementarse siempre como campos editables y confirmables por el contador, nunca como ceros automáticos silenciosos**:

| Casillero | Nombre Oficial SRI | ¿Por qué el XML no lo determina? | Soporte Contable y Documental a Revisar |
| :--- | :--- | :--- | :--- |
| **402 / 412 / 422** | Ventas de Activos Fijos Gravadas | El XML sólo tiene tarifa y base, no sabe si el bien vendido era un activo fijo o mercadería. | Kardex, Libro Mayor de Propiedades, Planta y Equipo y acta de baja o enajenación. |
| **403 / 413 vs. 405 / 415** | Ventas Tarifa $0\%$ Sin / Con Derecho a Crédito | El XML indica tarifa $0\%$, pero no define si la actividad económica da o no derecho a crédito tributario. | RUC del contribuyente, Art. 65 de la LRTI y giros comerciales autorizados con crédito. |
| **404 / 414** | Ventas de Activos Fijos y Otros Tarifa $0\%$ Sin Derecho | El XML no distingue enajenaciones de activos fijos exentos o $0\%$ sin derecho. | Libro Mayor de Activos Fijos y detalle de transferencias no generadoras de crédito. |
| **407 / 417** | Exportaciones de Bienes | La factura de exportación en XML debe correlacionarse obligatoriamente con el trámite aduanero. | Declaración Aduanera de Exportación (DAE) regularizada emitida por el SENAE y documento de embarque. |
| **408 / 418** | Exportaciones de Servicios | Se requiere constatar que el aprovechamiento económico del servicio se dé íntegramente en el exterior. | Contratos de prestación de servicios internacionales, facturas emitidas e ingresos de divisas bancarias. |
| **482 - 485 / 499** | Diferimiento de IVA en Ventas a Crédito | El XML registra el plazo pactado, pero la política de diferimiento requiere confirmación contable. | Cartera de cuentas por cobrar a crédito y control de vencimientos del período. |
| **501 / 511 / 521** | Adquisiciones de Activos Fijos Gravadas con Crédito | La factura del proveedor no distingue si la compra es inventario, gasto operacional o activo fijo. | Política contable de capitalización, órdenes de compra y asiento contable en cuentas del grupo de activos fijos. |
| **502 / 512 / 522** | Adquisiciones Locales Sin Derecho a Crédito | El XML contiene IVA válido, pero el gasto puede ser no deducible para la actividad generadora de renta. | Criterio de deducibilidad del Art. 10 y Art. 66 de la LRTI (gastos no relacionados con el giro del negocio). |
| **523 - 526** | Importaciones y Adquisiciones Especiales con Crédito | Requieren soporte aduanero (DAI / SENAE) y comprobantes de pago de tributos al comercio exterior. | Declaración Aduanera de Importación (DAI), liquidación aduanera y comprobante de pago SENAE. |
| **603 / 604 / 607** | Compensaciones de IVA (Ley / Medios Electrónicos) | Dependen de beneficios tributarios o conciliaciones bancarias no contenidas en XML estándar. | Estados de cuenta bancarios, reportes de adquirentes de tarjetas y normativa de compensación. |
| **605** | Saldo Crédito Adquisiciones Mes Anterior | Los comprobantes del mes actual no contienen información histórica de meses precedentes. | Formulario 104 del mes fiscal anterior presentado ante el SRI, verificando el Casillero `615`. |
| **606** | Saldo Crédito Retenciones Mes Anterior | Corresponde a saldos acumulados de períodos fiscales anteriores que no constan en los XML corrientes. | Formulario 104 del mes fiscal anterior presentado ante el SRI, verificando el Casillero `617`. |
| **608 / 610 - 614** | Ajuste por IVA Devuelto o Rechazado | Derivan de resoluciones administrativas emitidas por el SRI y no de comprobantes estándar. | Resoluciones administrativas de devolución de IVA o notas de crédito desmaterializadas del SRI. |
| **800** | Devolución / Compensación de Retenciones | Corresponde a resoluciones administrativas o compensaciones específicas sobre retenciones. | Resoluciones del SRI y auxiliares contables de retenciones por pagar. |
| **890** | Pago Previo en Declaraciones Sustitutivas | Aplica sólo en sustitutivas para acreditar el desembolso efectuado en la declaración original. | Comprobante de pago o débito bancario de la declaración original de IVA que se sustituye. |
| **897 / 898** | Intereses por Mora y Multas | Dependen de la fecha efectiva de presentación y no de la fecha de emisión de los comprobantes. | Calendario tributario del SRI según el noveno dígito del RUC y tablas de tasas de mora publicadas por el BCE. |

---

## 5. Arquitectura de Configuración de Reglas Versionadas y Vigencias para Autotributo

Para que el motor de cálculo y los agentes de IA de **Autotributo** liquiden cualquier período fiscal (corriente, histórico o sustitutivo) sin mezclar versiones del Formulario 104 ni aplicar tarifas fuera de vigencia, la lógica tributaria debe separarse estrictamente en **dos capas de configuración**:

1. **Catálogo de Reglas Versionadas y Vigencias por Período (`form_104_ruleset_versions`):** Define qué casilleros existen, qué tarifas y códigos XML (`<codigoPorcentaje>`, `<tarifa>`) son válidos en un rango de fechas, cómo se mapean a cada casillero y qué grafo de fórmulas relaciona los casilleros entre sí.
2. **Parámetros por Declaración y Contribuyente (`declaration_context_parameters`):** Define el perfil tributario del RUC, la periodicidad aplicable, los interruptores de comportamiento contable (ej. diferimiento de ventas a crédito, compensaciones, giro de construcción al $5\%$) y los valores confirmados por el contador en casilleros abiertos.

### 5.1 Ejes de Resolución del Motor de Cálculo

Antes de evaluar un solo casillero, el motor de **Autotributo** debe ejecutar el siguiente algoritmo de selección de reglas en 4 pasos:

1. **Determinación de la Ventana Fiscal (`period_window`):**
   * Si `filing_frequency == "MONTHLY"`, el universo de comprobantes XML abarca desde el día `01` hasta el último día del mes `YYYY-MM`.
   * Si `filing_frequency == "SEMIANNUAL"` (ej. RIMPE Emprendedor o contribuyentes exclusivos tarifa $0\%$ sin retenciones), el universo abarca `YYYY-01-01` a `YYYY-06-30` (Primer Semestre) o `YYYY-07-01` a `YYYY-12-31` (Segundo Semestre).
2. **Selección de Versión del Formulario y Vigencia de Tarifas (`ruleset_resolution`):**
   * Se selecciona el esquema estructural de casilleros según la versión del formulario aplicable al período (`V2025_02_CURRENT`, `V2024_04_5PCT_SALES`, `V2016_NAC_0210`, `LEGACY_PRE_2016`).
   * **Regla de Corte Temporal para Tarifa $5\%$ (`codigoPorcentaje = 5`):**
     * Si `period_date < "2024-04-01"`: la tarifa $5\%$ no existía.
     * Si `"2024-04-01" <= period_date < "2025-02-01"`: las **ventas** al $5\%$ se mapean al bloque diferenciado `425` (Bruto), `435` (Neto) y `445` (IVA); las **compras** al $5\%$ (si existieren) se agrupan en `500`/`510`/`520` mientras no esté habilitado el bloque `540`/`550`/`560` para ese período.
     * Si `period_date >= "2025-02-01"`: tanto las **ventas** al $5\%$ (`425`/`435`/`445`) como las **compras** al $5\%$ (`540`/`550`/`560`) operan en sus bloques diferenciados independientes.
3. **Aplicación Invariante de Reglas de Signo y Naturaleza Documental:**
   * **Facturas (`01`):** Suman en columna Bruta, columna Neta e IVA generado/soportado.
   * **Liquidaciones de Compra (`03`):** Suman en compras (`500`/`510`/`520` o `507`/`517`) y simultáneamente alimentan retención del $100\%$ en `731`.
   * **Notas de Crédito (`04`):** Nunca modifican la columna Bruta (`401`, `425`, `500`, `540`, etc.). Restan exclusivamente en la columna Neta (`411`, `435`, `510`, `550`, etc.) y en la columna de Impuesto (`421`, `445`, `520`, `560`).
   * **Notas de Débito (`05`):** Suman tanto en columna Bruta como en columna Neta e Impuesto.
   * **Notas de Venta RIMPE Negocio Popular (`02` recibidas):** Suman exclusivamente en `508` (Bruto) y `518` (Neto) con IVA $= 0.00$.
   * **Comprobantes de Retención (`07`):** Si el declarante es el sujeto retenido, suman en `609` (versión vigente) o `607` (versión pre-2016). Si el declarante es el agente emisor, suman en `721`–`731` según código de retención y se totalizan en `799`.
4. **Evaluación Topológica de Fórmulas y Validación de Campos Abiertos:**
   * Las fórmulas se evalúan respetando dependencias (Sección 400 $\rightarrow$ Sección 500 y Factor `563` $\rightarrow$ Sección 600 $\rightarrow$ Sección 700 $\rightarrow$ Secciones 800/900).
   * Ningún casillero marcado como `MANUAL_ACCOUNTANT` puede ser sobrescrito con `0.00` de forma tácita si no ha sido confirmado explícitamente por el contador (`confirmed_by_accountant: true`).

### 5.2 Esquema Estructurado de Reglas Versionadas (JSON de Referencia para IA)

El siguiente esquema JSON representa la estructura normativa que **Autotributo** debe utilizar para parametrizar las reglas por versión y vigencia:

```json
{
  "schema_version": "1.0.0",
  "form_code": "104",
  "authority": "SRI_ECUADOR",
  "base_resolution": "NAC-DGERCGC16-00000210",
  "rulesets": [
    {
      "ruleset_id": "FORM_104_V2025_02_CURRENT",
      "description": "Formulario 104 vigente post-reformas 2024 (ventas 5%) y 2025 (compras 5%)",
      "effective_from": "2025-02-01",
      "effective_to": null,
      "tax_rate_catalog": [
        { "codigo_porcentaje": "0", "rate": 0.00, "group": "ZERO_RATE" },
        { "codigo_porcentaje": "2", "rate": 12.00, "group": "GENERAL_NON_ZERO" },
        { "codigo_porcentaje": "3", "rate": 14.00, "group": "GENERAL_NON_ZERO" },
        { "codigo_porcentaje": "4", "rate": 15.00, "group": "GENERAL_NON_ZERO" },
        { "codigo_porcentaje": "5", "rate": 5.00, "group": "CONSTRUCTION_5PCT" },
        { "codigo_porcentaje": "6", "rate": 0.00, "group": "NO_OBJETO" },
        { "codigo_porcentaje": "7", "rate": 0.00, "group": "EXENTO" },
        { "codigo_porcentaje": "8", "rate": 8.00, "group": "GENERAL_NON_ZERO" },
        { "codigo_porcentaje": "10", "rate": 13.00, "group": "GENERAL_NON_ZERO" }
      ],
      "xml_routing_rules": {
        "sales_issued": [
          {
            "condition": "codDoc IN ('01','05') AND tax_group == 'GENERAL_NON_ZERO' AND !is_fixed_asset",
            "targets": { "gross": "401", "net": "411", "tax": "421" },
            "sign": 1
          },
          {
            "condition": "codDoc == '04' AND tax_group == 'GENERAL_NON_ZERO' AND !is_fixed_asset",
            "targets": { "gross": null, "net": "411", "tax": "421" },
            "sign": -1
          },
          {
            "condition": "codDoc IN ('01','05') AND tax_group == 'CONSTRUCTION_5PCT'",
            "targets": { "gross": "425", "net": "435", "tax": "445" },
            "sign": 1
          },
          {
            "condition": "codDoc == '04' AND tax_group == 'CONSTRUCTION_5PCT'",
            "targets": { "gross": null, "net": "435", "tax": "445" },
            "sign": -1
          },
          {
            "condition": "codDoc IN ('01','05') AND tax_group IN ('NO_OBJETO','EXENTO')",
            "targets": { "gross": "431", "net": "441", "tax": null },
            "sign": 1
          },
          {
            "condition": "codDoc == '04' AND tax_group IN ('NO_OBJETO','EXENTO')",
            "targets": { "gross": null, "net": "441", "tax": null },
            "sign": -1
          }
        ],
        "purchases_received": [
          {
            "condition": "codDoc IN ('01','03','05') AND tax_group == 'GENERAL_NON_ZERO' AND accounting_dest == 'CREDIT_ELIGIBLE'",
            "targets": { "gross": "500", "net": "510", "tax": "520" },
            "sign": 1
          },
          {
            "condition": "codDoc == '04' AND tax_group == 'GENERAL_NON_ZERO' AND accounting_dest == 'CREDIT_ELIGIBLE'",
            "targets": { "gross": null, "net": "510", "tax": "520" },
            "sign": -1
          },
          {
            "condition": "codDoc IN ('01','03','05') AND tax_group == 'CONSTRUCTION_5PCT'",
            "targets": { "gross": "540", "net": "550", "tax": "560" },
            "sign": 1
          },
          {
            "condition": "codDoc == '04' AND tax_group == 'CONSTRUCTION_5PCT'",
            "targets": { "gross": null, "net": "550", "tax": "560" },
            "sign": -1
          },
          {
            "condition": "codDoc IN ('01','03','05') AND tax_group == 'ZERO_RATE'",
            "targets": { "gross": "507", "net": "517", "tax": null },
            "sign": 1
          },
          {
            "condition": "codDoc == '02' AND supplier_regime == 'RIMPE_NEGOCIO_POPULAR'",
            "targets": { "gross": "508", "net": "518", "tax": null },
            "sign": 1
          },
          {
            "condition": "codDoc IN ('01','03','05') AND tax_group == 'NO_OBJETO'",
            "targets": { "gross": "531", "net": "532", "tax": null },
            "sign": 1
          },
          {
            "condition": "codDoc IN ('01','03','05') AND tax_group == 'EXENTO'",
            "targets": { "gross": "541", "net": "542", "tax": null },
            "sign": 1
          }
        ],
        "withholdings": {
          "received_iva_target": "609",
          "issued_iva_targets_by_code": {
            "721": "721",
            "723": "723",
            "725": "725",
            "727": "727",
            "729": "729",
            "731": "731"
          },
          "liquidacion_compra_auto_100pct_target": "731"
        }
      },
      "formulas": {
        "409": "401 + 402 + 403 + 404 + 405 + 406 + 407 + 408 + 425 + 431",
        "419": "411 + 412 + 413 + 414 + 415 + 416 + 417 + 418 + 435 + 441",
        "429": "421 + 422 + 445",
        "499": "IF(defer_credit_sales_vat, 482 + 483 + 484 + 485, 429)",
        "529": "520 + 521 + 522 + 523 + 524 + 525 + 526 + 560",
        "563": "IF(419 > 0, ROUND((411 + 412 + 415 + 416 + 417 + 418) / 419, 6), 0)",
        "564": "ROUND((520 + 521 + 523 + 524 + 525 + 526) * 563, 2)",
        "601": "MAX(0, 499 - 564)",
        "602": "MAX(0, 564 - 499)",
        "615": "MAX(0, 602 + 605 - 499 - 608)",
        "617": "MAX(0, 606 + 609 - MAX(0, 601 - 603 - 604 - 605 - 607 + 608))",
        "620": "MAX(0, 601 - 603 - 604 - 605 - 606 - 607 - 609 + 608 + 610 + 611 + 612 + 613 + 614)",
        "699": "620 + 621",
        "799": "721 + 723 + 725 + 727 + 729 + 731",
        "801": "799 - 800",
        "859": "699 + 801",
        "902": "MAX(0, 859 - 890)",
        "999": "902 + 897 + 898"
      },
      "accountant_editable_fields": [
        "402", "412", "422", "403", "413", "404", "414", "405", "415",
        "406", "416", "407", "417", "408", "418", "482", "483", "484", "485",
        "501", "511", "521", "502", "512", "522", "523", "524", "525", "526",
        "603", "604", "605", "606", "607", "608", "610", "611", "612", "613",
        "614", "619", "621", "800", "890", "897", "898"
      ]
    },
    {
      "ruleset_id": "FORM_104_V2024_04_TO_2025_01",
      "description": "Período transitorio con bloque de ventas al 5% (425/435/445) vigente desde abril-2024, previo al bloque de compras al 5% de febrero-2025",
      "effective_from": "2024-04-01",
      "effective_to": "2025-01-31",
      "inherits_from": "FORM_104_V2025_02_CURRENT",
      "overrides": {
        "purchases_5pct_routing": {
          "condition": "tax_group == 'CONSTRUCTION_5PCT'",
          "targets": { "gross": "500", "net": "510", "tax": "520" }
        },
        "disabled_fields": ["540", "550", "560"]
      }
    },
    {
      "ruleset_id": "FORM_104_V2016_NAC_0210_PRE_5PCT",
      "description": "Estructura NAC-DGERCGC16-00000210 vigente hasta marzo-2024 (sin bloques diferenciados de 5%)",
      "effective_from": "2016-06-01",
      "effective_to": "2024-03-31",
      "inherits_from": "FORM_104_V2025_02_CURRENT",
      "overrides": {
        "disabled_fields": ["425", "435", "445", "540", "550", "560"],
        "formulas": {
          "409": "401 + 402 + 403 + 404 + 405 + 406 + 407 + 408 + 431",
          "419": "411 + 412 + 413 + 414 + 415 + 416 + 417 + 418 + 441",
          "429": "421 + 422",
          "529": "520 + 521 + 522 + 523 + 524 + 525 + 526"
        }
      }
    }
  ]
}
```

### 5.3 Esquema de Parámetros por Declaración y Contribuyente (JSON de Contexto)

Cada instancia de liquidación en **Autotributo** debe recibir un objeto de contexto del contribuyente y del período fiscal antes de ejecutar el motor:

```json
{
  "taxpayer_profile": {
    "ruc": "1790012345001",
    "taxpayer_type": "JURIDICA",
    "tax_regime": "REGIMEN_GENERAL",
    "accounting_obliged": true,
    "is_withholding_agent": true,
    "trades_construction_materials_5pct": true
  },
  "declaration_context": {
    "period_year": 2025,
    "period_month": 3,
    "filing_frequency": "MONTHLY",
    "declaration_type": "ORIGINAL",
    "ruleset_id": "FORM_104_V2025_02_CURRENT",
    "defer_credit_sales_vat": false,
    "has_special_compensations_603_604": false,
    "has_vat_adjustments_610_614": false
  },
  "accountant_confirmed_inputs": {
    "605_prev_credit_purchases": { "value": 200.00, "confirmed": true, "source": "F104_2025_02_C615" },
    "606_prev_credit_withholdings": { "value": 150.00, "confirmed": true, "source": "F104_2025_02_C617" },
    "890_previous_payment": { "value": 0.00, "confirmed": true, "source": "ORIGINAL_FILING" },
    "897_interest": { "value": 0.00, "confirmed": true },
    "898_penalty": { "value": 0.00, "confirmed": true }
  }
}
```

### 5.4 Criterios Contables Invariantes y Checklist de Validación Pre-Cálculo

Independientemente de la versión seleccionada en el catálogo anterior, el motor de **Autotributo** y el contador responsable deben garantizar los siguientes invariantes:

1. **Invariante de Notas de Crédito (`04`):** Nunca restan de valores brutos (`401`, `425`, `500`, `540`); reducen únicamente netos (`411`, `435`, `510`, `550`) e IVA (`421`, `445`, `520`, `560`).
2. **Invariante de Notas de Débito (`05`):** Suman en bruto, neto e IVA del período.
3. **Invariante de Liquidaciones de Compra (`03`):** Alimentan adquisiciones locales (`500`/`510`/`520` o `507`/`517`) y obligan la retención del $100\%$ en el casillero `731`.
4. **Invariante de Retenciones (`07`):** Retenciones recibidas (crédito a favor) van a `609` en el esquema vigente; retenciones practicadas van desglosadas por tarifa a `721`–`731` y totalizadas en `799`.
5. **Invariante de Códigos `6` y `7`:** Alimentan `431`/`441` en ventas y `531`/`532` (No Objeto) y `541`/`542` (Exentas) en compras; nunca se clasifican como RIMPE (`508`/`518`).
6. **Confirmación de Campos Abiertos:** Antes de emitir la liquidación final, la interfaz debe exigir confirmación explícita sobre:
   * Versión del formulario activa (`609`/`620` vigente vs. histórica).
   * Existencia de diferimiento de IVA en ventas a crédito (bloque `480`–`485` y casillero `499` vs. `429`).
   * Existencia de compensaciones (`603`/`604`) o ajustes administrativos (`610`–`614`) en la fórmula del casillero `620`.
   * Activación o confirmación en cero de los bloques de materiales de construcción al $5\%$ (`425`/`435`/`445` y `540`/`550`/`560`).