<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowRight,
    Ban,
    CalendarDays,
    FileText,
    LockKeyhole,
    PencilLine,
    RefreshCw,
    Trash2,
    UserRound,
    Warehouse,
} from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { index as quotationsIndex } from '@/routes/quotations';
import {
    cancel as cancelQuotation,
    convert as convertQuotation,
    destroy as destroyQuotation,
    edit as editQuotation,
} from '@/routes/quotations';
import { show as showSale } from '@/routes/sales';

type QuotationItem = {
    id: number;
    product_code: string | null;
    product_name: string;
    unit: string;
    quantity: string;
    unit_price: string;
    discount_amount: string;
    tax_rate: string;
    tax_amount: string;
    line_total: string;
};

type Reservation = {
    id: number;
    product_code: string | null;
    product_name: string | null;
    quantity: string;
    status: string;
    expires_at: string | null;
};

const props = defineProps<{
    quotation: {
        id: number;
        invoice_number: string;
        invoice_date: string;
        due_date: string | null;
        notes: string | null;
        status: string;
        subtotal: string;
        discount_total: string;
        tax_total: string;
        total: string;
        warehouse: string | null;
        customer: {
            name: string;
            code: string;
            phone: string | null;
        };
        items: QuotationItem[];
    };
    reservations: Reservation[];
    converted_invoice: {
        id: number;
        invoice_number: string;
        status: string;
    } | null;
    can_edit: boolean;
    can_convert: boolean;
    can_cancel: boolean;
    can_delete: boolean;
}>();

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const quantity = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 3,
});
const date = new Intl.DateTimeFormat('fa-IR', {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
    timeZone: 'UTC',
});
const formatDate = (value: string) =>
    date.format(new Date(`${value}T12:00:00Z`));

const statusLabel: Record<string, string> = {
    draft: 'پیش‌نویس',
    confirmed: 'قطعی',
    partially_paid: 'پرداخت جزئی',
    paid: 'پرداخت‌شده',
    cancelled: 'لغوشده',
    reversed: 'برگشت‌خورده',
};
const reservationStatusLabel: Record<string, string> = {
    active: 'فعال',
    consumed: 'مصرف‌شده',
    released: 'آزادشده',
    expired: 'منقضی',
};

const activeReservations = computed(() =>
    props.reservations.filter((reservation) => reservation.status === 'active'),
);
const canConvert = computed(
    () => props.can_convert && activeReservations.value.length > 0,
);

const convert = () => {
    router.post(convertQuotation(props.quotation.id).url, undefined, {
        preserveScroll: true,
    });
};

const cancel = () => {
    if (!window.confirm('این پیش‌فاکتور لغو و رزرو موجودی آن آزاد شود؟')) {
        return;
    }

    router.post(cancelQuotation(props.quotation.id).url);
};

const destroy = () => {
    if (!window.confirm('این پیش‌فاکتور حذف و رزرو موجودی آن آزاد شود؟')) {
        return;
    }

    router.delete(destroyQuotation(props.quotation.id).url);
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'پیش‌فاکتورها', href: quotationsIndex() },
            { title: 'جزئیات پیش‌فاکتور' },
        ],
    },
});
</script>

