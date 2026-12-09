import { usePage } from '@inertiajs/vue3';
import {
    BarChart3,
    BookOpen,
    Boxes,
    BriefcaseBusiness,
    Building2,
    Coins,
    FolderKanban,
    Hash,
    LayoutGrid,
    Landmark,
    PackageSearch,
    Ruler,
    ShoppingBag,
    ShoppingCart,
    UsersRound,
    UserCog,
} from '@lucide/vue';
import { computed } from 'vue';
import { dashboard } from '@/routes';
import { index as auditLogs } from '@/routes/audit-logs';
import { index as branches } from '@/routes/branches';
import { index as accounts } from '@/routes/accounts';
import { index as checks } from '@/routes/checks';
import { index as fiscalYears } from '@/routes/fiscal-years';
import { cardex as inventoryCardex } from '@/routes/inventory';
import { index as inventoryTransfers } from '@/routes/inventory-transfers';
import { index as inventoryOpenings } from '@/routes/inventory-openings';
import { index as journals } from '@/routes/journals';
import { index as parties } from '@/routes/parties';
import { index as payments } from '@/routes/payments';
import { index as productCategories } from '@/routes/product-categories';
import { index as products } from '@/routes/products';
import { edit as accountPack } from '@/routes/account-pack';
import { index as openingBatches } from '@/routes/opening-batches';
import { edit as companySettings } from '@/routes/company-settings';
import { edit as currencySettings } from '@/routes/currency-settings';
import { edit as dimensionSettings } from '@/routes/dimension-settings';
import { edit as moduleSettings } from '@/routes/module-settings';
import { edit as documentNumberingSettings } from '@/routes/document-numbering-settings';
import { edit as printSettings } from '@/routes/print-settings';
import { edit as unitSettings } from '@/routes/unit-settings';
import { index as purchases } from '@/routes/purchases';
import { index as receipts } from '@/routes/receipts';
import {
    analytics as analyticsReport,
    index as reports,
    operations as operationalReports,
    tax as taxReport,
} from '@/routes/reports';
import { index as sales } from '@/routes/sales';
import { index as stockCounts } from '@/routes/stock-counts';
import { index as warehouses } from '@/routes/warehouses';
import { index as treasuryAccounts } from '@/routes/treasury-accounts';
import { index as treasuryAllocations } from '@/routes/treasury-allocations';
import { index as treasuryNettings } from '@/routes/treasury-nettings';
import { index as treasuryTransfers } from '@/routes/treasury-transfers';
import { index as treasuryVouchers } from '@/routes/treasury-vouchers';
import { index as capitalTransactions } from '@/routes/capital-transactions';
import { index as treasuryReversals } from '@/routes/treasury-reversals';
import { index as bankReconciliation } from '@/routes/bank-reconciliation';
import { index as users } from '@/routes/users';
import { moduleIcon } from '@/lib/module-icons';
import type { NavEntry, NavItem } from '@/types';

