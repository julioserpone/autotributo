import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Consulta reactiva de una media query.
 *
 * Se usa para alternar el stepper del asistente entre horizontal y vertical en
 * pantallas pequeñas. En SSR/jsdom devuelve `false` hasta que `matchMedia`
 * existe, de modo que el render inicial no falla.
 */
export function useMediaQuery(query: string): { matches: import('vue').Ref<boolean> } {
    const matches = ref(false);
    let media: MediaQueryList | null = null;

    function update(event?: MediaQueryListEvent): void {
        matches.value = event?.matches ?? media?.matches ?? false;
    }

    onMounted(() => {
        if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
            return;
        }

        media = window.matchMedia(query);
        update();
        media.addEventListener('change', update);
    });

    onBeforeUnmount(() => {
        media?.removeEventListener('change', update);
    });

    return { matches };
}
