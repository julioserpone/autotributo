# Manual Técnico Contable: Construcción y Liquidación del Formulario 104 (IVA) del SRI a partir de Comprobantes Electrónicos (XML)

Guía operativa, tributaria y procedimental para Contadores Públicos Autorizados (CPA), auditores fiscales y motores de automatización contable (**Autotributo**) sobre el procesamiento de comprobantes electrónicos autorizados por el SRI, determinación de bases imponibles brutas y netas, factor de proporcionalidad, liquidación impositiva y conciliación de casilleros de criterio contable.

---

## 1. Base Legal y Criterios Contables Generales (NAC-DGERCGC16-00000210)

### 1.1 Fundamento Normativo, Periodicidad y Principio de Devengo

La Resolución N° **NAC-DGERCGC16-00000210** emitida por el Servicio de Rentas Internas (SRI) establece las directrices reglamentarias para la declaración y pago del Impuesto al Valor Agregado (IVA) mediante el **Formulario 104**. Desde el punto de vista contable y tributario, la declaración puede presentarse bajo dos modalidades de periodicidad:

* **Declaración Mensual:** Obligatoria para personas naturales obligadas a llevar contabilidad y sociedades que comercialicen bienes o presten servicios gravados con tarifa diferente de $0\%$, así como para sujetos pasivos que actúen como agentes de retención de IVA.
* **Declaración Semestral:** Aplicable a contribuyentes cuyas transferencias de bienes o prestaciones de servicios estén exclusivamente gravadas con tarifa $0\%$ o no se encuentren sujetas al impuesto, salvo que exista la obligación de actuar como agente de retención, en cuyo caso deben declarar mensualmente. También aplica por defecto a los contribuyentes sujetos al Régimen RIMPE – Emprendedor.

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

La siguiente tabla resume las equivalencias oficiales de las tarifas de IVA del SRI y su consolidación en el Formulario 104:

| Código SRI | Tarifa Legal | Concepto y Base Normativa | Tratamiento en Formulario 104 |
| :--- | :--- | :--- | :--- |
| **0** | $0\%$ | Transferencias gravadas con tarifa $0\%$ (bienes de primera necesidad, insumos agrícolas, etc.) | Ventas: Casilleros `403`/`413` o `404`/`414` según derecho a crédito. Compras: Casilleros `507`/`517`. |
| **2** | $12\%$ | Tarifa general histórica (vigente hasta el 31 de marzo de 2024) | Se agrupa en casilleros de tarifa diferente de $0\%$ (`401`/`411`/`421` en ventas; `500`/`510`/`520` en compras). |
| **3** | $14\%$ | Tarifa temporal histórica (Ley de Solidaridad de 2016) | Se agrupa en casilleros de tarifa diferente de $0\%$. |
| **4** | $15\%$ | Tarifa general vigente desde el 1 de abril de 2024 | Se agrupa en casilleros de tarifa diferente de $0\%$ (`401`/`411`/`421` en ventas; `500`/`510`/`520` en compras). |
| **5** | $5\%$ | Tarifa reducida para materiales de construcción (Ley de Eficiencia Económica) | Se agrupa en casilleros de tarifa diferente de $0\%$ (`401`/`411`/`421` en ventas; `500`/`510`/`520` en compras). |
| **6** | No Objeto | Operaciones que no configuran el hecho generador del impuesto | Ventas: Casilleros `431`/`441`. Compras: Casilleros `508`/`518`. |
| **7** | Exento | Operaciones exentas expresamente por la Ley de Régimen Tributario Interno | Ventas: Casilleros `431`/`441`. Compras: Casilleros `508`/`518`. |
| **8** | $8\%$ | Tarifa reducida en feriados para el sector turístico registrado | Se agrupa en casilleros de tarifa diferente de $0\%$ (`401`/`411`/`421` en ventas; `500`/`510`/`520` en compras). |
| **10** | $13\%$ | Tarifa base fijada por el Ejecutivo sujeta a modificación | Se agrupa en casilleros de tarifa diferente de $0\%$. |

### 1.3 Matriz de Decisión por Tipo de Contribuyente y Régimen Tributario (Reglas para Agentes de IA)

Desde la unificación del Formulario 104 en línea del SRI (que absorbió formalmente al antiguo Formulario 104A para personas no obligadas a llevar contabilidad), la **estructura de casilleros del Formulario 104 es única**. No obstante, las **reglas de obligatoriedad, periodicidad de presentación, habilitación de bloques y tratamiento de comprobantes XML varían sustancialmente** según el perfil tributario del contribuyente. Para un motor de cálculo o agente de IA, es imperativo clasificar el RUC del declarante antes de procesar el pool de comprobantes electrónicos:

