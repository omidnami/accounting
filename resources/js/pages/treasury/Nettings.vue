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
    index as treasuryNettings,
    options as nettingOptions,
    store as storeNetting,
} from '@/routes/treasury-nettings';

type PartyOption = { id: number; code: string; name: string };
type InvoiceOption = {
    id: number;
    number: string;
    date: string;
    total: string;
    outstanding: string;
};
type NettingLine = {
    side: 'receivable' | 'payable';
    invoice_id: string;
    amount: string;
};

const props = defineProps<{
    defaults: { netting_date: string; submission_token: string };
    fiscal_year: { title: string; starts_on: string; ends_on: string };
    branch: { id: number; name: string };
    parties: PartyOption[];
    batches: Array<{
        id: number;
        netting_date: string;
        party_name: string | null;
        amount: string;
        lines_count: number;
        invoice_numbers: string[];
    }>;
}>();

const partyId = ref('');
const nettingDate = ref(props.defaults.netting_date);
const receivables = ref<InvoiceOption[]>([]);
const payables = ref<InvoiceOption[]>([]);
const loadingOptions = ref(false);
const optionsError = ref('');
const clientError = ref('');

const form = useForm({
    submission_token: props.defaults.submission_token,
    party_id: '',
    netting_date: props.defaults.netting_date,
    lines: [] as NettingLine[],
});

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const fieldError = (key: string) =>
    (form.errors as Record<string, string>)[key];
const totalReceivable = computed(() =>
    form.lines
        .filter((line) => line.side === 'receivable')
        .reduce((sum, line) => sum + Number(line.amount || 0), 0),
);
const totalPayable = computed(() =>
    form.lines
        .filter((line) => line.side === 'payable')
        .reduce((sum, line) => sum + Number(line.amount || 0), 0),
);

const loadOptions = async () => {
    optionsError.value = '';
    receivables.value = [];
    payables.value = [];

    if (!partyId.value) {
        return;
    }

    loadingOptions.value = true;

    try {
        const response = await fetch(
            nettingOptions({ query: { party_id: partyId.value } }).url,
            {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            },
        );

        if (!response.ok) {
            throw new Error('options-failed');
        }

        const data = (await response.json()) as {
            receivables: InvoiceOption[];
            payables: InvoiceOption[];
        };
        receivables.value = data.receivables;
        payables.value = data.payables;
    } catch {
        optionsError.value = 'دریافت فاکتورهای دریافتنی و پرداختنی انجام نشد.';
    } finally {
        loadingOptions.value = false;
    }
};

const changeParty = () => {
    form.party_id = partyId.value;
    form.lines = [];
    void loadOptions();
};

const addLine = (side: 'receivable' | 'payable') => {
    const options = side === 'receivable' ? receivables.value : payables.value;
    const invoice = options[0];

    if (!invoice) {
        clientError.value =
            side === 'receivable'
                ? 'فاکتور دریافتنی بازی وجود ندارد.'
                : 'فاکتور پرداختنی بازی وجود ندارد.';
        return;
    }

    form.lines.push({
        side,
        invoice_id: invoice.id.toString(),
        amount: invoice.outstanding,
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
        clientError.value =
            'حداقل یک ردیف دریافتنی و یک ردیف پرداختنی اضافه کنید.';
        return;
    }

    if (Math.abs(totalReceivable.value - totalPayable.value) > 0.009) {
        clientError.value = 'جمع دو سمت تهاتر باید برابر باشد.';
        return;
    }

    const invalid = form.lines.find((line) => Number(line.amount) <= 0);

    if (invalid) {
        clientError.value = 'مبلغ هر ردیف باید بزرگ‌تر از صفر باشد.';
        return;
    }

    form.transform((data) => ({
        ...data,
        party_id: partyId.value,
        netting_date: nettingDate.value,
        lines: data.lines.map((line) => ({
            side: line.side,
            invoice_id: Number(line.invoice_id),
            amount: line.amount,
        })),
    })).post(storeNetting().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.lines = [];
            partyId.value = '';
            form.party_id = '';
            receivables.value = [];
            payables.value = [];
        },
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'تهاتر حساب‌ها',
                href: treasuryNettings(),
            },
        ],
    },
});
</script>

