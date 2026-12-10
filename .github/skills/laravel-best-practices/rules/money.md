# Dinero

Manejo de importes monetarios en centavos enteros. Fuente de verdad: `AGENTS.md` (§Stack) y `docs/01-architecture.md` (§1).

## Reglas

- Todos los montos en **centavos enteros**: columnas `*_cents` de tipo `bigint` con cast a `integer`.
- Nunca usar `float` para importes, ni siquiera en tests.
- No usar `* 0.15` ni aritmética de punto flotante para impuestos, retenciones o redondeos.
- Usar el Value Object `Money` (centavos), validado al construirse.
- Comparar sumas de centavos con aritmética entera; redondear explícitamente según el catálogo fiscal antes de persistir.

## Ejemplo

```php
// Bien
'total_cents' => ['required', 'integer', 'min:0'],

// Mal
'total' => ['required', 'numeric'],   // float propenso a errores de precisión
'iva_cents' => $amount * 0.15,        // punto flotante prohibido
```