| Perfil y Régimen del Contribuyente | Periodicidad | Contabilidad | Bloques Habilitados en Formulario 104 | Reglas de Negocio para el Agente / Motor de IA |
| :--- | :--- | :--- | :--- | :--- |
| **Sociedades** (Personas Jurídicas - Régimen General / RIMPE Emprendedor) | Mensual obligatoria (Rég. General) o Semestral / Mensual opcional (RIMPE Emprendedor) | **Sí** (Siempre obligadas) | Todos los bloques activos: Ventas (`400`), Adquisiciones (`500`), Resumen Impositivo (`600`) y Retenciones efectuadas (`700`). | Procesa facturas emitidas y recibidas. Aplica retenciones en Sección `700` si ostenta designación como agente de retención o emite Liquidaciones de Compra (`03`). En RIMPE semestral agrupa comprobantes en bloques semestrales (Ene-Jun / Jul-Dic). |
| **Personas Naturales Obligadas a Llevar Contabilidad** (Rég. General / RIMPE) | Mensual (ventas $> 0\%$ o agente de retención) o Semestral ($100\%$ ventas $0\%$ y no retiene) | **Sí** | Estructura completa idéntica a sociedades (Secciones `400`, `500`, `600` y Sección `700` si aplica retención). | Mapeo integral de activos fijos (`402`, `501`), proporcionalidad y arrastres contables auditados de casilleros `615` y `617`. |
| **Personas Naturales NO Obligadas a Llevar Contabilidad** (Régimen General) | Mensual (ventas $> 0\%$) o Semestral (solo ventas $0\%$) | **No** | Vista simplificada en SRI en línea: Secciones `400`, `500` y `600`. Sección `700` oculta salvo emisión de Liquidación (`03`) o exterior. | El crédito tributario (`500`/`510` vs `502`/`512`) se restringe rígidamente a adquisiciones con causalidad directa en la actividad del RUC (excluye gastos personales como alimentación, vestimenta o salud no conexos). |
| **RIMPE – Emprendedor** (Ingresos brutos anuales de $\$20,000.01$ a $\$300,000$) | Semestral por defecto (Julio y Enero) u opción voluntaria Mensual | Según su condición jurídica (sociedades sí, personas naturales según volumen) | Secciones `400`, `500` y `600` activas. Sección `700` solo si emite Liquidaciones de Compra (no son agentes de retención generales). | Emiten facturas desglosando IVA ($15\%$, $5\%$, etc.). **Alerta de ventana temporal:** El motor debe consolidar XMLs de los 6 meses del semestre cuando la periodicidad es semestral. Registra retenciones sufridas en casillero `607`. |
| **RIMPE – Negocio Popular** (Personas naturales con ingresos brutos hasta $\$20,000$) | **No presentan** Formulario 104 por su actividad RIMPE | **No** | Inactivo por actividades exclusivas de negocio popular. | **1. Regla general:** Emiten Notas de Venta sin desglose de IVA (tarifa $0\%$ legal); no declaran 104.<br>**2. Excepción Híbrida:** Si ejercen actividades excluidas del RIMPE (ej. servicios profesionales, arriendos), presentan 104 exclusivamente por esas operaciones excluidas.<br>**3. Error XML:** Si facturan IVA por error, se activa la obligación de declarar 104 para liquidar el impuesto cobrado. |

---

## 2. Anatomía Contable de los Comprobantes Electrónicos (XML Emitidos y Recibidos)

Para elaborar el Formulario 104, se debe auditar e interpretar con exactitud la información contenida en las etiquetas de los comprobantes electrónicos autorizados por el SRI. A continuación se detalla la estructura operativa de cada uno de los tipos de XML reglamentarios:

### 2.1 Facturas Electrónicas (`codDoc = 01`)

Constituyen el comprobante principal de transferencias de bienes o prestación de servicios. Se extraen los siguientes campos fundamentales:

* `<fechaEmision>`: Determina el período fiscal (mes y año) de la declaración bajo el principio de devengo.
* `<totalSinImpuestos>` y `<totalDescuento>`: Reflejan el subtotal global antes de impuestos y los descuentos concedidos en la transacción.
* `<totalConImpuestos>`: Bloque iterativo que desagrega las bases por impuesto y tarifa. Se filtran aquellos con `<codigo>2</codigo>` para obtener la `<baseImponible>`, la `<tarifa>` y el `<valor>` del IVA.
* `<pagos>`: Permite clasificar la venta entre operaciones de contado (`<formaPago>01</formaPago>` sin utilización del sistema financiero o plazo igual a cero) y operaciones a crédito (plazo mayor a cero con unidad de tiempo en días o meses), dato requerido para los casilleros `480` y `481`.

### 2.2 Liquidaciones de Compra de Bienes y Prestación de Servicios (`codDoc = 03`)

Son emitidas por el propio contribuyente al adquirir bienes o servicios de personas naturales no obligadas a llevar contabilidad ni inscritas en el RUC (por ejemplo, trabajadores agrícolas ocasionales o artesanos de subsistencia). Desde la óptica contable del Formulario 104:

