<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowLeftRight, Plus, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    index as treasuryAllocations,
    store as storeAllocation,
} from '@/routes/treasury-allocations';
import { options as allocationOptions } from '@/routes/treasury-allocations';

type PartyOption = { party_id: number; code: string; name: string };
type Advance = {
    id: number;
    number: string;
    date: string;
    amount: string;
    unallocated: string;
};
type OpenInvoice = {
    id: number;
    number: string;
    date: string;
    total: string;
    outstanding: string;
};
type AllocationLine = {
    source_id: string;
    invoice_id: string;
    amount: string;
};

const props = defineProps<{
    defaults: { allocation_date: string; submission_token: string };
    fiscal_year: { title: string; starts_on: string; ends_on: string };
    branch: { id: number; name: string };
    customers: PartyOption[];
    suppliers: PartyOption[];
    batches: Array<{
        id: number;
        allocation_date: string;
        direction: 'customer' | 'supplier';
        party_name: string | null;
        amount: string;
        lines_count: number;
        document_numbers: string[];
    }>;
}>();

const direction = ref<'customer' | 'supplier'>('customer');
const partyId = ref('');
const allocationDate = ref(props.defaults.allocation_date);
const advances = ref<Advance[]>([]);
const invoices = ref<OpenInvoice[]>([]);
const loadingOptions = ref(false);
const optionsError = ref('');
const clientError = ref('');

const form = useForm({
    submission_token: props.defaults.submission_token,
    direction: 'customer' as 'customer' | 'supplier',
    party_id: '',
    allocation_date: props.defaults.allocation_date,
    lines: [] as AllocationLine[],
});

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const parties = computed(() =>
    direction.value === 'customer' ? props.customers : props.suppliers,
);
const fieldError = (key: string) =>
    (form.errors as Record<string, string>)[key];
const total = computed(() =>
    form.lines.reduce((sum, line) => sum + Number(line.amount || 0), 0),
);

const loadOptions = async () => {
    optionsError.value = '';
    advances.value = [];
    invoices.value = [];

    if (!partyId.value) {
        return;
    }

    loadingOptions.value = true;

    try {
        const url = allocationOptions({
            query: {
                direction: direction.value,
                party_id: partyId.value,
            },
        }).url;
        const response = await fetch(url, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error('options-failed');
        }

        const data = (await response.json()) as {
            advances: Advance[];
            invoices: OpenInvoice[];
        };
        advances.value = data.advances;
        invoices.value = data.invoices;
    } catch {
        optionsError.value = 'دریافت Advanceها و فاکتورهای باز انجام نشد.';
    } finally {
        loadingOptions.value = false;
    }
};

const changeDirection = (value: 'customer' | 'supplier') => {
    direction.value = value;
    form.direction = value;
    partyId.value = '';
    form.party_id = '';
    form.lines = [];
    advances.value = [];
    invoices.value = [];
};

const changeParty = () => {
    form.party_id = partyId.value;
    form.lines = [];
    void loadOptions();
};

const addLine = () => {
    const source = advances.value[0];
    const invoice = invoices.value[0];

    if (!source || !invoice) {
        clientError.value =
            'برای این طرف‌حساب Advance و فاکتور باز کافی وجود ندارد.';
        return;
    }

    form.lines.push({
        source_id: source.id.toString(),
        invoice_id: invoice.id.toString(),
        amount: String(
            Math.min(Number(source.unallocated), Number(invoice.outstanding)),
        ),
    });
};

const removeLine = (index: number) => {
    form.lines.splice(index, 1);
};

const submit = () => {
    clientError.value = '';

    if (!partyId.value) {
        clientError.value = 'ابتدا طرف‌حساب را انتخاب کنید.';
        return;
    }

    if (!form.lines.length) {
        clientError.value = 'حداقل یک ردیف تخصیص اضافه کنید.';
        return;
    }

    const invalid = form.lines.find((line) => Number(line.amount) <= 0);

    if (invalid) {
        clientError.value = 'مبلغ هر ردیف باید بزرگ‌تر از صفر باشد.';
        return;
    }

    form.transform((data) => ({
        ...data,
        direction: direction.value,
        party_id: partyId.value,
        allocation_date: allocationDate.value,
        lines: data.lines.map((line) => ({
            source_id: Number(line.source_id),
            invoice_id: Number(line.invoice_id),
            amount: line.amount,
        })),
    })).post(storeAllocation().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.lines = [];
            partyId.value = '';
            form.party_id = '';
        },
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'تخصیص وجوه',
                href: treasuryAllocations(),
            },
        ],
    },
});
</script>

