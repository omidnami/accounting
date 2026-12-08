<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Boxes,
    CircleCheck,
    CircleOff,
    MapPin,
    PencilLine,
    Plus,
    Star,
    Trash2,
} from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    create as createWarehouse,
    destroy as destroyWarehouse,
    edit as editWarehouse,
    index as warehousesIndex,
    status as warehouseStatus,
} from '@/routes/warehouses';

type WarehouseRow = {
    id: number;
    code: string;
    name: string;
    location: string | null;
    is_default: boolean;
    is_active: boolean;
    activated_on: string | null;
    movements_count: number;
    balances_count: number;
};

const props = defineProps<{
    branch: { id: number; name: string };
    warehouses: WarehouseRow[];
    summary: {
        total: number;
        active: number;
        inactive: number;
        default: string | null;
    };
}>();

const page = usePage<{ errors?: Record<string, string> }>();
const error = computed(() => page.props.errors?.warehouse);
const number = new Intl.NumberFormat('fa-IR');

const toggleStatus = (warehouse: WarehouseRow) => {
    const next = !warehouse.is_active;

    if (
        !next &&
        !window.confirm(
            `انبار «${warehouse.name}» غیرفعال شود؟ تا زمانی که انبار فعال دیگری باشد امکان‌پذیر است.`,
        )
    ) {
        return;
    }

    router.patch(
        warehouseStatus(warehouse.id).url,
        { is_active: next },
        { preserveScroll: true },
    );
};

const deleteWarehouse = (warehouse: WarehouseRow) => {
    if (
        !window.confirm(
            `انبار «${warehouse.name}» حذف شود؟ فقط انبار بدون گردش قابل حذف است.`,
        )
    ) {
        return;
    }

    router.delete(destroyWarehouse(warehouse.id).url, { preserveScroll: true });
};

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'انبارها', href: warehousesIndex() }],
    },
});
</script>

<template>
    <Head title="مدیریت انبارها" />

    <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="relative overflow-hidden rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.09)_100%)] p-6 sm:p-8"
        >
            <div
                class="relative flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <Boxes class="size-5" />
                        <span class="text-xs font-bold">انبارهای شعبه</span>
                    </div>
                    <h1 class="text-2xl font-black tracking-tight sm:text-3xl">
                        مدیریت مستقل انبارها
                    </h1>
                    <p
                        class="mt-2 max-w-2xl text-sm leading-7 text-muted-foreground"
                    >
                        انبار پیش‌فرض و انبارهای عملیاتی شعبه را مدیریت کنید.
                        انبار دارای گردش یا موجودی قابل حذف نیست.
                    </p>
                </div>
                <Button as-child class="h-11 rounded-xl px-5 shadow-md">
                    <Link :href="createWarehouse()">
                        <Plus class="size-4" />
                        انبار جدید
                    </Link>
                </Button>
            </div>
        </section>

        <p
            v-if="error"
            class="rounded-xl bg-red-500/10 px-4 py-3 text-xs text-red-700"
        >
            {{ error }}
        </p>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center justify-between">
                    <p class="text-xs text-muted-foreground">کل انبارها</p>
                    <Boxes class="size-4 text-primary" />
                </div>
                <p class="mt-3 text-2xl font-black">
                    {{ number.format(summary.total) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center justify-between">
                    <p class="text-xs text-muted-foreground">فعال</p>
                    <CircleCheck class="size-4 text-emerald-600" />
                </div>
                <p class="mt-3 text-2xl font-black">
                    {{ number.format(summary.active) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center justify-between">
                    <p class="text-xs text-muted-foreground">غیرفعال</p>
                    <CircleOff class="size-4 text-rose-600" />
                </div>
                <p class="mt-3 text-2xl font-black">
                    {{ number.format(summary.inactive) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center justify-between">
                    <p class="text-xs text-muted-foreground">انبار پیش‌فرض</p>
                    <Star class="size-4 text-amber-500" />
                </div>
                <p class="mt-3 truncate text-sm font-black">
                    {{ summary.default ?? 'تعیین نشده' }}
                </p>
            </article>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card shadow-sm">
            <div class="flex items-center justify-between border-b px-4 py-3">
                <h2 class="text-sm font-bold">انبارهای {{ branch.name }}</h2>
                <span class="text-xs text-muted-foreground">
                    {{ number.format(summary.active) }} فعال
                </span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">کد</th>
                            <th class="px-4 py-3">نام</th>
                            <th class="px-4 py-3">موقعیت</th>
                            <th class="px-4 py-3">پیش‌فرض</th>
                            <th class="px-4 py-3">وضعیت</th>
                            <th class="px-4 py-3">گردش / مانده</th>
                            <th class="px-4 py-3">تاریخ فعال‌سازی</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="warehouse in warehouses"
                            :key="warehouse.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ warehouse.code }}
                            </td>
                            <td class="px-4 py-3 text-xs font-semibold">
                                {{ warehouse.name }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span class="inline-flex items-center gap-1">
                                    <MapPin
                                        class="size-3.5 text-muted-foreground"
                                    />
                                    {{ warehouse.location ?? '—' }}
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    v-if="warehouse.is_default"
                                    class="rounded-full bg-amber-500/10 px-2 py-1 text-xs text-amber-700"
                                >
                                    پیش‌فرض
                                </span>
                                <span
                                    v-else
                                    class="text-xs text-muted-foreground"
                                >
                                    —
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    class="rounded-full px-2 py-1 text-xs"
                                    :class="
                                        warehouse.is_active
                                            ? 'bg-emerald-500/10 text-emerald-700'
                                            : 'bg-rose-500/10 text-rose-700'
                                    "
                                >
                                    {{
                                        warehouse.is_active ? 'فعال' : 'غیرفعال'
                                    }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs text-muted-foreground">
                                {{ number.format(warehouse.movements_count) }}
                                حرکت ·
                                {{ number.format(warehouse.balances_count) }}
                                مانده
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ warehouse.activated_on ?? '—' }}
                            </td>
                            <td class="px-4 py-3">
                                <div
                                    class="flex items-center justify-end gap-1"
                                >
                                    <Button
                                        as-child
                                        size="icon-sm"
                                        variant="ghost"
                                        title="ویرایش"
                                    >
                                        <Link
                                            :href="editWarehouse(warehouse.id)"
                                        >
                                            <PencilLine class="size-4" />
                                        </Link>
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        @click="toggleStatus(warehouse)"
                                    >
                                        {{
                                            warehouse.is_active
                                                ? 'غیرفعال'
                                                : 'فعال'
                                        }}
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon-sm"
                                        variant="ghost"
                                        class="text-rose-600"
                                        title="حذف"
                                        @click="deleteWarehouse(warehouse)"
                                    >
                                        <Trash2 class="size-4" />
                                    </Button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!warehouses.length">
                            <td
                                colspan="8"
                                class="px-4 py-10 text-center text-xs text-muted-foreground"
                            >
                                هنوز انباری ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