* **Tratamiento de Compras:** La base imponible y el impuesto se registran como compras del período en los casilleros `500` y `520` (o `507` si la operación fuere tarifa $0\%$).
* **Retención en la Fuente del $100\%$:** El contribuyente actúa obligatoriamente como agente de retención del $100\%$ del IVA liquidado, emitiendo de forma simultánea un comprobante de retención que se declarará en el casillero `731`.

### 2.3 Notas de Crédito (`codDoc = 04`) y Notas de Débito (`codDoc = 05`)

Las **Notas de Crédito** modifican comprobantes previamente autorizados por anulaciones, devoluciones o descuentos posteriores. En la estructura del Formulario 104 **nunca se restan de los casilleros de valor bruto** (`401`, `500`, etc.), sino que reducen exclusivamente los casilleros de **valor neto** (`411`, `510`, etc.) y descuentan el impuesto generado en ventas (casillero `421`) o el IVA soportado en compras (casillero `520`). 

Por su parte, las **Notas de Débito** representan aumentos de valor (por ejemplo, cobro de intereses de mora comercial o gastos adicionales); se suman de forma directa tanto en las columnas de valor bruto como en las columnas de valor neto del mes en que fueron emitidas o recibidas.

### 2.4 Comprobantes de Retención (`codDoc = 07`): Retenciones Recibidas vs. Emitidas

En comprobantes de retención, tanto en versión `1.0.0` como en versión `2.0.0` (con contenedor `<docsSustento>`), se debe diferenciar con rigor el rol tributario:

1. **Retenciones Recibidas (Clientes efectúan la retención):** Comprobantes emitidos por clientes donde el contribuyente figura como sujeto retenido. Los valores retenidos por concepto de IVA (`<codigo>2</codigo>`) constituyen un **crédito tributario líquido e inmediato** a favor del contribuyente, consolidándose en el casillero `607`.
2. **Retenciones Emitidas (Contribuyente actúa como Agente de Retención):** Comprobantes emitidos por el contribuyente a sus proveedores. Representan **obligaciones tributarias directas por pagar al fisco**, las cuales se desglosan por alícuota en la Sección 700 (casilleros `721` al `731`: $10\%$, $20\%$, $30\%$, $50\%$, $70\%$ y $100\%$) y se totalizan en el casillero `799`.

### 2.5 Tratamiento Especial de Compras a Contribuyentes RIMPE Negocio Popular (Notas de Venta - `codDoc = 02`)

Cuando el sujeto pasivo que elabora el Formulario 104 adquiere bienes o contrata servicios con proveedores catalogados como RIMPE Negocio Popular, el tratamiento contable y la extracción de datos presentan particularidades críticas:

* **Comprobante Recibido (Nota de Venta - `codDoc = 02`):** Los contribuyentes de Negocio Popular emiten notas de venta autorizadas en las cuales el importe total de la operación no contiene desglose de IVA (tarifa $= 0\%$ o valor IVA $= 0.00$ por disposición expresa de la LRTI).
* **Mapeo en Formulario 104 (Casillero `508` / `518`):** En la declaración del adquirente, el valor total neto de la nota de venta recibida debe consolidarse en los **Casilleros `508` (Bruto) y `518` (Neto)**, correspondientes a adquisiciones exentas, no objeto y compras a contribuyentes RIMPE Negocio Popular.
* **Efecto Tributario:** Estas compras **no generan crédito tributario de IVA** ni causan retención en la fuente de IVA por parte del comprador, dado que el impuesto no fue trasladado ni devengado en la transacción (salvo retenciones aplicables por emisores de tarjetas de crédito o débito).

---

## 3. Guía Detallada de Construcción por Sección y Casillero con Escenarios Prácticos

En esta sección se analiza cada segmento del Formulario 104 mediante tablas de mapeo y se desarrollan escenarios numéricos integrales paso a paso a partir de datos extraídos directamente de comprobantes electrónicos XML.

### 3.1 Sección 400: Resumen de Ventas y Otras Operaciones del Período