<template>
    <Head :title="`پیش‌فاکتور ${quotation.invoice_number}`" />

    <div class="mx-auto w-full max-w-6xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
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
                        {{ quotation.customer.name }}
                    </h1>
                    <p
                        dir="ltr"
                        class="mt-2 text-right font-mono text-xs text-muted-foreground"
                    >
                        {{ quotation.invoice_number }}
                    </p>
                    <p class="mt-2 text-xs text-muted-foreground">
                        {{ formatDate(quotation.invoice_date) }} ·
                        {{ statusLabel[quotation.status] ?? quotation.status }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button as-child variant="outline" class="rounded-xl">
                        <Link :href="quotationsIndex()">
                            <ArrowRight class="size-4" />
                            بازگشت
                        </Link>
                    </Button>
                    <Button
                        v-if="can_edit"
                        as-child
                        variant="outline"
                        class="rounded-xl"
                    >
                        <Link :href="editQuotation(quotation.id)">
                            <PencilLine class="size-4" />
                            ویرایش
                        </Link>
                    </Button>
                    <Button
                        v-if="can_cancel"
                        type="button"
                        variant="outline"
                        class="rounded-xl text-amber-700"
                        @click="cancel"
                    >
                        <Ban class="size-4" />
                        لغو پیش‌فاکتور
                    </Button>
                    <Button
                        v-if="can_delete"
                        type="button"
                        variant="outline"
                        class="rounded-xl text-red-600"
                        @click="destroy"
                    >
                        <Trash2 class="size-4" />
                        حذف
                    </Button>
                    <Button
                        v-if="can_convert"
                        type="button"
                        class="rounded-xl"
                        @click="convert"
                    >
                        <RefreshCw class="size-4" />
                        تبدیل به فاکتور
                    </Button>
                </div>
            </div>
        </section>

        <div
            v-if="converted_invoice"
            class="rounded-2xl border border-emerald-500/20 bg-emerald-500/5 p-4 text-xs text-emerald-800 dark:text-emerald-200"
        >
            این پیش‌فاکتور به فاکتور
            <Link
                :href="showSale(converted_invoice.id)"
                class="font-mono font-bold underline"
                dir="ltr"
                >{{ converted_invoice.invoice_number }}</Link
            >
            تبدیل شده است. رزرو آن به فاکتور منتقل شده و هنگام تأیید فاکتور مصرف
            می‌شود.
        </div>

        <div
            v-else
            class="flex items-start gap-2 rounded-2xl border border-primary/15 bg-primary/[.045] p-4 text-xs leading-6 text-muted-foreground"
        >
            <LockKeyhole class="mt-0.5 size-4 shrink-0 text-primary" />
            <p>
                موجودی این پیش‌فاکتور رزرو شده است؛ رزرو فقط موجودی قابل فروش را
                کم می‌کند و هیچ سند حسابداری یا حرکت انباری ایجاد نمی‌کند. حذف
                پیش‌فاکتور، رزرو را آزاد می‌کند.
            </p>
        </div>

        <section class="grid gap-4 md:grid-cols-3">
            <div class="rounded-2xl border bg-card p-4">
                <div class="flex items-center gap-2 text-muted-foreground">
                    <UserRound class="size-4" />
                    <span class="text-xs">مشتری</span>
                </div>
                <p class="mt-2 text-sm font-bold">
                    {{ quotation.customer.name }}
                </p>
                <p class="mt-1 text-xs text-muted-foreground">
                    {{ quotation.customer.code }}
                    <template v-if="quotation.customer.phone">
                        · {{ quotation.customer.phone }}
                    </template>
                </p>
            </div>
            <div class="rounded-2xl border bg-card p-4">
                <div class="flex items-center gap-2 text-muted-foreground">
                    <Warehouse class="size-4" />
                    <span class="text-xs">انبار رزرو</span>
                </div>
                <p class="mt-2 text-sm font-bold">
                    {{ quotation.warehouse ?? '—' }}
                </p>
            </div>
            <div class="rounded-2xl border bg-card p-4">
                <div class="flex items-center gap-2 text-muted-foreground">
                    <CalendarDays class="size-4" />
                    <span class="text-xs">سررسید</span>
                </div>
                <p class="mt-2 text-sm font-bold">
                    {{
                        quotation.due_date
                            ? formatDate(quotation.due_date)
                            : 'بدون سررسید'
                    }}
                </p>
            </div>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">اقلام پیش‌فاکتور</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[800px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">کالا</th>
                            <th class="px-4 py-3">مقدار</th>
                            <th class="px-4 py-3">قیمت واحد</th>
                            <th class="px-4 py-3">تخفیف</th>
                            <th class="px-4 py-3">مالیات</th>
                            <th class="px-4 py-3">جمع</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="item in quotation.items"
                            :key="item.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 text-xs">
                                <p class="font-semibold">
                                    {{ item.product_name }}
                                </p>
                                <p
                                    class="mt-1 font-mono text-[10px] text-muted-foreground"
                                    dir="ltr"
                                >
                                    {{ item.product_code ?? '—' }}
                                </p>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ quantity.format(Number(item.quantity)) }}
                                {{ item.unit }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ money.format(Number(item.unit_price)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ money.format(Number(item.discount_amount)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ money.format(Number(item.tax_amount)) }}
                            </td>
                            <td class="px-4 py-3 text-xs font-bold">
                                {{ money.format(Number(item.line_total)) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div
                class="grid gap-2 border-t px-4 py-4 text-xs sm:ml-auto sm:w-72"
            >
                <div class="flex justify-between">
                    <span class="text-muted-foreground">جمع اقلام</span>
                    <span>{{ money.format(Number(quotation.subtotal)) }}</span>
                </div>
                <div class="flex justify-between">
                    <span class="text-muted-foreground">تخفیف</span>
                    <span class="text-red-600"
                        >−
                        {{
                            money.format(Number(quotation.discount_total))
                        }}</span
                    >
                </div>
                <div class="flex justify-between">
                    <span class="text-muted-foreground">مالیات</span>
                    <span>{{ money.format(Number(quotation.tax_total)) }}</span>
                </div>
                <div
                    class="flex justify-between border-t border-dashed pt-2 text-sm font-black"
                >
                    <span>مبلغ کل</span>
                    <span>{{ money.format(Number(quotation.total)) }}</span>
                </div>
            </div>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">رزروهای موجودی</h2>
                <p class="mt-1 text-xs text-muted-foreground">
                    رزرو فعال، موجودی قابل فروش همان انبار را کاهش می‌دهد.
                </p>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[600px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">کالا</th>
                            <th class="px-4 py-3">کد</th>
                            <th class="px-4 py-3">مقدار رزرو</th>
                            <th class="px-4 py-3">وضعیت</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="reservation in reservations"
                            :key="reservation.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 text-xs">
                                {{ reservation.product_name ?? '—' }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ reservation.product_code ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs font-bold">
                                {{
                                    quantity.format(
                                        Number(reservation.quantity),
                                    )
                                }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    class="rounded-lg px-2 py-1"
                                    :class="
                                        reservation.status === 'active'
                                            ? 'bg-emerald-500/10 text-emerald-700'
                                            : 'bg-muted text-muted-foreground'
                                    "
                                >
                                    {{
                                        reservationStatusLabel[
                                            reservation.status
                                        ] ?? reservation.status
                                    }}
                                </span>
                            </td>
                        </tr>
                        <tr v-if="!reservations.length">
                            <td
                                colspan="4"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                رزروی برای این پیش‌فاکتور ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            v-if="quotation.notes"
            class="rounded-2xl border bg-card p-4 text-xs leading-6"
        >
            <h2 class="mb-2 text-sm font-bold">یادداشت</h2>
            <p class="text-muted-foreground">{{ quotation.notes }}</p>
        </section>
    </div>
</template>
