# Estilo y estándares de código

Convenciones de código para PHP del proyecto. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§3) y `docs/ai/01-architecture-and-coding-standards.md`.

## Reglas generales

- `declare(strict_types=1);` en todos los archivos `.php`.
- PSR-12 aplicado por **Pint** (`pint.json`); el CI falla con diferencias.
- **PHPStan/Larastan nivel 8**, sin `@phpstan-ignore` sin justificación escrita.
- Nombres en inglés en código; textos de UI y mensajes al usuario en español (i18n).
- Sin `dd()`, `dump()`, `var_dump()`, `ray()` en el código versionado.
- Sin `env()` fuera de `config/`; sin `config()` dentro de bucles.
- Sin `DB::raw()` con interpolación; parámetros siempre bindeados.
- Sin `SELECT *` en consultos de listados; usar proyecciones.

## Comentarios

- Explicar lógica compleja, workarounds de integración SRI o manejo de contexto tenant, en español o inglés.
- Evitar lo obvio; explicar **por qué** se tomó la decisión.
- Ver `docs/ai/03-code-documentation-standards.md` para ejemplos y PHPDoc.

## Nombres

- Clases, interfaces, traits, enums, métodos, variables: inglés, `PascalCase` para clases y `camelCase` para métodos/variables.
- Tablas, columnas, índices, rutas, eventos, jobs: inglés, `snake_case`.
- Archivos de documentación y assets: `kebab-case`.
- Ramas, commits y mensajes de log: inglés.