| Casillero | Concepto Oficial SRI | Tipo de Origen | Regla Contable y Extracción XML |
| :--- | :--- | :--- | :--- |
| **401** | Ventas locales (excluidos activos fijos) gravadas tarifa diferente de $0\%$ (Valor Bruto) | Automático XML | Suma de `baseImponible` de Facturas (`01`) y ND (`05`) emitidas con tarifa $> 0\%$ (excluyendo activos fijos). |
| **411** | Ventas locales gravadas tarifa diferente de $0\%$ (Valor Neto) | Fórmula Contable | Casillero `401` menos `baseImponible` de Notas de Crédito (`04`) emitidas con tarifa $> 0\%$ en el mes. |
| **402 / 412** | Ventas de activos fijos gravadas tarifa diferente de $0\%$ (Bruto / Neto) | Abierto a Criterio Contable | Reclasificación del contador de facturas emitidas por enajenación de bienes de uso institucional. |
| **403 / 413** | Ventas locales gravadas $0\%$ sin derecho a crédito tributario (Bruto / Neto) | Abierto a Criterio Contable | Facturas emitidas con tarifa $0\%$ cuya actividad económica no otorga derecho a crédito tributario. |
| **404 / 414** | Ventas locales gravadas $0\%$ con derecho a crédito tributario (Bruto / Neto) | Abierto a Criterio Contable | Facturas emitidas tarifa $0\%$ amparadas legalmente con derecho a crédito tributario. |
| **405 / 415** | Exportaciones de bienes (Bruto / Neto) | Abierto a Criterio Contable | Facturas de exportación vinculadas y conciliadas con la Declaración Aduanera de Exportación (DAE). |
| **406 / 416** | Exportaciones de servicios (Bruto / Neto) | Abierto a Criterio Contable | Facturación de servicios prestados a favor de personas domiciliadas en el exterior. |
| **409** | Total Ventas y Otras Operaciones (Valor Bruto) | Fórmula Contable | `401 + 402 + 403 + 404 + 405 + 406 + 431` |
| **419** | Total Ventas y Otras Operaciones (Valor Neto) | Fórmula Contable | `411 + 412 + 413 + 414 + 415 + 416 + 441` |
| **421** | Impuesto generado en ventas gravadas tarifa diferente de $0\%$ | Automático XML / Fórmula | Suma de valor de IVA en facturas/ND menos valor de IVA en Notas de Crédito de ventas normales. |
| **422** | Impuesto generado en ventas de activos fijos gravadas | Fórmula Contable | Casillero `412` multiplicado por la tarifa de IVA aplicada en la venta del activo fijo. |
| **429** | Total Impuesto Generado en Ventas | Fórmula Contable | `421 + 422` (más casilleros adicionales `423`/`424` en caso de haberlos). |
| **431 / 441** | Transferencias No Objeto o Exentas de IVA (Bruto / Neto) | Automático XML | Suma de bases imponibles en comprobantes emitidos con `codigoPorcentaje` `6` o `7`. |
| **480 / 481** | Transferencias gravadas al contado / a crédito en el período | Automático XML / Criterio | Clasificación según forma de pago y plazos declarados en el bloque `pagos` de las facturas. |
| **482 - 485** | Impuesto a liquidar por ventas a crédito | Abierto a Criterio Contable | Diferimiento fiscal de IVA en ventas a crédito cobradas en cuotas según política del contribuyente. |

#### Escenario Práctico 1: Ventas Mixtas, Tarifas Diferenciadas y Notas de Crédito

Para ilustrar la mecánica contable de la Sección 400, consideremos una empresa comercializadora durante el período fiscal con los siguientes comprobantes emitidos en los XML del SRI:

* **Factura 001-001-00000101:** Mercadería con tarifa general del $15\%$. Base imponible: $\$3,000.00$; IVA: $\$450.00$.
* **Factura 001-001-00000102:** Mercadería con tarifa general del $15\%$. Base imponible: $\$2,000.00$; IVA: $\$300.00$.
* **Factura 001-001-00000103:** Materiales de construcción con tarifa diferenciada del $5\%$ (`codigoPorcentaje = 5`). Base imponible: $\$1,000.00$; IVA: $\$50.00$.
* **Nota de Crédito 001-001-00000015:** Devolución parcial sobre la factura 101 al $15\%$. Base imponible: $\$500.00$; IVA: $\$75.00$.
* **Facturas 104 y 105 (Tarifa $0\%$):** Bienes primarios gravados con $0\%$ amparados con derecho a crédito tributario. Base consolidada: $\$2,000.00$; IVA: $\$0.00$.
* **Factura 001-001-00000106:** Venta de una camioneta usada registrada en la cuenta contable de Activo Fijo de la empresa por $\$8,000.00 + \text{IVA } 15\%$ ($\$1,200.00$). El sistema informático extrae preliminarmente este XML en el casillero `401` por tener tarifa $15\%$; sin embargo, el contador público ejerce su criterio contable y reclasifica dicha base imponible y su impuesto a los casilleros `402` y `422`.

La liquidación técnica de la Sección 400 queda conformada de la siguiente manera:

* **Casillero `401` (Ventas Brutas Tarifa Diferente $0\%$):** $\$3,000 + \$2,000 + \$1,000 = \mathbf{\$6,000.00}$. (Nótese que la tarifa del $15\%$ y la del $5\%$ se agrupan en el mismo casillero por ser ambas distintas de $0\%$).
* **Casillero `411` (Ventas Netas Tarifa Diferente $0\%$):** $\$6,000.00 - \$500.00 \text{ (Nota de Crédito)} = \mathbf{\$5,500.00}$.
* **Casilleros `402` y `412` (Activos Fijos Gravados Bruto / Neto):** Reclasificación contable por $\mathbf{\$8,000.00}$ y $\mathbf{\$8,000.00}$.
* **Casilleros `404` y `414` (Ventas Tarifa $0\%$ con Crédito Bruto / Neto):** $\mathbf{\$2,000.00}$ y $\mathbf{\$2,000.00}$.
* **Casillero `409` (Total Ventas Brutas):** $\$6,000 + \$8,000 + \$2,000 = \mathbf{\$16,000.00}$.
* **Casillero `419` (Total Ventas Netas):** $\$5,500 + \$8,000 + \$2,000 = \mathbf{\$15,500.00}$.
* **Casillero `421` (Impuesto Generado Ventas Normales):** $(\$450.00 + \$300.00 + \$50.00) - \$75.00 = \mathbf{\$725.00}$.
* **Casillero `422` (Impuesto Generado Activo Fijo):** $\mathbf{\$1,200.00}$.
* **Casillero `429` (Total Impuesto Generado en Ventas):** $\$725.00 + \$1,200.00 = \mathbf{\$1,925.00}$.

