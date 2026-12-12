<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowLeftRight,
    ChevronLeft,
    ChevronRight,
    Plus,
    Search,
} from '@lucide/vue';
import { reactive } from 'vue';
import { Button } from '@/components/ui/button';
import {
    create as createTransfer,
    index as transfersIndex,
    show as showTransfer,
} from '@/routes/inventory-transfers';

const props = defineProps<{
    transfers: {
        data: Array<{
            id: number;
            transfer_number: string;
            transfer_date: string;
            quantity: string;
            reference: string | null;
            notes: string | null;
            status: string;
            status_label: string;
            dispatched_at: string | null;
            source_branch: { id: number; code: string; name: string } | null;
            source_warehouse: { id: number; code: string; name: string };
            destination_warehouse: { id: number; code: string; name: string };
            destination_branch: {
                id: number;
                code: string;
                name: string;
            } | null;
            can_receive: boolean;
            product: { id: number; code: string; name: string; unit: string };
            items: Array<{
                product: {
                    id: number;
                    code: string;
                    name: string;
                    unit: string;
                };
                quantity: string;
                received_quantity: string;
                remaining_quantity: string;
                unit_cost?: string | null;
                total_cost?: string | null;
            }>;
            item_count: number;
            creator: string | null;
            unit_cost?: string | null;
            total_cost?: string | null;
        }>;
        current_page: number;
        last_page: number;
        from: number | null;
        to: number | null;
        total: number;
        links: Array<{ url: string | null; label: string; active: boolean }>;
    };
    filters: {
        warehouse_id: number | null;
        status: string | null;
        branch_scope: 'active' | 'all';
    };
    can_aggregate_branches: boolean;
    active_branch_id: number;
    warehouses: Array<{
        id: number;
        code: string;
        name: string;
        is_default: boolean;
    }>;
    can_view_costs: boolean;
}>();

const filters = reactive({
    warehouse_id: props.filters.warehouse_id?.toString() ?? '',
    status: props.filters.status ?? '',
    branch_scope: props.filters.branch_scope,
});
const quantity = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 3 });
const money = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 });
const date = new Intl.DateTimeFormat('fa-IR', {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    timeZone: 'UTC',
});
const applyFilters = () => {
    router.get(
        transfersIndex(),
        {
            warehouse_id: filters.warehouse_id || undefined,
            status: filters.status || undefined,
            branch_scope: filters.branch_scope === 'all' ? 'all' : undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};
const goToPage = (url: string | null) => {
    if (url) {
        router.visit(url, { preserveState: true, preserveScroll: true });
    }
};
const daysInTransit = (value: string | null): number | null => {
    if (!value) {
        return null;
    }

    const start = new Date(value);
    const now = new Date();

    return Math.max(
        0,
        Math.floor((now.getTime() - start.getTime()) / 86_400_000),
    );
};
const pageLabel = (label: string) =>
    /^\d+$/.test(label)
        ? new Intl.NumberFormat('fa-IR').format(Number(label))
        : '…';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'انتقال انبار', href: transfersIndex() }],
    },
});
</script>

