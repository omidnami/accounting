<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowRight,
    BadgeCheck,
    Building2,
    Hash,
    Landmark,
    Package,
    Printer,
    Save,
    Scale,
    ShieldAlert,
    Warehouse as WarehouseIcon,
} from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { edit as editBranch, index as branchesIndex } from '@/routes/branches';
import { edit as documentNumbering } from '@/routes/document-numbering-settings';
import { edit as printSettings } from '@/routes/print-settings';
import { index as treasuryAccountsIndex } from '@/routes/treasury-accounts';
import { index as warehousesIndex } from '@/routes/warehouses';

type TreasuryAccountRow = {
    id: number;
    code: string;
    name: string;
    type: 'cash' | 'bank' | 'card';
    type_label: string;
    is_default: boolean;
    is_active: boolean;
    gl_account: {
        code: string | null;
        name: string | null;
    };
};

type WarehouseRow = {
    id: number;
    code: string;
    name: string;
    is_default: boolean;
    is_active: boolean;
    activated_on: string | null;
    movements_count: number;
    balances_count: number;
};

type SequenceRow = {
    id: number;
    document_type: string;
    document_type_label: string;
    prefix: string;
    pattern: string;
    next_number: number;
    padding: number;
    is_active: boolean;
    preview: string;
};

const props = defineProps<{
    branch: {
        id: number;
        code: string;
        name: string;
        phone: string | null;
        address: string | null;
        is_default: boolean;
        status: 'draft' | 'active' | 'inactive';
        status_label: string;
        opening_status: 'pending' | 'zero_opening' | 'posted';
        opening_status_label: string;
        activated_on: string | null;
        valuation_method: 'moving_average' | 'fifo';
        valuation_locked: boolean;
        allow_negative_cash: boolean;
        allow_negative_bank: boolean;
    };
    valuation: {
        locked: boolean;
        locked_since: string | null;
        current_fiscal_year_id: number | null;
        current_fiscal_year_title: string | null;
        exception_available: boolean;
        blockers: string[];
        changed_in_current_year: boolean;
        last_changed_at: string | null;
    };
    valuation_methods: Array<{
        value: 'moving_average' | 'fifo';
        label: string;
    }>;
    treasury: {
        accounts: TreasuryAccountRow[];
        defaults: {
            cash: number | null;
            bank: number | null;
            card: number | null;
        };
        types: Array<{ value: string; label: string }>;
    };
    warehouses: WarehouseRow[];
    numbering: {
        fiscal_year_title: string | null;
        sequences: SequenceRow[];
    };
    print: {
        format: string;
        paper_width_mm: number;
        copies: number;
        header_note: string | null;
        formats: Array<{
            value: string;
            label: string;
            is_thermal: boolean;
        }>;
    };
    update_url: string;
}>();

const form = useForm({
    valuation_method: props.branch.valuation_method,
    allow_negative_cash: props.branch.allow_negative_cash,
    allow_negative_bank: props.branch.allow_negative_bank,
    default_cash_account_id: props.treasury.defaults.cash?.toString() ?? '',
    default_bank_account_id: props.treasury.defaults.bank?.toString() ?? '',
    default_card_account_id: props.treasury.defaults.card?.toString() ?? '',
    invoice_print_format: props.print.format,
    thermal_copies: props.print.copies,
    invoice_header_note: props.print.header_note ?? '',
    valuation_change_approved: false,
    valuation_change_reason: '',
});

const branchError = computed(
    () => (form.errors as Record<string, string>).branch,
);
const valuationChanged = computed(
    () => form.valuation_method !== props.branch.valuation_method,
);
const accountsFor = (type: TreasuryAccountRow['type']) =>
    props.treasury.accounts.filter(
        (account) => account.type === type && account.is_active,
    );
const defaultAccountError = (type: 'cash' | 'bank' | 'card') =>
    (form.errors as Record<string, string>)[`default_${type}_account_id`] ?? '';
const submit = () => {
    form.transform((data) => ({
        ...data,
        default_cash_account_id:
            data.default_cash_account_id === ''
                ? null
                : Number(data.default_cash_account_id),
        default_bank_account_id:
            data.default_bank_account_id === ''
                ? null
                : Number(data.default_bank_account_id),
        default_card_account_id:
            data.default_card_account_id === ''
                ? null
                : Number(data.default_card_account_id),
        thermal_copies: Number(data.thermal_copies),
    })).patch(props.update_url, { preserveScroll: true });
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'شعبه‌ها', href: branchesIndex() },
            { title: 'تنظیمات شعبه' },
        ],
    },
});
</script>