---

### 3.2 Sección 500: Resumen de Adquisiciones y Pagos y Factor de Proporcionalidad

| Casillero | Concepto Oficial SRI | Tipo de Origen | Regla Contable y Extracción XML |
| :--- | :--- | :--- | :--- |
| **500** | Adquisiciones locales gravadas tarifa diferente de $0\%$ con crédito (Bruto) | Automático XML / Criterio | Compras recibidas tarifa $> 0\%$ destinadas a la actividad ordinaria con derecho a crédito tributario. |
| **510** | Adquisiciones locales gravadas tarifa diferente de $0\%$ con crédito (Neto) | Fórmula Contable | Casillero `500` menos `baseImponible` de Notas de Crédito recibidas imputadas a compras con crédito. |
| **501 / 511** | Adquisiciones de activos fijos gravadas tarifa diferente de $0\%$ con crédito (Bruto / Neto) | Abierto a Criterio Contable | Facturas de proveedores clasificadas contablemente como propiedades, planta y equipo productivos. |
| **502 / 512** | Adquisiciones locales gravadas tarifa diferente de $0\%$ sin derecho a crédito (Bruto / Neto) | Abierto a Criterio Contable | Compras gravadas que no cumplen los requisitos de deducibilidad para crédito (gastos no deducibles). |
| **507 / 517** | Adquisiciones y pagos gravados con tarifa $0\%$ (Bruto / Neto) | Automático XML | Suma de bases imponibles en compras recibidas con `codigoPorcentaje` `0` (menos NC en el neto). |
| **508 / 518** | Adquisiciones No Objeto o Exentas de IVA (Bruto / Neto) | Automático XML | Suma de bases imponibles en compras con `codigoPorcentaje` `6` o `7`, y compras sustentadas en Notas de Venta (`codDoc 02`) de RIMPE Negocio Popular. |
| **509 / 519** | Total Adquisiciones y Pagos (Bruto / Neto) | Fórmula Contable | Consolidación de todas las adquisiciones locales e importaciones del período. |
| **520** | Impuesto generado en compras con derecho a crédito tributario | Automático XML / Fórmula | Suma de valor de IVA de facturas clasificadas en `510` menos IVA de sus Notas de Crédito. |
| **521** | Impuesto generado en compras de activos fijos con derecho | Fórmula Contable | Valor de IVA asociado a las compras de activos fijos clasificadas en `511`. |
| **522** | Impuesto generado en adquisiciones sin derecho a crédito | Automático XML / Fórmula | IVA soportado en compras sin derecho a crédito (se registra al gasto/costo, no como crédito tributario). |
| **529** | Total Impuesto Generado en Adquisiciones | Fórmula Contable | `520 + 521 + 522` (más casilleros de importaciones en caso de existir). |
| **563** | Factor de proporcionalidad para crédito tributario | Fórmula Contable | $(\text{Ventas con derecho a crédito}) / (\text{Total de ventas netas})$. Ratio acotado entre $0.000000$ y $1.000000$. |
| **564** | Crédito Tributario aplicable en este período por adquisiciones | Fórmula Contable | $(\text{Casillero } 520 + \text{Casillero } 521) \times \text{Casillero } 563$. |

#### Escenario Práctico 2: Clasificación de Compras y Factor de Proporcionalidad

Los esquemas XML del SRI no informan el destino contable de una adquisición (si es mercadería deducible, activo fijo o consumo no deducible). En este escenario, el contador procesa el pool de facturas recibidas de proveedores del mes:

* **Facturas de Inventarios/Operación (Giro del Negocio):** Base imponible: $\$4,000.00$; IVA $15\%$: $\$600.00$.
* **Nota de Crédito Recibida de Proveedor:** Devolución de mercadería. Base imponible: $\$400.00$; IVA $15\%$: $\$60.00$.
* **Factura de Activo Fijo (Laptop de Oficina):** Factura recibida por $\$1,000.00 + \text{IVA } 15\%$ ($\$150.00$). El contador reclasifica este comprobante como Activo Fijo con derecho a crédito.
* **Factura de Gastos Personales / Consumo no Justificado:** Factura de restaurante por $\$200.00 + \text{IVA } 15\%$ ($\$30.00$). El contador determina que no cumple con el principio de causalidad con la actividad productiva; se clasifica como **Sin Derecho a Crédito Tributario**.
* **Facturas Recibidas Tarifa $0\%$:** Compras de insumos básicos y arriendos no gravados por $\$500.00$.