<template>
    <Head title="انتقال انبار" />

    <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="flex flex-col justify-between gap-5 rounded-3xl border border-primary/10 bg-card p-6 shadow-sm md:flex-row md:items-end"
        >
            <div>
                <div class="mb-3 flex items-center gap-2 text-primary">
                    <ArrowLeftRight class="size-5" />
                    <span class="text-xs font-bold">گردش بین انبارها</span>
                </div>
                <h1 class="text-2xl font-black sm:text-3xl">
                    انتقال‌های انبار
                </h1>
                <p class="mt-2 text-sm text-muted-foreground">
                    انتقال داخل شعبه فوری است؛ انتقال بین شعب تا تأیید دریافت
                    شعبهٔ مقصد به‌صورت «کالای در راه» می‌ماند.
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button as-child variant="outline" class="rounded-xl">
                    <Link
                        :href="
                            transfersIndex({
                                query: {
                                    status: 'open_transit',
                                    branch_scope:
                                        filters.branch_scope === 'all'
                                            ? 'all'
                                            : undefined,
                                },
                            })
                        "
                    >
                        کالای در راه
                    </Link>
                </Button>
                <Button as-child class="rounded-xl">
                    <Link :href="createTransfer()">
                        <Plus class="size-4" />
                        انتقال جدید
                    </Link>
                </Button>
            </div>
        </section>

        <form
            class="flex gap-2 rounded-2xl border bg-card p-4"
            @submit.prevent="applyFilters"
        >
            <select
                v-model="filters.warehouse_id"
                class="h-10 flex-1 rounded-xl border bg-background px-3 text-sm"
            >
                <option value="">همه انبارها</option>
                <option
                    v-for="warehouse in warehouses"
                    :key="warehouse.id"
                    :value="warehouse.id"
                >
                    {{ warehouse.name }}
                </option>
            </select>
            <select
                v-if="can_aggregate_branches"
                v-model="filters.branch_scope"
                class="h-10 rounded-xl border bg-background px-3 text-sm"
            >
                <option value="active">شعبهٔ فعال</option>
                <option value="all">همهٔ شعب</option>
            </select>
            <select
                v-model="filters.status"
                class="h-10 rounded-xl border bg-background px-3 text-sm"
            >
                <option value="">همه وضعیت‌ها</option>
                <option value="open_transit">
                    کالای در راه (شامل دریافت جزئی)
                </option>
                <option value="in_transit">در راه</option>
                <option value="partially_received">دریافت جزئی</option>
                <option value="received">دریافت‌شده</option>
                <option value="discrepancy">دارای مغایرت</option>
                <option value="reversed">ابطال‌شده</option>
                <option value="posted">ثبت‌شده</option>
            </select>
            <Button type="submit" class="h-10 rounded-xl">
                <Search class="size-4" /> فیلتر
            </Button>
        </form>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div v-if="transfers.data.length" class="overflow-x-auto">
                <table class="w-full min-w-[1000px] text-right text-sm">
                    <thead
                        class="bg-muted/35 text-[11px] text-muted-foreground"
                    >
                        <tr>
                            <th class="px-5 py-3">انتقال</th>
                            <th class="px-4 py-3">مسیر</th>
                            <th class="px-4 py-3">وضعیت</th>
                            <th class="px-4 py-3">اقلام</th>
                            <th class="px-4 py-3">تاریخ</th>
                            <template v-if="can_view_costs">
                                <th class="px-5 py-3">ارزش</th>
                            </template>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="transfer in transfers.data"
                            :key="transfer.id"
                        >
                            <td
                                class="px-5 py-4 font-mono text-xs font-bold text-primary"
                            >
                                {{ transfer.transfer_number }}
                                <p
                                    class="mt-1 font-sans text-[9px] text-muted-foreground"
                                >
                                    {{ transfer.creator || '—' }}
                                </p>
                            </td>
                            <td class="px-4 py-4 text-xs">
                                {{ transfer.source_warehouse.name }}
                                <span class="mx-1 text-muted-foreground"
                                    >←</span
                                >
                                {{ transfer.destination_warehouse.name }}
                                <p
                                    v-if="transfer.source_branch"
                                    class="mt-1 text-[10px] text-muted-foreground"
                                >
                                    از {{ transfer.source_branch.name }}
                                    <template
                                        v-if="transfer.destination_branch"
                                    >
                                        به
                                        {{ transfer.destination_branch.name }}
                                    </template>
                                </p>
                            </td>
                            <td class="px-4 py-4 text-xs">
                                <span
                                    class="rounded-full px-2 py-1 text-[9px] font-bold"
                                    :class="
                                        transfer.status === 'received'
                                            ? 'bg-emerald-500/10 text-emerald-700'
                                            : transfer.status === 'in_transit'
                                              ? 'bg-sky-500/10 text-sky-700'
                                              : transfer.status ===
                                                  'partially_received'
                                                ? 'bg-amber-500/10 text-amber-700'
                                                : transfer.status ===
                                                    'discrepancy'
                                                  ? 'bg-red-500/10 text-red-700'
                                                  : 'bg-muted text-muted-foreground'
                                    "
                                >
                                    {{ transfer.status_label }}
                                </span>
                                <p
                                    v-if="
                                        transfer.dispatched_at &&
                                        (transfer.status === 'in_transit' ||
                                            transfer.status ===
                                                'partially_received')
                                    "
                                    class="mt-1 text-[9px] text-muted-foreground"
                                >
                                    {{ daysInTransit(transfer.dispatched_at) }}
                                    روز در راه
                                </p>
                                <Link
                                    :href="showTransfer(transfer.id)"
                                    class="mt-2 block text-[10px] font-bold text-primary underline"
                                >
                                    {{
                                        transfer.can_receive
                                            ? 'مشاهده / دریافت'
                                            : 'مشاهده جزئیات'
                                    }}
                                </Link>
                            </td>
                            <td class="px-4 py-4 text-xs">
                                <p class="font-bold">
                                    {{
                                        transfer.items[0]?.product.name ??
                                        transfer.product.name
                                    }}
                                </p>
                                <p
                                    v-if="transfer.items[0]"
                                    class="mt-1 text-[10px] font-semibold tabular-nums"
                                >
                                    {{
                                        quantity.format(
                                            Number(transfer.items[0].quantity),
                                        )
                                    }}
                                    {{ transfer.items[0].product.unit }}
                                </p>
                                <p
                                    class="mt-1 font-mono text-[9px] text-muted-foreground"
                                >
                                    {{
                                        transfer.items[0]?.product.code ??
                                        transfer.product.code
                                    }}
                                    <template v-if="transfer.item_count > 1">
                                        · {{ transfer.item_count }} قلم
                                    </template>
                                </p>
                                <div
                                    v-if="transfer.item_count > 1"
                                    class="mt-2 space-y-1 text-[9px] text-muted-foreground"
                                >
                                    <p
                                        v-for="item in transfer.items.slice(1)"
                                        :key="item.product.id"
                                    >
                                        {{ item.product.name }}:
                                        {{
                                            quantity.format(
                                                Number(item.quantity),
                                            )
                                        }}
                                        {{ item.product.unit }}
                                    </p>
                                </div>
                                <p
                                    v-if="
                                        transfer.status === 'in_transit' ||
                                        transfer.status === 'partially_received'
                                    "
                                    class="mt-2 text-[9px] font-semibold text-sky-700"
                                >
                                    باقی‌مانده در راه:
                                    {{
                                        quantity.format(
                                            transfer.items.reduce(
                                                (sum, item) =>
                                                    sum +
                                                    Number(
                                                        item.remaining_quantity,
                                                    ),
                                                0,
                                            ),
                                        )
                                    }}
                                </p>
                            </td>
                            <td class="px-4 py-4 text-xs">
                                {{
                                    date.format(
                                        new Date(
                                            `${transfer.transfer_date}T12:00:00Z`,
                                        ),
                                    )
                                }}
                            </td>
                            <td
                                v-if="can_view_costs"
                                class="px-5 py-4 text-xs tabular-nums"
                            >
                                {{
                                    money.format(
                                        Number(transfer.total_cost ?? 0),
                                    )
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-else class="px-6 py-16 text-center">
                <ArrowLeftRight class="mx-auto size-10 text-muted-foreground" />
                <p class="mt-4 text-sm font-bold">انتقالی ثبت نشده است</p>
            </div>
            <div
                v-if="transfers.last_page > 1"
                class="flex items-center justify-between border-t px-5 py-4"
            >
                <p class="text-[11px] text-muted-foreground">
                    {{ transfers.from ?? 0 }} تا {{ transfers.to ?? 0 }} از
                    {{ transfers.total }}
                </p>
                <div class="flex items-center gap-1">
                    <Button
                        variant="outline"
                        size="icon-sm"
                        :disabled="!transfers.links[0]?.url"
                        @click="goToPage(transfers.links[0]?.url ?? null)"
                    >
                        <ChevronRight class="size-4" />
                    </Button>
                    <Button
                        v-for="(link, index) in transfers.links.slice(1, -1)"
                        :key="`${link.label}-${index}`"
                        :variant="link.active ? 'default' : 'ghost'"
                        size="icon-sm"
                        :disabled="!link.url"
                        @click="goToPage(link.url)"
                    >
                        {{ pageLabel(link.label) }}
                    </Button>
                    <Button
                        variant="outline"
                        size="icon-sm"
                        :disabled="!transfers.links.at(-1)?.url"
                        @click="goToPage(transfers.links.at(-1)?.url ?? null)"
                    >
                        <ChevronLeft class="size-4" />
                    </Button>
                </div>
            </div>
        </section>
    </div>
</template>