<template>
    <Head :title="`تنظیمات ${branch.name}`" />

    <div class="mx-auto w-full max-w-6xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.09)_100%)] p-6 sm:p-8"
        >
            <div
                class="flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <Building2 class="size-5" />
                        <span class="text-xs font-bold">تنظیمات شعبه</span>
                    </div>
                    <h1 class="text-2xl font-black sm:text-3xl">
                        {{ branch.name }}
                    </h1>
                    <p
                        class="mt-2 flex flex-wrap items-center gap-2 text-sm text-muted-foreground"
                    >
                        <span class="font-mono">{{ branch.code }}</span>
                        <span>·</span>
                        <span>{{ branch.status_label }}</span>
                        <span>·</span>
                        <span>{{ branch.opening_status_label }}</span>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button as-child variant="outline" class="rounded-xl">
                        <Link :href="editBranch(branch.id)">
                            ویرایش اطلاعات پایه
                        </Link>
                    </Button>
                    <Button as-child variant="outline" class="rounded-xl">
                        <Link :href="branchesIndex()">
                            <ArrowRight class="size-4" /> بازگشت
                        </Link>
                    </Button>
                </div>
            </div>
        </section>

        <div
            v-if="branchError"
            class="flex items-start gap-2 rounded-xl border border-red-500/20 bg-red-500/10 px-4 py-3 text-xs text-red-700"
        >
            <ShieldAlert class="mt-0.5 size-4 shrink-0" />
            {{ branchError }}
        </div>

        <form class="space-y-5" @submit.prevent="submit">
            <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="mb-5 flex items-start gap-3">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-primary/10 text-primary"
                    >
                        <Scale class="size-5" />
                    </span>
                    <div>
                        <h2 class="text-base font-black">ارزش‌گذاری</h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            روش ارزش‌گذاری موجودی این شعبه.
                        </p>
                    </div>
                </div>
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="valuation_method">روش ارزش‌گذاری</Label>
                        <select
                            id="valuation_method"
                            v-model="form.valuation_method"
                            :disabled="
                                valuation.locked &&
                                !valuation.exception_available
                            "
                            class="h-11 rounded-xl border border-input bg-background px-3 text-sm disabled:opacity-60"
                        >
                            <option
                                v-for="method in valuation_methods"
                                :key="method.value"
                                :value="method.value"
                            >
                                {{ method.label }}
                            </option>
                        </select>
                        <InputError :message="form.errors.valuation_method" />
                    </div>
                    <div
                        class="rounded-xl border border-border/70 bg-muted/20 p-4 text-xs leading-6 text-muted-foreground"
                    >
                        <template v-if="valuation.locked">
                            <span class="font-semibold text-foreground">
                                روش ارزش‌گذاری قفل است.
                            </span>
                            <span v-if="valuation.locked_since">
                                از تاریخ {{ valuation.locked_since }} گردش انبار
                                ثبت شده است.
                            </span>
                            <div
                                v-if="!valuation.exception_available"
                                class="mt-3 rounded-lg border border-amber-500/20 bg-amber-500/10 p-3 text-amber-800"
                            >
                                <p class="mb-1 font-semibold">
                                    استثنای سال جدید فعال نیست:
                                </p>
                                <ul class="list-inside list-disc space-y-1">
                                    <li
                                        v-for="blocker in valuation.blockers"
                                        :key="blocker"
                                    >
                                        {{ blocker }}
                                    </li>
                                </ul>
                            </div>
                            <div v-else class="mt-3 space-y-3">
                                <p class="font-semibold text-emerald-700">
                                    استثنای سال مالی جدید
                                    {{ valuation.current_fiscal_year_title }}
                                    در دسترس است.
                                </p>
                                <label class="flex items-start gap-2">
                                    <input
                                        v-model="form.valuation_change_approved"
                                        type="checkbox"
                                        class="mt-1 size-4 rounded border-input"
                                    />
                                    <span>
                                        تأیید مدیر مالی برای تغییر روش در سال
                                        جدید
                                        <span
                                            v-if="valuationChanged"
                                            class="font-semibold text-foreground"
                                        >
                                            (برای این تغییر الزامی است)
                                        </span>
                                    </span>
                                </label>
                                <div class="grid gap-1.5">
                                    <Label for="valuation_change_reason">
                                        دلیل تغییر
                                    </Label>
                                    <textarea
                                        id="valuation_change_reason"
                                        v-model="form.valuation_change_reason"
                                        rows="2"
                                        class="w-full rounded-xl border bg-background px-3 py-2 text-sm"
                                        placeholder="حداقل ۱۰ نویسه"
                                    />
                                    <InputError
                                        :message="
                                            form.errors.valuation_change_reason
                                        "
                                    />
                                </div>
                                <InputError
                                    :message="
                                        form.errors.valuation_change_approved
                                    "
                                />
                            </div>
                            <p
                                v-if="valuation.last_changed_at"
                                class="mt-2 text-[10px]"
                            >
                                آخرین تغییر روش:
                                {{ valuation.last_changed_at }}
                            </p>
                        </template>
                        <template v-else>
                            تا قبل از اولین گردش انبار، روش ارزش‌گذاری قابل
                            تغییر است. پس از ثبت اولین گردش، قفل می‌شود.
                        </template>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="mb-5 flex items-start gap-3">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-700"
                    >
                        <Landmark class="size-5" />
                    </span>
                    <div>
                        <h2 class="text-base font-black">خزانه</h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            حساب‌های پیش‌فرض و سیاست منفی‌شدن صندوق/بانک.
                        </p>
                    </div>
                </div>

                <div class="grid gap-4 md:grid-cols-3">
                    <div class="grid gap-2">
                        <Label for="default-cash-account">صندوق پیش‌فرض</Label>
                        <select
                            id="default-cash-account"
                            v-model="form.default_cash_account_id"
                            class="h-11 rounded-xl border border-input bg-background px-3 text-sm"
                        >
                            <option value="">بدون پیش‌فرض</option>
                            <option
                                v-for="account in accountsFor('cash')"
                                :key="account.id"
                                :value="account.id.toString()"
                            >
                                {{ account.name }} — {{ account.code }}
                            </option>
                        </select>
                        <InputError :message="defaultAccountError('cash')" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="default-bank-account">بانک پیش‌فرض</Label>
                        <select
                            id="default-bank-account"
                            v-model="form.default_bank_account_id"
                            class="h-11 rounded-xl border border-input bg-background px-3 text-sm"
                        >
                            <option value="">بدون پیش‌فرض</option>
                            <option
                                v-for="account in accountsFor('bank')"
                                :key="account.id"
                                :value="account.id.toString()"
                            >
                                {{ account.name }} — {{ account.code }}
                            </option>
                        </select>
                        <InputError :message="defaultAccountError('bank')" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="default-card-account">کارت پیش‌فرض</Label>
                        <select
                            id="default-card-account"
                            v-model="form.default_card_account_id"
                            class="h-11 rounded-xl border border-input bg-background px-3 text-sm"
                        >
                            <option value="">بدون پیش‌فرض</option>
                            <option
                                v-for="account in accountsFor('card')"
                                :key="account.id"
                                :value="account.id.toString()"
                            >
                                {{ account.name }} — {{ account.code }}
                            </option>
                        </select>
                        <InputError :message="defaultAccountError('card')" />
                    </div>
                </div>

                <div class="mt-5 grid gap-3 md:grid-cols-2">
                    <label
                        class="flex items-start gap-3 rounded-xl border border-border/70 bg-muted/20 p-4"
                    >
                        <input
                            v-model="form.allow_negative_cash"
                            type="checkbox"
                            class="mt-1 size-4 rounded border-input"
                        />
                        <span>
                            <span class="block text-sm font-semibold">
                                اجازهٔ منفی‌شدن صندوق
                            </span>
                            <span
                                class="mt-1 block text-xs leading-6 text-muted-foreground"
                            >
                                اگر خاموش باشد، ثبت سند خروجی که موجودی صندوق را
                                منفی کند رد می‌شود.
                            </span>
                        </span>
                    </label>
                    <label
                        class="flex items-start gap-3 rounded-xl border border-border/70 bg-muted/20 p-4"
                    >
                        <input
                            v-model="form.allow_negative_bank"
                            type="checkbox"
                            class="mt-1 size-4 rounded border-input"
                        />
                        <span>
                            <span class="block text-sm font-semibold">
                                اجازهٔ منفی‌شدن بانک/کارت
                            </span>
                            <span
                                class="mt-1 block text-xs leading-6 text-muted-foreground"
                            >
                                این تنظیم مستقل از صندوق است و حساب‌های بانکی و
                                کارتی را کنترل می‌کند.
                            </span>
                        </span>
                    </label>
                </div>
                <InputError :message="form.errors.allow_negative_cash" />
                <InputError :message="form.errors.allow_negative_bank" />

                <div
                    v-if="treasury.accounts.length"
                    class="mt-5 overflow-hidden rounded-xl border"
                >
                    <table class="w-full text-right text-xs">
                        <thead class="bg-muted/40 text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2 font-semibold">حساب</th>
                                <th class="px-3 py-2 font-semibold">نوع</th>
                                <th class="px-3 py-2 font-semibold">
                                    حساب دفتر کل
                                </th>
                                <th class="px-3 py-2 font-semibold">وضعیت</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="account in treasury.accounts"
                                :key="account.id"
                                class="border-t"
                            >
                                <td class="px-3 py-2">
                                    <span class="font-semibold">
                                        {{ account.name }}
                                    </span>
                                    <span
                                        class="mr-1 font-mono text-[10px] text-muted-foreground"
                                    >
                                        {{ account.code }}
                                    </span>
                                </td>
                                <td class="px-3 py-2">
                                    {{ account.type_label }}
                                </td>
                                <td class="px-3 py-2 font-mono text-[10px]">
                                    {{ account.gl_account.code ?? '—' }}
                                </td>
                                <td class="px-3 py-2">
                                    <span
                                        class="rounded-full px-2 py-1 text-[9px] font-bold"
                                        :class="
                                            account.is_default
                                                ? 'bg-primary/10 text-primary'
                                                : account.is_active
                                                  ? 'bg-emerald-500/10 text-emerald-700'
                                                  : 'bg-red-500/10 text-red-700'
                                        "
                                    >
                                        {{
                                            account.is_default
                                                ? 'پیش‌فرض'
                                                : account.is_active
                                                  ? 'فعال'
                                                  : 'غیرفعال'
                                        }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="mt-4">
                    <Button
                        as-child
                        variant="outline"
                        size="sm"
                        class="rounded-xl"
                    >
                        <Link :href="treasuryAccountsIndex()">
                            مدیریت حساب‌های خزانه
                        </Link>
                    </Button>
                </div>
            </section>

            <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="mb-5 flex items-start gap-3">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-sky-500/10 text-sky-700"
                    >
                        <Printer class="size-5" />
                    </span>
                    <div>
                        <h2 class="text-base font-black">چاپ فاکتور</h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            قالب، تعداد نسخه و سربرگ فاکتورهای این شعبه.
                        </p>
                    </div>
                </div>
                <div class="grid gap-4 md:grid-cols-3">
                    <div class="grid gap-2">
                        <Label for="invoice_print_format">قالب چاپ</Label>
                        <select
                            id="invoice_print_format"
                            v-model="form.invoice_print_format"
                            class="h-11 rounded-xl border border-input bg-background px-3 text-sm"
                        >
                            <option
                                v-for="format in print.formats"
                                :key="format.value"
                                :value="format.value"
                            >
                                {{ format.label }}
                            </option>
                        </select>
                        <InputError
                            :message="form.errors.invoice_print_format"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="thermal_copies">تعداد نسخه</Label>
                        <Input
                            id="thermal_copies"
                            v-model="form.thermal_copies"
                            type="number"
                            min="1"
                            max="5"
                            class="h-11 rounded-xl"
                        />
                        <InputError :message="form.errors.thermal_copies" />
                    </div>
                    <div class="grid gap-2 md:col-span-3">
                        <Label for="invoice_header_note">سربرگ فاکتور</Label>
                        <Input
                            id="invoice_header_note"
                            v-model="form.invoice_header_note"
                            class="h-11 rounded-xl"
                            placeholder="متن اختیاری روی فاکتور"
                        />
                        <InputError
                            :message="form.errors.invoice_header_note"
                        />
                    </div>
                </div>
                <div class="mt-4">
                    <Button
                        as-child
                        variant="outline"
                        size="sm"
                        class="rounded-xl"
                    >
                        <Link :href="printSettings()">
                            تنظیمات کامل چاپ و Print Agent
                        </Link>
                    </Button>
                </div>
            </section>

            <div class="flex justify-end">
                <Button
                    type="submit"
                    class="h-11 rounded-xl px-6"
                    :disabled="form.processing"
                >
                    <Spinner v-if="form.processing" />
                    <Save v-else class="size-4" />
                    ذخیره تنظیمات
                </Button>
            </div>
        </form>

        <section class="grid gap-5 lg:grid-cols-2">
            <article class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="mb-4 flex items-start gap-3">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-amber-500/10 text-amber-700"
                    >
                        <WarehouseIcon class="size-5" />
                    </span>
                    <div>
                        <h2 class="text-base font-black">انبارها</h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            {{ warehouses.length }} انبار برای این شعبه.
                        </p>
                    </div>
                </div>
                <div class="space-y-2">
                    <div
                        v-for="warehouse in warehouses"
                        :key="warehouse.id"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border/70 bg-muted/20 px-3 py-2 text-xs"
                    >
                        <div>
                            <span class="font-semibold">{{
                                warehouse.name
                            }}</span>
                            <span
                                class="mr-2 font-mono text-[10px] text-muted-foreground"
                            >
                                {{ warehouse.code }}
                            </span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span
                                v-if="warehouse.is_default"
                                class="rounded-full bg-primary/10 px-2 py-1 text-[9px] font-bold text-primary"
                            >
                                پیش‌فرض
                            </span>
                            <span
                                class="rounded-full px-2 py-1 text-[9px] font-bold"
                                :class="
                                    warehouse.is_active
                                        ? 'bg-emerald-500/10 text-emerald-700'
                                        : 'bg-red-500/10 text-red-700'
                                "
                            >
                                {{ warehouse.is_active ? 'فعال' : 'غیرفعال' }}
                            </span>
                            <span class="text-[10px] text-muted-foreground">
                                {{ warehouse.movements_count }} گردش
                            </span>
                        </div>
                    </div>
                    <p
                        v-if="warehouses.length === 0"
                        class="rounded-xl border border-dashed px-3 py-5 text-center text-xs text-muted-foreground"
                    >
                        انباری ثبت نشده است.
                    </p>
                </div>
                <div class="mt-4">
                    <Button
                        as-child
                        variant="outline"
                        size="sm"
                        class="rounded-xl"
                    >
                        <Link :href="warehousesIndex()">
                            <Package class="size-3.5" /> مدیریت انبارها
                        </Link>
                    </Button>
                    <p class="mt-2 text-[10px] leading-5 text-muted-foreground">
                        صفحهٔ مدیریت انبارها بر اساس شعبهٔ فعال هدر کار می‌کند.
                    </p>
                </div>
            </article>

            <article class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="mb-4 flex items-start gap-3">
                    <span
                        class="flex size-10 items-center justify-center rounded-xl bg-violet-500/10 text-violet-700"
                    >
                        <Hash class="size-5" />
                    </span>
                    <div>
                        <h2 class="text-base font-black">شماره‌گذاری</h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            سال مالی
                            {{ numbering.fiscal_year_title ?? 'نامشخص' }}؛
                            شمارهٔ بعدی هر نوع سند.
                        </p>
                    </div>
                </div>
                <div class="max-h-72 space-y-1 overflow-y-auto">
                    <div
                        v-for="sequence in numbering.sequences"
                        :key="sequence.id"
                        class="flex items-center justify-between gap-2 rounded-lg border border-border/60 px-3 py-2 text-[11px]"
                    >
                        <span class="font-semibold">
                            {{ sequence.document_type_label }}
                        </span>
                        <span class="font-mono text-muted-foreground" dir="ltr">
                            {{ sequence.preview }}
                        </span>
                        <span
                            class="rounded-full px-2 py-0.5 text-[9px] font-bold"
                            :class="
                                sequence.is_active
                                    ? 'bg-emerald-500/10 text-emerald-700'
                                    : 'bg-red-500/10 text-red-700'
                            "
                        >
                            {{ sequence.is_active ? 'فعال' : 'غیرفعال' }}
                        </span>
                    </div>
                    <p
                        v-if="numbering.sequences.length === 0"
                        class="rounded-xl border border-dashed px-3 py-5 text-center text-xs text-muted-foreground"
                    >
                        شماره‌گذاری سال مالی جاری برای این شعبه ثبت نشده است.
                    </p>
                </div>
                <div class="mt-4">
                    <Button
                        as-child
                        variant="outline"
                        size="sm"
                        class="rounded-xl"
                    >
                        <Link :href="documentNumbering()">
                            <BadgeCheck class="size-3.5" /> تنظیم شماره‌گذاری
                        </Link>
                    </Button>
                </div>
            </article>
        </section>
    </div>
</template>