Resolución técnica de la Sección 500:

* **Casillero `500` (Bruto Compras con Crédito):** $\$4,000.00$. | **Casillero `510` (Neto):** $\$4,000.00 - \$400.00 = \mathbf{\$3,600.00}$.
* **Casillero `520` (IVA Compras con Crédito):** $\$600.00 - \$60.00 = \mathbf{\$540.00}$.
* **Casilleros `501` / `511` (Activos Fijos Bruto / Neto):** $\$1,000.00$. | **Casillero `521` (IVA Activo Fijo):** $\mathbf{\$150.00}$.
* **Casilleros `502` / `512` (Compras Sin Crédito Bruto / Neto):** $\$200.00$. | **Casillero `522` (IVA Sin Crédito):** $\mathbf{\$30.00}$ (se cargará al gasto deducible de Impuesto a la Renta).
* **Casilleros `507` / `517` (Compras Tarifa $0\%$):** $\$500.00$.
* **Cálculo del Factor de Proporcionalidad (Casillero `563`):** Asumiendo una empresa cuyas ventas netas con derecho a crédito suman $\$13,500.00$ (casilleros `411 + 412 + 414 + 415 + 416`) y su total de ventas netas es de $\$15,000.00$ (casillero `419`, debido a $\$1,500.00$ de ventas $0\%$ en el casillero `413` sin derecho):

$$\text{Factor } 563 = \frac{\$13,500.00}{\$15,000.00} = 0.900000$$

* **Cálculo del Crédito Tributario Aplicable (Casillero `564`):** Aplica la fórmula legal $(520 + 521) \times 563$:

$$\text{Casillero } 564 = (\$540.00 + \$150.00) \times 0.900000 = \$690.00 \times 0.90 = \$621.00$$

Los $\$69.00$ restantes de IVA pagado en adquisiciones que no pueden utilizarse como crédito tributario debido a la proporción del $10\%$ de ventas tarifa $0\%$ sin derecho, deben enviarse contablemente como gasto deducible en la declaración de Impuesto a la Renta de conformidad con el Art. 66 de la LRTI.

---

### 3.3 Sección 600: Resumen Impositivo (Liquidación del IVA y Arrastre de Saldos)

| Casillero | Concepto Oficial SRI | Tipo de Origen | Regla Contable y Condición Lógica |
| :--- | :--- | :--- | :--- |
| **601** | Impuesto causado | Fórmula Contable | Diferencia positiva si el impuesto generado en ventas supera el crédito: $\max(0, 429 - 564)$. |
| **602** | Crédito tributario aplicable en este período por adquisiciones | Fórmula Contable | Diferencia positiva si el crédito supera al impuesto en ventas: $\max(0, 564 - 429)$. |
| **605** | Saldo crédito tributario mes anterior por adquisiciones | Abierto a Criterio Contable | Arrastre exacto del Casillero `615` de la declaración del mes anterior o saldo inicial auditado. |
| **606** | Saldo crédito tributario mes anterior por retenciones | Abierto a Criterio Contable | Arrastre exacto del Casillero `617` de la declaración del mes anterior o saldo inicial auditado. |
| **607** | (-) Retenciones en la fuente de IVA que le han sido efectuadas | Automático XML | Suma de valor de IVA en comprobantes de retención recibidos (`07`) en el período fiscal. |
| **608** | (-) Ajuste por IVA devuelto o rechazado imputable a crédito | Abierto a Criterio Contable | Valores devueltos formalmente por el SRI o resoluciones de rechazo en reclamos tributarios. |
| **615** | Saldo crédito tributario para el próximo mes por adquisiciones | Fórmula Contable | Crédito remanente no consumido de adquisiciones: $\max(0, 602 + 605 - 429 - 608)$. |
| **617** | Saldo crédito tributario para el próximo mes por retenciones | Fórmula Contable | Retenciones acumuladas no compensadas: $\max(0, 606 + 607 - \text{remanente de impuesto debido})$. |
| **619** | Subtotal a pagar | Fórmula Contable | Saldo a favor del fisco tras aplicar adquisiciones y retenciones: $\max(0, 601 - 605 - 606 - 607 + 608)$. |
| **621** | IVA presuntivo por salas de juego y otros | Abierto a Criterio Contable | Liquidación especial para actividades con presunción legal de causación impositiva. |
| **699** | Total Impuesto a Pagar por Percepción | Fórmula Contable | Suma del subtotal a pagar y el IVA presuntivo: `619 + 621`. |

#### Escenario Práctico 3A: Liquidación con Impuesto a Pagar y Absorción Escalonada

Supongamos que en el período corriente una empresa presenta los siguientes valores consolidados:

