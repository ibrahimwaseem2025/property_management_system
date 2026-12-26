import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const routerGet = vi.hoisted(() => vi.fn());

vi.mock('@/composables/useWorkspace', () => ({
    useWorkspace: () => ({ workspace: { value: null }, workspaceUrl: (p: string) => `/w/acme${p}` }),
}));

vi.mock('@inertiajs/vue3', async () => {
    const actual = await vi.importActual<any>('@inertiajs/vue3');
    return {
        ...actual,
        Head: { name: 'Head', render: () => null },
        Link: { name: 'Link', props: ['href'], template: '<a :href="href"><slot /></a>' },
        router: { get: routerGet },
    };
});

import Index from '@/Pages/Properties/Index.vue';

const baseProps = (over: Record<string, unknown> = {}) => ({
    properties: {
        data: [],
        current_page: 1,
        last_page: 1,
        total: 0,
        links: [],
    },
    can_manage: true,
    is_owner_view: false,
    visible_branches: [
        { id: 7, name: 'Malé HQ' },
        { id: 9, name: 'Hulhumalé' },
    ],
    filters: { q: null, operational_status: null, branch_id: null },
    ...over,
});

describe('Pages/Properties/Index', () => {
    beforeEach(() => {
        routerGet.mockClear();
    });

    it('keeps the active branch filter when toggling an operational status', async () => {
        const w = mount(Index, { props: baseProps({ filters: { q: null, operational_status: null, branch_id: 7 } }) });

        const activeButton = w.findAll('button').find((b) => b.text().includes('properties.op_status_active'))!;
        await activeButton.trigger('click');

        expect(routerGet).toHaveBeenCalledWith(
            '/w/acme/properties',
            expect.objectContaining({ branch_id: 7, operational_status: 'active' }),
            expect.objectContaining({ preserveState: true, preserveScroll: true, replace: true }),
        );
    });

    it('sets the branch filter from the select element', async () => {
        const w = mount(Index, { props: baseProps() });

        await w.find('select').setValue('9');

        expect(routerGet).toHaveBeenCalledWith(
            '/w/acme/properties',
            expect.objectContaining({ branch_id: 9 }),
            expect.objectContaining({ preserveState: true, preserveScroll: true, replace: true }),
        );
    });
});
