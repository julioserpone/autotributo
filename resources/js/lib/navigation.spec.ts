import { describe, expect, it } from 'vitest';

import { navigationGroups, primaryNav, primaryMenu } from '@/lib/navigation';

describe('navigation', () => {
    it('agrupa los formularios de declaraciones en un menú «Declaraciones»', () => {
        const declarations = primaryNav.find((item) => item.label === 'Declaraciones');

        expect(declarations?.children?.map((child) => child.label)).toEqual([
            'Formulario 104',
            'Formulario 103',
            'Formulario 102/101',
        ]);
        expect(declarations?.children?.map((child) => child.route)).toEqual([
            'form-104',
            'form-103',
            'form-102',
        ]);
        expect(primaryNav.some((item) => item.route === 'form-104')).toBe(false);
    });

    it('publica el menú lateral con subentradas y la paleta de comandos con todos los formularios', () => {
        const declarations = primaryMenu.find((item) => item.label === 'Declaraciones');

        expect(declarations?.children?.map((child) => child.label)).toEqual([
            'Formulario 104',
            'Formulario 103',
            'Formulario 102/101',
        ]);

        const platformItems = navigationGroups[0]!.items.filter((item) => 'to' in item && item.to !== undefined);
        expect(platformItems.map((item) => item.label)).toEqual(expect.arrayContaining([
            'Formulario 104',
            'Formulario 103',
            'Formulario 102/101',
        ]));
    });
});