* **Total Impuesto Generado en Ventas (Casillero `429`):** $\$1,500.00$.
* **Crédito Tributario de Compras del Período (Casillero `564`):** $\$600.00$.
* **Saldo Crédito Adquisiciones Mes Anterior (Casillero `605`):** $\$200.00$ (trasladado del casillero `615` del mes previo).
* **Saldo Crédito Retenciones Mes Anterior (Casillero `606`):** $\$150.00$ (trasladado del casillero `617` del mes previo).
* **Retenciones de IVA Recibidas en el Mes (Casillero `607`):** $\$300.00$ (suma extraída de comprobantes electrónicos de retención recibidos).

El orden de absorción y cálculo estipulado por el SRI se ejecuta cronológica y matemáticamente así:

1. **Determinación del Impuesto Causado (Casillero `601`):** $\$1,500.00 \text{ (429)} - \$600.00 \text{ (564)} = \mathbf{\$900.00}$. (Casillero `602` $= \$0.00$).
2. **Compensación por Saldo Anterior de Adquisiciones (Casillero `605`):** El impuesto causado de $\$900.00$ absorbe los $\$200.00$ de adquisiciones anteriores. Saldo adeudado remanente: $\$700.00$. El saldo de adquisiciones para el próximo mes (Casillero `615`) queda en $\mathbf{\$0.00}$.
3. **Compensación por Retenciones Anteriores y del Período (Casilleros `606` y `607`):** El total de retenciones disponibles suma $\$450.00$ ($\$150.00$ previas $+ \$300.00$ del mes). Como el saldo adeudado es de $\$700.00$, se absorben íntegramente los $\$450.00$ de retenciones, reduciendo la obligación a pagar.
4. **Subtotal a Pagar (Casillero `619` / `699`):** $\$700.00 - \$450.00 = \mathbf{\$250.00}$.
5. **Saldos para el Próximo Mes (Casilleros `615` y `617`):** Ambos quedan en $\mathbf{\$0.00}$, dado que fueron consumidos en su totalidad contra el impuesto del período.

#### Escenario Práctico 3B: Liquidación con Crédito Tributario a Favor

En caso de que las compras superen a las ventas (por ejemplo, adquisición de inventarios para temporada):

* Impuesto Generado en Ventas (`429`): $\$800.00$ | Crédito en Adquisiciones (`564`): $\$1,200.00$.
* Saldo Anterior Adquisiciones (`605`): $\$100.00$ | Saldo Anterior Retenciones (`606`): $\$50.00$ | Retenciones del Mes (`607`): $\$70.00$.

Resultados de la liquidación:

* **Casillero `601` (Impuesto causado):** $\$0.00$. | **Casillero `602` (Crédito del mes):** $\$1,200 - \$800 = \mathbf{\$400.00}$.
* **Casillero `615` (Crédito Adquisiciones Próximo Mes):** $\$400.00 \text{ (mes actual)} + \$100.00 \text{ (mes anterior)} = \mathbf{\$500.00}$.
* **Casillero `617` (Crédito Retenciones Próximo Mes):** $\$50.00 + \$70.00 = \mathbf{\$120.00}$ intactos (no hubo impuesto que los absorbiera).
* **Casillero `619` / `699` (Impuesto a Pagar):** $\mathbf{\$0.00}$.

---

### 3.4 Secciones 700, 800 y 900: Agentes de Retención, Sustitutivas y Totales

| Casillero | Concepto Oficial SRI | Tipo de Origen | Regla Contable y Extracción XML |
| :--- | :--- | :--- | :--- |
| **721 - 731** | Retenciones de IVA efectuadas ($10\%$, $20\%$, $30\%$, $50\%$, $70\%$, $100\%$) | Automático XML | Suma de valor de IVA en comprobantes de retención emitidos por el contribuyente (`codDoc 07`). |
| **799** | Total Impuesto Retenido | Fórmula Contable | Suma de los casilleros `721 + 723 + 725 + 727 + 729 + 731`. |
| **801** | Impuesto a pagar por percepción y retención | Fórmula Contable | Casillero `699` + Casillero `799`. |
| **859** | Pago previo (en declaraciones sustitutivas) | Abierto a Criterio Contable | Monto efectivamente pagado en la declaración anterior que se sustituye. |
| **890** | Total Impuesto a Pagar | Fórmula Contable | $\max(0, 801 - 859)$. |
| **897 / 898** | Intereses por mora y Multas | Abierto a Criterio Contable | Cálculo conforme a la fecha de vencimiento según noveno dígito del RUC y tasas oficiales del BCE. |
| **999** | Total Pagado | Fórmula Contable | `890 + 897 + 898`. |

#### Escenario Práctico 4: Retenciones Emitidas en Comprobantes Electrónicos y Sustitutivas

Una sociedad calificada por el SRI como Agente de Retención emitió en el período tres comprobantes electrónicos de retención:

