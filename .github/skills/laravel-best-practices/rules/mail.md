# Mail

Reglas para correos electrónicos. Fuente de verdad: `docs/07-governance-and-best-practices.md`.

## Reglas

- Usar mailables Markdown para correos transaccionales.
- Encolar mailables con `ShouldQueue`.
- Probar con `assertQueued()` para mailables en cola.
- Nunca incluir PII ni secretos en el contenido del correo.
