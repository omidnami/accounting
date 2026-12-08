<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowRight,
    ChevronLeft,
    ChevronRight,
    FileClock,
    FileText,
    Plus,
    Search,
    ShoppingCart,
} from '@lucide/vue';
import { reactive } from 'vue';
import { Button } from '@/components/ui/button';
import {
    create as createQuotation,
    index as quotationsIndex,
    show as showQuotation,
} from '@/routes/quotations';
import { show as showSale } from '@/routes/sales';

type QuotationRow = {
    id: number;
    invoice_number: string;
    invoice_date: string;
    due_date: string | null;
    status: string;
    total: string;
    warehouse: string | null;
    converted_invoice: { id: number; invoice_number: string } | null;
    customer: {
        name: string;
        code: string | null;
        phone: string | null;
    };
};

type PaginationLink = {
    url: string | null;
    label: string;
    active: boolean;
};

const props = defineProps<{
    quotations: {
        data: QuotationRow[];
        current_page: number;
        last_page: number;
        from: number | null;
        to: number | null;
        total: number;
        links: PaginationLink[];
    };
    filters: {
        search: string;
        status: string | null;
    };
    summary: {
        total: number;
        draft: number;
        converted: number;
    };
}>();

const filters = reactive({
    search: props.filters.search,
    status: props.filters.status ?? '',
});

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const date = new Intl.DateTimeFormat('fa-IR', {
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    timeZone: 'UTC',
});
const formatDate = (value: string) =>
    date.format(new Date(`${value}T12:00:00Z`));

const applyFilters = () => {
    router.get(
        quotationsIndex().url,
        {
            search: filters.search.trim() || undefined,
            status: filters.status || undefined,
        },
        { preserveState: true, replace: true },
    );
};

const resetFilters = () => {
    filters.search = '';
    filters.status = '';
    applyFilters();
};

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'پیش‌فاکتورها', href: quotationsIndex() }],
    },
});
</script>

