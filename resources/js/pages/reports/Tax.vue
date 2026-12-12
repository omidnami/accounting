<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { CalendarClock, ReceiptText } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { tax as taxReport } from '@/routes/reports';

type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
};
type InvoiceRow = {
    id: number;
    invoice_number: string;
    invoice_date: string;
    type: string;
    kind: 'invoice' | 'return';
    direction: 'sales' | 'purchase';
    party_name: string | null;
    party_code: string | null;
    party_tax_id: string | null;
    subtotal: string;
    discount_total: string;
    taxable: string;
    tax_total: string;
    expected_tax: string;
    adjustment: string;
    total: string;
    line_count: number;
    currency_code: string | null;
    exchange_rate: string;
};
type LineRow = {
    invoice_id: number;
    invoice_number: string;
    invoice_date: string;
    type: string;
    direction: 'sales' | 'purchase';
    product_code: string | null;
    product_name: string;
    unit: string;
    quantity: string;
    unit_price: string;
    gross: string;
    discount: string;
    taxable: string;
    tax_rate: string;
    tax_amount: string;
    expected_tax: string;
    adjustment: string;
};

const props = defineProps<{
    filters: {
        from: string;
        to: string;
        direction: 'sales' | 'purchase' | null;
        branch_scope: 'active' | 'all';
        active_branch_id: number;
    };
    branch: { id: number; name: string };
    branches: Array<{ id: number; code: string; name: string }>;
    can_aggregate_branches: boolean;
    report: {
        summary: {
            taxable_sales: string;
            taxable_purchases: string;
            output_tax: string;
            input_tax: string;
            net_tax: string;
            net_tax_direction: 'payable' | 'receivable';
            sales_adjustments: string;
            purchase_adjustments: string;
            invoice_count: number;
            return_count: number;
            line_count: number;
        };
        rates: Array<{
            tax_rate: string;
            taxable: string;
            tax_amount: string;
        }>;
        invoices: Paginated<InvoiceRow>;
        lines: Paginated<LineRow>;
    };
}>();

const from = ref(props.filters.from);
const to = ref(props.filters.to);
const direction = ref(props.filters.direction ?? '');
const branchScope = ref<'active' | 'all'>(props.filters.branch_scope);

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});
const count = new Intl.NumberFormat('fa-IR');
const formatMoney = (value: string | null) =>
    value === null ? '—' : money.format(Number(value));
const formatNumber = (value: string | number) => count.format(Number(value));

const typeLabels: Record<string, string> = {
    sales: 'فروش',
    sales_return: 'برگشت فروش',
    purchase: 'خرید',
    purchase_return: 'برگشت خرید',
};