<template>
    <Head title="تخصیص وجوه" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <ArrowLeftRight class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">تخصیص وجوه</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    پیش‌دریافت‌ها و پیش‌پرداخت‌ها را به فاکتورهای باز تخصیص دهید
                    — بدون حرکت وجه، فقط انتقال Advance ↔ AR/AP.
                </p>
            </div>
        </div>

        <section class="rounded-2xl border bg-card p-5">
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    :variant="direction === 'customer' ? 'default' : 'outline'"
                    size="sm"
                    @click="changeDirection('customer')"
                >
                    پیش‌دریافت مشتری
                </Button>
                <Button
                    type="button"
                    :variant="direction === 'supplier' ? 'default' : 'outline'"
                    size="sm"
                    @click="changeDirection('supplier')"
                >
                    پیش‌پرداخت تأمین‌کننده
                </Button>
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div class="grid gap-1.5">
                    <Label for="party_id">
                        {{ direction === 'customer' ? 'مشتری' : 'تأمین‌کننده' }}
                    </Label>
                    <select
                        id="party_id"
                        v-model="partyId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                        @change="changeParty"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="party in parties"
                            :key="party.party_id"
                            :value="party.party_id"
                        >
                            {{ party.name }} ({{ party.code }})
                        </option>
                    </select>
                    <InputError :message="form.errors.party_id" />
                </div>
                <div class="grid gap-1.5">
                    <Label>تاریخ تخصیص</Label>
                    <JalaliDatePicker
                        v-model="allocationDate"
                        :min="fiscal_year.starts_on"
                        :max="fiscal_year.ends_on"
                    />
                    <InputError :message="form.errors.allocation_date" />
                </div>
            </div>

            <p v-if="loadingOptions" class="mt-4 text-xs text-muted-foreground">
                در حال دریافت Advanceها و فاکتورها...
            </p>
            <p v-else-if="optionsError" class="mt-4 text-xs text-red-600">
                {{ optionsError }}
            </p>
        </section>

        <section v-if="partyId" class="grid gap-4 lg:grid-cols-2">
            <div class="rounded-2xl border bg-card p-4">
                <h2 class="mb-3 text-sm font-bold">
                    {{
                        direction === 'customer'
                            ? 'پیش‌دریافت‌های قابل تخصیص'
                            : 'پیش‌پرداخت‌های قابل تخصیص'
                    }}
                </h2>
                <div class="space-y-2">
                    <div
                        v-for="advance in advances"
                        :key="advance.id"
                        class="flex items-center justify-between rounded-xl border bg-background px-3 py-2 text-xs"
                    >
                        <span>
                            <span class="font-mono" dir="ltr">{{
                                advance.number
                            }}</span>
                            <span class="mr-2 text-muted-foreground">{{
                                advance.date
                            }}</span>
                        </span>
                        <span class="font-semibold">
                            {{ money.format(Number(advance.unallocated)) }}
                        </span>
                    </div>
                    <p
                        v-if="!advances.length"
                        class="py-4 text-center text-xs text-muted-foreground"
                    >
                        Advance تخصیص‌نیافته‌ای وجود ندارد.
                    </p>
                </div>
            </div>
            <div class="rounded-2xl border bg-card p-4">
                <h2 class="mb-3 text-sm font-bold">فاکتورهای باز</h2>
                <div class="space-y-2">
                    <div
                        v-for="invoice in invoices"
                        :key="invoice.id"
                        class="flex items-center justify-between rounded-xl border bg-background px-3 py-2 text-xs"
                    >
                        <span>
                            <span class="font-mono" dir="ltr">{{
                                invoice.number
                            }}</span>
                            <span class="mr-2 text-muted-foreground">{{
                                invoice.date
                            }}</span>
                        </span>
                        <span class="font-semibold">
                            {{ money.format(Number(invoice.outstanding)) }}
                        </span>
                    </div>
                    <p
                        v-if="!invoices.length"
                        class="py-4 text-center text-xs text-muted-foreground"
                    >
                        فاکتور بازی وجود ندارد.
                    </p>
                </div>
            </div>
        </section>

        <section v-if="partyId" class="rounded-2xl border bg-card p-5">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-bold">ردیف‌های تخصیص</h2>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    @click="addLine"
                >
                    <Plus class="size-4" />
                    افزودن ردیف
                </Button>
            </div>

            <div class="mt-4 overflow-x-auto">
                <table class="w-full min-w-[760px] text-right text-sm">
                    <thead class="border-b text-xs text-muted-foreground">
                        <tr>
                            <th class="py-2">Advance</th>
                            <th class="py-2">فاکتور</th>
                            <th class="py-2">مبلغ</th>
                            <th class="py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(line, index) in form.lines"
                            :key="index"
                            class="border-b last:border-0"
                        >
                            <td class="py-2 pl-2">
                                <select
                                    v-model="line.source_id"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                >
                                    <option
                                        v-for="advance in advances"
                                        :key="advance.id"
                                        :value="advance.id.toString()"
                                    >
                                        {{ advance.number }} —
                                        {{
                                            money.format(
                                                Number(advance.unallocated),
                                            )
                                        }}
                                    </option>
                                </select>
                            </td>
                            <td class="py-2 pl-2">
                                <select
                                    v-model="line.invoice_id"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                >
                                    <option
                                        v-for="invoice in invoices"
                                        :key="invoice.id"
                                        :value="invoice.id.toString()"
                                    >
                                        {{ invoice.number }} —
                                        {{
                                            money.format(
                                                Number(invoice.outstanding),
                                            )
                                        }}
                                    </option>
                                </select>
                            </td>
                            <td class="py-2 pl-2">
                                <Input
                                    v-model="line.amount"
                                    inputmode="decimal"
                                    dir="ltr"
                                    class="h-9 text-left"
                                />
                            </td>
                            <td class="py-2">
                                <Button
                                    type="button"
                                    size="icon-sm"
                                    variant="ghost"
                                    class="text-red-600"
                                    @click="removeLine(index)"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </td>
                        </tr>
                        <tr v-if="!form.lines.length">
                            <td
                                colspan="4"
                                class="py-6 text-center text-xs text-muted-foreground"
                            >
                                هنوز ردیفی اضافه نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="mt-4 flex items-center justify-between border-t pt-4">
                <p class="text-xs text-muted-foreground">
                    جمع تخصیص:
                    <span class="font-bold text-foreground">
                        {{ money.format(total) }}
                    </span>
                </p>
                <Button
                    type="button"
                    :disabled="form.processing || !form.lines.length"
                    @click="submit"
                >
                    ثبت تخصیص
                </Button>
            </div>

            <p
                v-if="
                    clientError || fieldError('allocation') || form.errors.lines
                "
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{
                    clientError || fieldError('allocation') || form.errors.lines
                }}
            </p>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">تاریخچهٔ تخصیص‌ها</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">تاریخ</th>
                            <th class="px-4 py-3">نوع</th>
                            <th class="px-4 py-3">طرف‌حساب</th>
                            <th class="px-4 py-3">فاکتورها</th>
                            <th class="px-4 py-3">مبلغ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="batch in batches"
                            :key="batch.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 text-xs">
                                {{ batch.allocation_date }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{
                                    batch.direction === 'customer'
                                        ? 'پیش‌دریافت'
                                        : 'پیش‌پرداخت'
                                }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ batch.party_name }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ batch.document_numbers.join(', ') }}
                            </td>
                            <td class="px-4 py-3 font-semibold">
                                {{ money.format(Number(batch.amount)) }}
                            </td>
                        </tr>
                        <tr v-if="!batches.length">
                            <td
                                colspan="5"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                هنوز تخصیصی ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
