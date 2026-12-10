# Frontend

Reglas para el frontend de Autotributo. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§4) y `docs/14-design-system.md`.

## Stack

- Vue 3 (Composition API) + TypeScript + Tailwind. **Sin React.**
- TypeScript `strict: true`; sin `any` (usar `unknown` + zod en los bordes).

## Componentes

- `<script setup lang="ts">`, props tipadas y emits tipados.
- Componentes menores a 250 líneas; si crecen, extraer composables o subcomponentes.
- Estado de servidor con TanStack Query (no duplicar en Pinia); Pinia solo para estado global de UI.
- Acceso a API centralizado en `lib/api/`; nunca `fetch` suelto en componentes.
- Formularios con vee-validate + zod; mensajes en español.

## Diseño y accesibilidad

- Tokens de diseño en variables CSS; nunca hardcodear colores fuera del sistema de diseño.
- Accesibilidad: navegación por teclado, `aria-*`, foco visible, contraste AA, `prefers-reduced-motion`.
- WCAG 2.1 AA como criterio de aceptación en componentes nuevos.
- Prohibido `v-html` con contenido de usuario.

## i18n

- Ningún texto hardcodeado en componentes (usar i18n).
- Textos de usuario en español; fechas `dd/mm/yyyy`; moneda USD.
- Fechas, números y moneda formateados con `Intl`/`Carbon` según `es-EC`.
- Zona horaria de visualización: `America/Guayaquil`; persistencia en UTC.