<template>
    <Head title="پیش‌فاکتورها" />

    <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="relative overflow-hidden rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.09)_100%)] p-6 sm:p-8"
        >
            <div
                class="relative flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <FileText class="size-5" />
                        <span class="text-xs font-bold">پیش‌فاکتور</span>
                    </div>
                    <h1 class="text-2xl font-black tracking-tight sm:text-3xl">
                        پیش‌فاکتورها و رزرو موجودی
                    </h1>
                    <p
                        class="mt-2 max-w-2xl text-sm leading-7 text-muted-foreground"
                    >
                        پیش‌فاکتور بدون سند حسابداری و بدون خروج انبار ثبت
                        می‌شود، اما موجودی قابل فروش را رزرو می‌کند. حذف
                        پیش‌فاکتور رزرو را آزاد می‌کند.
                    </p>
                </div>
                <Button as-child class="h-11 w-fit rounded-xl px-5 shadow-md">
                    <Link :href="createQuotation()">
                        <Plus class="size-4" />
                        پیش‌فاکتور جدید
                    </Link>
                </Button>
            </div>
        </section>

        <section class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-2xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">کل پیش‌فاکتورها</p>
                <p class="mt-2 text-2xl font-black">{{ summary.total }}</p>
            </div>
            <div class="rounded-2xl border bg-amber-500/5 p-4">
                <p class="text-xs text-muted-foreground">در انتظار تبدیل</p>
                <p class="mt-2 text-2xl font-black text-amber-700">
                    {{ summary.draft }}
                </p>
            </div>
            <div class="rounded-2xl border bg-emerald-500/5 p-4">
                <p class="text-xs text-muted-foreground">تبدیل‌شده به فاکتور</p>
                <p class="mt-2 text-2xl font-black text-emerald-700">
                    {{ summary.converted }}
                </p>
            </div>
        </section>

        <section class="rounded-2xl border bg-card p-4 shadow-sm">
            <form
                class="grid gap-3 sm:grid-cols-[1fr_180px_auto_auto] sm:items-end"
                @submit.prevent="applyFilters"
            >
                <label class="grid gap-1.5">
                    <span class="text-xs font-medium">جست‌وجو</span>
                    <div class="relative">
                        <Search
                            class="absolute inset-y-0 right-3 my-auto size-4 text-muted-foreground"
                        />
                        <input
                            v-model="filters.search"
                            class="h-10 w-full rounded-xl border bg-background pr-9 pl-3 text-xs"
                            placeholder="شماره، نام یا کد مشتری"
                        />
                    </div>
                </label>
                <label class="grid gap-1.5">
                    <span class="text-xs font-medium">وضعیت</span>
                    <select
                        v-model="filters.status"
                        class="h-10 rounded-xl border bg-background px-3 text-xs"
                    >
                        <option value="">همه</option>
                        <option value="draft">پیش‌نویس</option>
                        <option value="cancelled">لغوشده</option>
                    </select>
                </label>
                <Button type="submit" variant="outline" class="h-10 rounded-xl">
                    اعمال
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    class="h-10 rounded-xl"
                    @click="resetFilters"
                >
                    پاک‌کردن
                </Button>
            </form>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">شماره</th>
                            <th class="px-4 py-3">تاریخ</th>
                            <th class="px-4 py-3">مشتری</th>
                            <th class="px-4 py-3">انبار رزرو</th>
                            <th class="px-4 py-3">مبلغ</th>
                            <th class="px-4 py-3">وضعیت</th>
                            <th class="px-4 py-3">فاکتور</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="quotation in quotations.data"
                            :key="quotation.id"
                            class="border-b last:border-0 hover:bg-muted/20"
                        >
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ quotation.invoice_number }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ formatDate(quotation.invoice_date) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <p class="font-semibold">
                                    {{ quotation.customer.name }}
                                </p>
                                <p
                                    class="mt-1 text-[10px] text-muted-foreground"
                                >
                                    {{ quotation.customer.code ?? '—' }}
                                </p>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ quotation.warehouse ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs font-bold">
                                {{ money.format(Number(quotation.total)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    v-if="quotation.converted_invoice"
                                    class="rounded-lg bg-emerald-500/10 px-2 py-1 text-emerald-700"
                                >
                                    تبدیل‌شده
                                </span>
                                <span
                                    v-else-if="quotation.status === 'cancelled'"
                                    class="rounded-lg bg-slate-500/10 px-2 py-1 text-slate-600"
                                >
                                    لغوشده
                                </span>
                                <span
                                    v-else
                                    class="rounded-lg bg-amber-500/10 px-2 py-1 text-amber-700"
                                >
                                    در انتظار
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <Link
                                    v-if="quotation.converted_invoice"
                                    :href="
                                        showSale(quotation.converted_invoice.id)
                                    "
                                    class="font-mono text-primary hover:underline"
                                    dir="ltr"
                                >
                                    {{
                                        quotation.converted_invoice
                                            .invoice_number
                                    }}
                                </Link>
                                <span v-else class="text-muted-foreground"
                                    >—</span
                                >
                            </td>
                            <td class="px-4 py-3 text-left">
                                <Button
                                    as-child
                                    variant="ghost"
                                    size="sm"
                                    class="rounded-lg"
                                >
                                    <Link :href="showQuotation(quotation.id)">
                                        مشاهده
                                        <ChevronLeft class="size-4" />
                                    </Link>
                                </Button>
                            </td>
                        </tr>
                        <tr v-if="!quotations.data.length">
                            <td
                                colspan="8"
                                class="px-4 py-12 text-center text-xs text-muted-foreground"
                            >
                                <FileClock
                                    class="mx-auto mb-3 size-8 text-muted-foreground/40"
                                />
                                پیش‌فاکتوری ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                v-if="quotations.last_page > 1"
                class="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 text-xs"
            >
                <span class="text-muted-foreground">
                    {{ quotations.from ?? 0 }} تا {{ quotations.to ?? 0 }} از
                    {{ quotations.total }}
                </span>
                <div class="flex flex-wrap gap-1">
                    <Link
                        v-for="link in quotations.links"
                        :key="link.label"
                        :href="link.url ?? ''"
                        class="rounded-lg border px-3 py-1.5"
                        :class="{
                            'bg-primary text-primary-foreground': link.active,
                            'pointer-events-none opacity-40': !link.url,
                        }"
                        v-html="link.label"
                    />
                </div>
                <ArrowRight class="hidden" />
            </div>
        </section>
    </div>
</template>