* **Retención 1 (Bienes Muebles):** Compra de suministros a persona jurídica. Base IVA: $\$600.00$. Retención $30\%$ (`codigoRetencion = 725`): $\mathbf{\$180.00} \rightarrow$ Casillero `725`.
* **Retención 2 (Servicios Profesionales):** Honorarios profesionales gravados a persona natural. Base IVA: $\$300.00$. Retención $70\%$ (`codigoRetencion = 729`): $\mathbf{\$210.00} \rightarrow$ Casillero `729`.
* **Retención 3 (Liquidación de Compra):** Prestación de servicios con liquidación de compra. Base IVA: $\$100.00$. Retención $100\%$ (`codigoRetencion = 731`): $\mathbf{\$100.00} \rightarrow$ Casillero `731`.

Consolidación impositiva:

* **Casillero `799` (Total Impuesto Retenido):** $\$180.00 + \$210.00 + \$100.00 = \mathbf{\$490.00}$.
* **Casillero `801` (Impuesto a Pagar por Percepción y Retención):** Si del Casillero `699` la empresa debía pagar $\$250.00$ de percepción, entonces: $\$250.00 + \$490.00 = \mathbf{\$740.00}$.
* **Declaración Sustitutiva:** Si esta declaración corresponde a una sustitutiva y en la original se cancelaron $\$500.00$, el contador digita $\$500.00$ en el **Casillero `859`**. Por ende, el impuesto neto a cancelar (Casillero `890`) será de: $\$740.00 - \$500.00 = \mathbf{\$240.00}$.

---

## 4. Catálogo Consolidado de Casilleros Abiertos a Criterio del Contador

La siguiente matriz recopila exhaustivamente aquellos casilleros que ningún motor automatizado puede derivar únicamente a partir de los XML del SRI, detallando la causa técnica y el soporte contable que debe contrastar el profesional contable (o solicitarse mediante entrada explícita en la interfaz de **Autotributo**):

| Casillero | Nombre Oficial SRI | ¿Por qué el XML no lo determina? | Soporte Contable y Documental a Revisar |
| :--- | :--- | :--- | :--- |
| **402 / 412 / 422** | Ventas de Activos Fijos Gravadas | El XML sólo tiene tarifa y base, no sabe si el bien vendido era un activo fijo o mercadería. | Kardex, Libro Mayor de Propiedades, Planta y Equipo y acta de baja o enajenación. |
| **403 / 413 vs. 404 / 414** | Ventas Tarifa $0\%$ Sin / Con Derecho a Crédito | El XML indica tarifa $0\%$, pero no define si la actividad económica da o no derecho a crédito tributario. | RUC del contribuyente, Art. 65 de la LRTI y giros comerciales autorizados con crédito. |
| **405 / 415** | Exportaciones de Bienes | La factura de exportación en XML debe correlacionarse obligatoriamente con el trámite aduanero. | Declaración Aduanera de Exportación (DAE) regularizada emitida por el SENAE y documento de embarque. |
| **406 / 416** | Exportaciones de Servicios | Se requiere constatar que el aprovechamiento económico del servicio se dé íntegramente en el exterior. | Contratos de prestación de servicios internacionales, facturas emitidas e ingresos de divisas bancarias. |
| **501 / 511 / 521** | Adquisiciones de Activos Fijos Gravadas con Crédito | La factura del proveedor no distingue si la compra es inventario, gasto operacional o activo fijo. | Política contable de capitalización, órdenes de compra y asiento contable en cuentas del grupo de activos fijos. |
| **502 / 512 / 522** | Adquisiciones Locales Sin Derecho a Crédito | El XML contiene IVA válido, pero el gasto puede ser no deducible para la actividad generadora de renta. | Criterio de deducibilidad del Art. 10 y Art. 66 de la LRTI (gastos no relacionados con el giro del negocio). |
| **605** | Saldo Crédito Adquisiciones Mes Anterior | Los comprobantes del mes actual no contienen información histórica de meses precedentes. | Formulario 104 del mes fiscal anterior presentado ante el SRI, verificando el Casillero `615`. |
| **606** | Saldo Crédito Retenciones Mes Anterior | Corresponde a saldos acumulados de períodos fiscales anteriores que no constan en los XML corrientes. | Formulario 104 del mes fiscal anterior presentado ante el SRI, verificando el Casillero `617`. |
| **608** | Ajuste por IVA Devuelto o Rechazado | Deriva de resoluciones administrativas emitidas por el SRI y no de comprobantes estándar. | Resoluciones administrativas de devolución de IVA o notas de crédito desmaterializadas del SRI. |
| **859** | Pago Previo en Declaraciones Sustitutivas | Aplica sólo en sustitutivas para acreditar el desembolso efectuado en la declaración original. | Comprobante de pago o débito bancario de la declaración original de IVA que se sustituye. |
| **897 / 898** | Intereses por Mora y Multas | Dependen de la fecha efectiva de presentación y no de la fecha de emisión de los comprobantes. | Calendario tributario del SRI según el noveno dígito del RUC y tablas de tasas de mora publicadas por el BCE. |