const applyFilters = () => {
    router.get(
        taxReport(),
        {
            from: from.value,
            to: to.value,
            direction: direction.value || undefined,
            branch_scope: branchScope.value,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

const changePage = (key: 'invoice_page' | 'line_page', page: number) => {
    if (page < 1) {
        return;
    }

    router.get(
        taxReport(),
        {
            from: props.filters.from,
            to: props.filters.to,
            direction: props.filters.direction ?? undefined,
            branch_scope: props.filters.branch_scope,
            invoice_page:
                key === 'invoice_page'
                    ? page
                    : props.report.invoices.current_page,
            line_page:
                key === 'line_page' ? page : props.report.lines.current_page,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'گزارش مالیات',
                href: taxReport(),
            },
        ],
    },
});
</script>

<template>
    <Head title="گزارش مالیات خرید و فروش" />

    <div class="space-y-6 p-4 sm:p-6">
        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="flex items-start gap-3">
                <span
                    class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
                >
                    <ReceiptText class="size-5" />
                </span>
                <div>
                    <h1 class="text-lg font-bold">گزارش مالیات</h1>
                    <p class="mt-1 text-xs text-muted-foreground">
                        مالیات فروش، خرید، برگشت‌ها، تخفیف و تعدیل در سطح سند و
                        ردیف —
                        {{
                            props.filters.branch_scope === 'all'
                                ? 'همهٔ شعبه‌ها'
                                : `شعبهٔ ${props.branch.name}`
                        }}
                    </p>
                </div>
            </div>
        </div>

        <form
            class="flex flex-wrap items-end gap-3 rounded-2xl border bg-card p-4"
            @submit.prevent="applyFilters"
        >
            <label
                v-if="branches.length > 1 && can_aggregate_branches"
                class="grid gap-1.5"
            >
                <span class="text-xs font-semibold text-muted-foreground"
                    >دامنهٔ شعبه</span
                >
                <select
                    v-model="branchScope"
                    class="h-10 rounded-xl border bg-background px-3 text-sm"
                >
                    <option value="active">شعبهٔ فعال</option>
                    <option value="all">تجمیعی همهٔ شعبه‌ها</option>
                </select>
            </label>
            <div class="grid gap-1.5">
                <label class="text-[10px] text-muted-foreground"
                    >از تاریخ</label
                >
                <JalaliDatePicker v-model="from" />
            </div>
            <div class="grid gap-1.5">
                <label class="text-[10px] text-muted-foreground"
                    >تا تاریخ</label
                >
                <JalaliDatePicker v-model="to" />
            </div>
            <div class="grid gap-1.5">
                <label class="text-[10px] text-muted-foreground">نوع</label>
                <select
                    v-model="direction"
                    class="h-10 rounded-xl border bg-background px-3 text-sm"
                >
                    <option value="">فروش و خرید</option>
                    <option value="sales">فقط فروش</option>
                    <option value="purchase">فقط خرید</option>
                </select>
            </div>
            <Button type="submit">
                <CalendarClock class="size-4" />
                اعمال
            </Button>
        </form>

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-2xl border bg-card p-4">
                <p class="text-[10px] text-muted-foreground">مالیات فروش</p>
                <p class="mt-2 text-lg font-bold">
                    {{ formatMoney(props.report.summary.output_tax) }}
                </p>
                <p class="mt-1 text-[10px] text-muted-foreground">
                    مأخذ: {{ formatMoney(props.report.summary.taxable_sales) }}
                </p>
            </div>
            <div class="rounded-2xl border bg-card p-4">
                <p class="text-[10px] text-muted-foreground">مالیات خرید</p>
                <p class="mt-2 text-lg font-bold">
                    {{ formatMoney(props.report.summary.input_tax) }}
                </p>
                <p class="mt-1 text-[10px] text-muted-foreground">
                    مأخذ:
                    {{ formatMoney(props.report.summary.taxable_purchases) }}
                </p>
            </div>
            <div class="rounded-2xl border bg-card p-4">
                <p class="text-[10px] text-muted-foreground">
                    {{
                        props.report.summary.net_tax_direction === 'payable'
                            ? 'مالیات قابل پرداخت'
                            : 'مالیات قابل دریافت'
                    }}
                </p>
                <p
                    class="mt-2 text-lg font-bold"
                    :class="
                        props.report.summary.net_tax_direction === 'payable'
                            ? 'text-red-600'
                            : 'text-emerald-600'
                    "
                >
                    {{ formatMoney(props.report.summary.net_tax) }}
                </p>
            </div>
            <div class="rounded-2xl border bg-card p-4">
                <p class="text-[10px] text-muted-foreground">تعدیل مالیات</p>
                <p class="mt-2 text-lg font-bold">
                    {{
                        formatMoney(
                            String(
                                Number(props.report.summary.sales_adjustments) +
                                    Number(
                                        props.report.summary
                                            .purchase_adjustments,
                                    ),
                            ),
                        )
                    }}
                </p>
                <p class="mt-1 text-[10px] text-muted-foreground">
                    {{ formatNumber(props.report.summary.invoice_count) }} سند ·
                    {{ formatNumber(props.report.summary.line_count) }} ردیف
                </p>
            </div>
        </div>

        <section class="rounded-2xl border bg-card p-4">
            <h2 class="mb-3 text-sm font-bold">تفکیک نرخ مالیات</h2>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[520px] text-right text-sm">
                    <thead class="border-b text-xs text-muted-foreground">
                        <tr>
                            <th class="py-2">نرخ</th>
                            <th class="py-2">مأخذ مالیات</th>
                            <th class="py-2">مبلغ مالیات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="rate in props.report.rates"
                            :key="rate.tax_rate"
                            class="border-b last:border-0"
                        >
                            <td class="py-2">{{ rate.tax_rate }}٪</td>
                            <td class="py-2">
                                {{ formatMoney(rate.taxable) }}
                            </td>
                            <td class="py-2">
                                {{ formatMoney(rate.tax_amount) }}
                            </td>
                        </tr>
                        <tr v-if="!props.report.rates.length">
                            <td
                                colspan="3"
                                class="py-6 text-center text-xs text-muted-foreground"
                            >
                                داده‌ای در این بازه نیست.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">سطح سند</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1100px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-3 py-2">تاریخ</th>
                            <th class="px-3 py-2">شماره</th>
                            <th class="px-3 py-2">نوع</th>
                            <th class="px-3 py-2">طرف‌حساب</th>
                            <th class="px-3 py-2">کد مالیاتی</th>
                            <th class="px-3 py-2">مأخذ</th>
                            <th class="px-3 py-2">مالیات</th>
                            <th class="px-3 py-2">تعدیل</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in props.report.invoices.data"
                            :key="row.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-3 py-2 text-xs">
                                {{ row.invoice_date }}
                            </td>
                            <td class="px-3 py-2 font-mono text-xs" dir="ltr">
                                {{ row.invoice_number }}
                            </td>
                            <td class="px-3 py-2 text-xs">
                                {{ typeLabels[row.type] ?? row.type }}
                            </td>
                            <td class="px-3 py-2 text-xs">
                                {{ row.party_name ?? '—' }}
                            </td>
                            <td class="px-3 py-2 font-mono text-xs" dir="ltr">
                                {{ row.party_tax_id ?? '—' }}
                            </td>
                            <td class="px-3 py-2">
                                {{ formatMoney(row.taxable) }}
                            </td>
                            <td class="px-3 py-2">
                                {{ formatMoney(row.tax_total) }}
                            </td>
                            <td
                                class="px-3 py-2"
                                :class="
                                    Number(row.adjustment) === 0
                                        ? ''
                                        : 'font-semibold text-amber-600'
                                "
                            >
                                {{ formatMoney(row.adjustment) }}
                            </td>
                        </tr>
                        <tr v-if="!props.report.invoices.data.length">
                            <td
                                colspan="8"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                سندی در این بازه پیدا نشد.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div
                class="flex items-center justify-between border-t px-4 py-3 text-xs text-muted-foreground"
            >
                <span>
                    {{ formatNumber(props.report.invoices.total) }} سند
                </span>
                <div class="flex gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="props.report.invoices.current_page <= 1"
                        @click="
                            changePage(
                                'invoice_page',
                                props.report.invoices.current_page - 1,
                            )
                        "
                    >
                        قبلی
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="
                            props.report.invoices.current_page >=
                            props.report.invoices.last_page
                        "
                        @click="
                            changePage(
                                'invoice_page',
                                props.report.invoices.current_page + 1,
                            )
                        "
                    >
                        بعدی
                    </Button>
                </div>
            </div>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">سطح ردیف</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1100px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-3 py-2">سند</th>
                            <th class="px-3 py-2">کالا</th>
                            <th class="px-3 py-2">مقدار</th>
                            <th class="px-3 py-2">تخفیف</th>
                            <th class="px-3 py-2">مأخذ</th>
                            <th class="px-3 py-2">نرخ</th>
                            <th class="px-3 py-2">مالیات</th>
                            <th class="px-3 py-2">تعدیل</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in props.report.lines.data"
                            :key="`${row.invoice_id}-${row.product_code}-${row.tax_rate}`"
                            class="border-b last:border-0"
                        >
                            <td class="px-3 py-2 font-mono text-xs" dir="ltr">
                                {{ row.invoice_number }}
                            </td>
                            <td class="px-3 py-2 text-xs">
                                {{ row.product_name }}
                            </td>
                            <td class="px-3 py-2 text-xs">
                                {{ formatNumber(row.quantity) }} {{ row.unit }}
                            </td>
                            <td class="px-3 py-2">
                                {{ formatMoney(row.discount) }}
                            </td>
                            <td class="px-3 py-2">
                                {{ formatMoney(row.taxable) }}
                            </td>
                            <td class="px-3 py-2 text-xs">
                                {{ row.tax_rate }}٪
                            </td>
                            <td class="px-3 py-2">
                                {{ formatMoney(row.tax_amount) }}
                            </td>
                            <td
                                class="px-3 py-2"
                                :class="
                                    Number(row.adjustment) === 0
                                        ? ''
                                        : 'font-semibold text-amber-600'
                                "
                            >
                                {{ formatMoney(row.adjustment) }}
                            </td>
                        </tr>
                        <tr v-if="!props.report.lines.data.length">
                            <td
                                colspan="8"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                ردیفی در این بازه پیدا نشد.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div
                class="flex items-center justify-between border-t px-4 py-3 text-xs text-muted-foreground"
            >
                <span>{{ formatNumber(props.report.lines.total) }} ردیف</span>
                <div class="flex gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="props.report.lines.current_page <= 1"
                        @click="
                            changePage(
                                'line_page',
                                props.report.lines.current_page - 1,
                            )
                        "
                    >
                        قبلی
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="
                            props.report.lines.current_page >=
                            props.report.lines.last_page
                        "
                        @click="
                            changePage(
                                'line_page',
                                props.report.lines.current_page + 1,
                            )
                        "
                    >
                        بعدی
                    </Button>
                </div>
            </div>
        </section>
    </div>
</template>
