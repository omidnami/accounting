import { usePage } from '@inertiajs/vue3';
import { LayoutGrid } from '@lucide/vue';
import { computed } from 'vue';
import { dashboard } from '@/routes';
import { moduleIcon } from '@/lib/module-icons';
import type { NavEntry, NavItem } from '@/types';

type ModuleNavigationItem = {
    code: string;
    label: string;
    type?: 'item' | 'group';
    href?: string | null;
    icon: string;
    module: string | null;
    children?: ModuleNavigationItem[];
};

type ModuleNavigation = {
    sidebar?: ModuleNavigationItem[];
    quick_actions?: ModuleNavigationItem[];
    settings?: ModuleNavigationItem[];
};

export function useMainNavigation(
    _options: { groupAccountOperations?: boolean } = {},
) {
    const page = usePage();
    const moduleNavigation = computed(
        () =>
            (page.props.module_navigation as ModuleNavigation | undefined) ?? {
                sidebar: [],
                quick_actions: [],
                settings: [],
            },
    );
    const toNavItem = (item: ModuleNavigationItem): NavItem => ({
        title: item.label,
        href: item.href ?? '#',
        icon: moduleIcon(item.icon),
    });
    const toNavEntry = (item: ModuleNavigationItem): NavEntry | null => {
        const children = (item.children ?? []).filter(
            (child) => child.href || child.children?.length,
        );

        if (children.length > 0) {
            return {
                title: item.label,
                icon: moduleIcon(item.icon),
                children: children.map(toNavItem),
            };
        }

        if (!item.href) {
            return null;
        }

        return toNavItem(item);
    };
    const moduleSidebar = computed(() =>
        (moduleNavigation.value.sidebar ?? [])
            .map(toNavEntry)
            .filter((item): item is NavEntry => item !== null),
    );

    return computed<NavEntry[]>(() => {
        if (moduleSidebar.value.length > 0) {
            return moduleSidebar.value;
        }

        return [
            {
                title: 'داشبورد',
                href: dashboard(),
                icon: LayoutGrid,
            },
        ];
    });
}