<template>
    <Head title="تهاتر حساب‌ها" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <ArrowLeftRight class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">تهاتر حساب‌ها</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    تسویهٔ متقابل مطالبات و بدهی‌های یک طرف‌حساب بدون گردش وجه؛
                    فقط Dr AP / Cr AR.
                </p>
            </div>
        </div>

        <section class="rounded-2xl border bg-card p-5">
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-1.5">
                    <Label for="party_id">طرف‌حساب (مشتری + تأمین‌کننده)</Label>
                    <select
                        id="party_id"
                        v-model="partyId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                        @change="changeParty"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="party in parties"
                            :key="party.id"
                            :value="party.id"
                        >
                            {{ party.name }} ({{ party.code }})
                        </option>
                    </select>
                    <InputError :message="form.errors.party_id" />
                </div>
                <div class="grid gap-1.5">
                    <Label>تاریخ تهاتر</Label>
                    <JalaliDatePicker
                        v-model="nettingDate"
                        :min="fiscal_year.starts_on"
                        :max="fiscal_year.ends_on"
                    />
                    <InputError :message="form.errors.netting_date" />
                </div>
            </div>
            <p v-if="loadingOptions" class="mt-4 text-xs text-muted-foreground">
                در حال دریافت فاکتورها...
            </p>
            <p v-else-if="optionsError" class="mt-4 text-xs text-red-600">
                {{ optionsError }}
            </p>
        </section>

        <section v-if="partyId" class="grid gap-4 lg:grid-cols-2">
            <div class="rounded-2xl border bg-card p-4">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-sm font-bold">دریافتنی‌های باز</h2>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="addLine('receivable')"
                    >
                        <Plus class="size-4" />
                        ردیف
                    </Button>
                </div>
                <div class="space-y-2">
                    <div
                        v-for="invoice in receivables"
                        :key="invoice.id"
                        class="flex items-center justify-between rounded-xl border bg-background px-3 py-2 text-xs"
                    >
                        <span class="font-mono" dir="ltr">{{
                            invoice.number
                        }}</span>
                        <span class="font-semibold">{{
                            money.format(Number(invoice.outstanding))
                        }}</span>
                    </div>
                    <p
                        v-if="!receivables.length"
                        class="py-4 text-center text-xs text-muted-foreground"
                    >
                        فاکتور دریافتنی بازی وجود ندارد.
                    </p>
                </div>
            </div>
            <div class="rounded-2xl border bg-card p-4">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="text-sm font-bold">پرداختنی‌های باز</h2>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        @click="addLine('payable')"
                    >
                        <Plus class="size-4" />
                        ردیف
                    </Button>
                </div>
                <div class="space-y-2">
                    <div
                        v-for="invoice in payables"
                        :key="invoice.id"
                        class="flex items-center justify-between rounded-xl border bg-background px-3 py-2 text-xs"
                    >
                        <span class="font-mono" dir="ltr">{{
                            invoice.number
                        }}</span>
                        <span class="font-semibold">{{
                            money.format(Number(invoice.outstanding))
                        }}</span>
                    </div>
                    <p
                        v-if="!payables.length"
                        class="py-4 text-center text-xs text-muted-foreground"
                    >
                        فاکتور پرداختنی بازی وجود ندارد.
                    </p>
                </div>
            </div>
        </section>

        <section v-if="partyId" class="rounded-2xl border bg-card p-5">
            <h2 class="text-sm font-bold">ردیف‌های تهاتر</h2>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full min-w-[800px] text-right text-sm">
                    <thead class="border-b text-xs text-muted-foreground">
                        <tr>
                            <th class="py-2">سمت</th>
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
                                    v-model="line.side"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                >
                                    <option value="receivable">دریافتنی</option>
                                    <option value="payable">پرداختنی</option>
                                </select>
                            </td>
                            <td class="py-2 pl-2">
                                <select
                                    v-model="line.invoice_id"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                >
                                    <option
                                        v-for="invoice in line.side ===
                                        'receivable'
                                            ? receivables
                                            : payables"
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

            <div class="mt-4 grid gap-3 border-t pt-4 sm:grid-cols-2">
                <p class="text-xs text-muted-foreground">
                    جمع دریافتنی:
                    <span class="font-bold text-foreground">{{
                        money.format(totalReceivable)
                    }}</span>
                </p>
                <p class="text-xs text-muted-foreground">
                    جمع پرداختنی:
                    <span class="font-bold text-foreground">{{
                        money.format(totalPayable)
                    }}</span>
                </p>
            </div>

            <div class="mt-4 flex justify-end">
                <Button
                    type="button"
                    :disabled="form.processing || !form.lines.length"
                    @click="submit"
                >
                    ثبت تهاتر
                </Button>
            </div>

            <p
                v-if="clientError || fieldError('netting')"
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ clientError || fieldError('netting') }}
            </p>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">تاریخچهٔ تهاترها</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">تاریخ</th>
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
                                {{ batch.netting_date }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ batch.party_name }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ batch.invoice_numbers.join(', ') }}
                            </td>
                            <td class="px-4 py-3 font-semibold">
                                {{ money.format(Number(batch.amount)) }}
                            </td>
                        </tr>
                        <tr v-if="!batches.length">
                            <td
                                colspan="4"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                هنوز تهاتری ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