type ModuleNavigationItem = {
    code: string;
    label: string;
    href: string;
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
    options: { groupAccountOperations?: boolean } = {},
) {
    const page = usePage();
    const user = computed(() => page.props.auth.user);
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
        href: item.href,
        icon: moduleIcon(item.icon),
    });
    const toNavEntry = (item: ModuleNavigationItem): NavEntry =>
        item.children?.length
            ? {
                  title: item.label,
                  icon: moduleIcon(item.icon),
                  children: item.children.map(toNavItem),
              }
            : toNavItem(item);
    const moduleSidebar = computed(() =>
        (moduleNavigation.value.sidebar ?? []).map(toNavEntry),
    );
    const moduleSettingsNav = computed(() =>
        (moduleNavigation.value.settings ?? []).map(toNavItem),
    );

    return computed<NavEntry[]>(() => {
        const accountOperations: NavItem[] = [];
        const items: NavEntry[] = [
            {
                title: 'داشبورد',
                href: dashboard(),
                icon: LayoutGrid,
            },
            ...moduleSidebar.value,
        ];

        function addAccountOperation(item: NavItem): void {
            items.push(item);
            accountOperations.push(item);
        }

        if (user.value && ['manager', 'accountant'].includes(user.value.role)) {
            addAccountOperation({
                title: 'طرف‌حساب‌ها',
                href: parties(),
                icon: UsersRound,
            });
        }

        const inventoryItems: NavItem[] = [];

        if (user.value && ['manager', 'accountant'].includes(user.value.role)) {
            inventoryItems.push(
                {
                    title: 'کالا و موجودی',
                    href: products(),
                },
                {
                    title: 'انبارها',
                    href: warehouses(),
                },
                {
                    title: 'دسته‌بندی کالا',
                    href: productCategories(),
                },
            );
        }

        if (
            user.value &&
            ['manager', 'accountant', 'warehouse'].includes(user.value.role)
        ) {
            inventoryItems.push(
                {
                    title: 'کاردکس موجودی',
                    href: inventoryCardex(),
                },
                {
                    title: 'شمارش و تعدیل',
                    href: stockCounts(),
                },
                {
                    title: 'موجودی افتتاحیه',
                    href: inventoryOpenings(),
                },
                {
                    title: 'انتقال انبار',
                    href: inventoryTransfers(),
                },
            );
        }

        if (inventoryItems.length > 0) {
            items.push({
                title: 'کالا و انبار',
                icon: PackageSearch,
                children: inventoryItems,
            });
        }

        if (user.value && ['manager', 'accountant'].includes(user.value.role)) {
            addAccountOperation({
                title: 'خرید و تأمین',
                href: purchases(),
                icon: ShoppingBag,
            });
        }

        if (
            user.value &&
            ['manager', 'accountant', 'cashier'].includes(user.value.role)
        ) {
            addAccountOperation({
                title: 'فروش و صندوق',
                href: sales(),
                icon: ShoppingCart,
            });
        }

        if (user.value && ['manager', 'accountant'].includes(user.value.role)) {
            items.push(
                {
                    title: 'خزانه‌داری',
                    icon: Landmark,
                    children: [
                        {
                            title: 'دریافت‌ها',
                            href: receipts(),
                        },
                        {
                            title: 'پرداخت‌ها',
                            href: payments(),
                        },
                        {
                            title: 'چک‌ها',
                            href: checks(),
                        },
                        {
                            title: 'حساب‌های خزانه',
                            href: treasuryAccounts(),
                        },
                        {
                            title: 'تخصیص وجوه',
                            href: treasuryAllocations(),
                        },
                        {
                            title: 'تهاتر حساب‌ها',
                            href: treasuryNettings(),
                        },
                        {
                            title: 'انتقال وجه',
                            href: treasuryTransfers(),
                        },
                        {
                            title: 'هزینه و سایر درآمد',
                            href: treasuryVouchers(),
                        },
                        {
                            title: 'آورده و برداشت سرمایه',
                            href: capitalTransactions(),
                        },
                        {
                            title: 'ابطال اسناد خزانه',
                            href: treasuryReversals(),
                        },
                        {
                            title: 'مغایرت‌گیری بانکی',
                            href: bankReconciliation(),
                        },
                    ],
                },
                {
                    title: 'حسابداری',
                    icon: BookOpen,
                    children: [
                        {
                            title: 'درخت حساب',
                            href: accounts(),
                        },
                        {
                            title: 'اسناد دستی',
                            href: journals(),
                        },
                        {
                            title: 'سال‌های مالی',
                            href: fiscalYears(),
                        },
                    ],
                },
                {
                    title: 'گزارش‌ها',
                    icon: BarChart3,
                    children: [
                        {
                            title: 'گزارش‌های مالی',
                            href: reports(),
                        },
                        {
                            title: 'گزارش‌های عملیاتی',
                            href: operationalReports(),
                        },
                        {
                            title: 'تحلیل کالا و سری ساخت',
                            href: analyticsReport(),
                        },
                        {
                            title: 'گزارش مالیات',
                            href: taxReport(),
                        },
                    ],
                },
            );
        }

        if (user.value?.role === 'manager') {
            items.push({
                title: 'مدیریت سیستم',
                icon: UserCog,
                children: [
                    {
                        title: 'اطلاعات مجموعه',
                        href: companySettings(),
                        icon: Building2,
                    },
                    {
                        title: 'شعبه‌ها',
                        href: branches(),
                        icon: Building2,
                    },
                    {
                        title: 'ماژول‌ها',
                        href: moduleSettings(),
                        icon: Boxes,
                    },
                    {
                        title: 'بستهٔ حساب‌ها',
                        href: accountPack(),
                        icon: Boxes,
                    },
                    {
                        title: 'افتتاحیهٔ واحد',
                        href: openingBatches(),
                        icon: BookOpen,
                    },
                    {
                        title: 'تنظیمات ارز',
                        href: currencySettings(),
                        icon: Coins,
                    },
                    {
                        title: 'تفصیلی‌ها',
                        href: dimensionSettings(),
                        icon: FolderKanban,
                    },
                    {
                        title: 'واحدهای اندازه‌گیری',
                        href: unitSettings(),
                        icon: Ruler,
                    },
                    {
                        title: 'شماره‌گذاری اسناد',
                        href: documentNumberingSettings(),
                        icon: Hash,
                    },
                    {
                        title: 'تنظیمات چاپ',
                        href: printSettings(),
                    },
                    {
                        title: 'کاربران',
                        href: users(),
                    },
                    {
                        title: 'گزارش رویدادها',
                        href: auditLogs(),
                    },
                    ...moduleSettingsNav.value,
                ],
            });
        }

        if (options.groupAccountOperations && accountOperations.length > 0) {
            const isAccountOperation = (item: NavEntry): boolean =>
                accountOperations.some((operation) => operation === item);
            const firstOperationIndex = items.findIndex(isAccountOperation);
            const groupedItems = items.filter(
                (item) => !isAccountOperation(item),
            );
            groupedItems.splice(firstOperationIndex, 0, {
                title: 'عملیات حساب',
                icon: BriefcaseBusiness,
                children: accountOperations,
            });

            return groupedItems;
        }

        return items;
    });
}
