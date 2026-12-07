<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowLeftRight, ArrowRight, Landmark, Wallet } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    index as treasuryTransfers,
    store as storeTransfer,
} from '@/routes/treasury-transfers';

type AccountOption = {
    id: number;
    code: string;
    name: string;
    type: 'cash' | 'bank' | 'card';
    is_default: boolean;
    gl_account: { code: string; name: string };
};

type TransferRow = {
    id: number;
    transfer_number: string;
    transfer_date: string;
    amount: string;
    reference: string | null;
    description: string | null;
    entry_number: string | null;
    source: { code: string | null; name: string | null; type?: string };
    destination: { code: string | null; name: string | null; type?: string };
};

const props = defineProps<{
    defaults: { transfer_date: string; submission_token: string };
    fiscal_year: { title: string; starts_on: string; ends_on: string };
    branch: { id: number; name: string };
    accounts: AccountOption[];
    transfers: TransferRow[];
}>();

const transferDate = ref(props.defaults.transfer_date);
const sourceId = ref('');
const destinationId = ref('');
const clientError = ref('');

const form = useForm({
    submission_token: props.defaults.submission_token,
    transfer_date: props.defaults.transfer_date,
    source_treasury_account_id: '',
    destination_treasury_account_id: '',
    amount: '',
    reference: '',
    description: '',
});

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const fieldError = (key: string) =>
    (form.errors as Record<string, string>)[key];

const typeLabels: Record<string, string> = {
    cash: 'صندوق',
    bank: 'بانک',
    card: 'کارت',
};

const sourceAccount = computed(() =>
    props.accounts.find((account) => account.id === Number(sourceId.value)),
);
const destinationAccount = computed(() =>
    props.accounts.find(
        (account) => account.id === Number(destinationId.value),
    ),
);
const availableDestinations = computed(() =>
    props.accounts.filter((account) => account.id !== Number(sourceId.value)),
);

const swapAccounts = () => {
    const source = sourceId.value;
    sourceId.value = destinationId.value;
    destinationId.value = source;
};

const submit = () => {
    clientError.value = '';

    if (!sourceId.value || !destinationId.value) {
        clientError.value = 'حساب مبدأ و مقصد را انتخاب کنید.';
        return;
    }

    if (sourceId.value === destinationId.value) {
        clientError.value = 'حساب مبدأ و مقصد نباید یکسان باشند.';
        return;
    }

    if (Number(form.amount) <= 0) {
        clientError.value = 'مبلغ انتقال باید بزرگ‌تر از صفر باشد.';
        return;
    }

    form.transform((data) => ({
        ...data,
        transfer_date: transferDate.value,
        source_treasury_account_id: Number(sourceId.value),
        destination_treasury_account_id: Number(destinationId.value),
        amount: data.amount,
        reference: data.reference || null,
        description: data.description || null,
    })).post(storeTransfer().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset(
                'amount',
                'reference',
                'description',
                'source_treasury_account_id',
                'destination_treasury_account_id',
            );
            form.submission_token = crypto.randomUUID();
            sourceId.value = '';
            destinationId.value = '';
        },
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'انتقال وجه',
                href: treasuryTransfers(),
            },
        ],
    },
});
</script>

<template>
    <Head title="انتقال وجه" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <ArrowLeftRight class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">انتقال وجه بین حساب‌های خزانه</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    انتقال بین صندوق و بانک فقط یک سند حسابداری دارد؛ بدهکار
                    حساب مقصد و بستانکار حساب مبدأ.
                </p>
            </div>
        </div>

        <section class="rounded-2xl border bg-card p-5">
            <div class="grid gap-4 lg:grid-cols-4">
                <div class="grid gap-1.5">
                    <Label>تاریخ انتقال</Label>
                    <JalaliDatePicker
                        v-model="transferDate"
                        :min="fiscal_year.starts_on"
                        :max="fiscal_year.ends_on"
                    />
                    <InputError :message="form.errors.transfer_date" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="source_account">از حساب</Label>
                    <select
                        id="source_account"
                        v-model="sourceId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="account in accounts"
                            :key="account.id"
                            :value="account.id"
                        >
                            {{ account.name }} ({{ typeLabels[account.type] }})
                            — {{ account.code }}
                        </option>
                    </select>
                    <InputError
                        :message="form.errors.source_treasury_account_id"
                    />
                </div>
                <div class="grid gap-1.5">
                    <div class="flex items-center justify-between">
                        <Label for="destination_account">به حساب</Label>
                        <Button
                            type="button"
                            size="icon-sm"
                            variant="ghost"
                            title="جابه‌جایی حساب‌ها"
                            @click="swapAccounts"
                        >
                            <ArrowLeftRight class="size-3.5" />
                        </Button>
                    </div>
                    <select
                        id="destination_account"
                        v-model="destinationId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="account in availableDestinations"
                            :key="account.id"
                            :value="account.id"
                        >
                            {{ account.name }} ({{ typeLabels[account.type] }})
                            — {{ account.code }}
                        </option>
                    </select>
                    <InputError
                        :message="form.errors.destination_treasury_account_id"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="amount">مبلغ انتقال</Label>
                    <Input
                        id="amount"
                        v-model="form.amount"
                        inputmode="decimal"
                        dir="ltr"
                        class="text-left"
                        placeholder="0"
                    />
                    <InputError :message="form.errors.amount" />
                </div>
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div class="grid gap-1.5">
                    <Label for="reference">شماره پیگیری / مرجع</Label>
                    <Input
                        id="reference"
                        v-model="form.reference"
                        dir="ltr"
                        class="text-left"
                        placeholder="اختیاری"
                    />
                    <InputError :message="form.errors.reference" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="description">توضیحات</Label>
                    <Input
                        id="description"
                        v-model="form.description"
                        placeholder="اختیاری"
                    />
                    <InputError :message="form.errors.description" />
                </div>
            </div>

            <div
                v-if="sourceAccount && destinationAccount"
                class="mt-4 flex flex-wrap items-center gap-3 rounded-xl border bg-muted/20 px-4 py-3 text-xs"
            >
                <span class="flex items-center gap-1.5">
                    <Wallet
                        v-if="sourceAccount.type === 'cash'"
                        class="size-4"
                    />
                    <Landmark v-else class="size-4" />
                    {{ sourceAccount.name }}
                </span>
                <ArrowRight class="size-4 text-muted-foreground" />
                <span class="flex items-center gap-1.5">
                    <Wallet
                        v-if="destinationAccount.type === 'cash'"
                        class="size-4"
                    />
                    <Landmark v-else class="size-4" />
                    {{ destinationAccount.name }}
                </span>
                <span class="font-bold">
                    {{ money.format(Number(form.amount || 0)) }}
                </span>
                <span class="text-muted-foreground">
                    Dr {{ destinationAccount.gl_account.code }} / Cr
                    {{ sourceAccount.gl_account.code }}
                </span>
            </div>

            <div class="mt-4 flex items-center justify-between gap-3">
                <p v-if="!accounts.length" class="text-xs text-red-600">
                    حساب خزانهٔ فعالی در این شعبه وجود ندارد.
                </p>
                <span v-else class="text-xs text-muted-foreground">
                    شعبه: {{ branch.name }}
                </span>
                <Button
                    type="button"
                    :disabled="form.processing || !accounts.length"
                    @click="submit"
                >
                    ثبت انتقال
                </Button>
            </div>

            <p
                v-if="clientError || fieldError('transfer')"
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ clientError || fieldError('transfer') }}
            </p>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">تاریخچهٔ انتقال‌ها</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">شماره سند</th>
                            <th class="px-4 py-3">تاریخ</th>
                            <th class="px-4 py-3">از</th>
                            <th class="px-4 py-3">به</th>
                            <th class="px-4 py-3">مبلغ</th>
                            <th class="px-4 py-3">سند حسابداری</th>
                            <th class="px-4 py-3">مرجع</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="transfer in transfers"
                            :key="transfer.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ transfer.transfer_number }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ transfer.transfer_date }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ transfer.source.name }}
                                <span class="text-muted-foreground">
                                    ({{
                                        typeLabels[transfer.source.type ?? '']
                                    }})
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ transfer.destination.name }}
                                <span class="text-muted-foreground">
                                    ({{
                                        typeLabels[
                                            transfer.destination.type ?? ''
                                        ]
                                    }})
                                </span>
                            </td>
                            <td class="px-4 py-3 font-semibold">
                                {{ money.format(Number(transfer.amount)) }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ transfer.entry_number ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ transfer.reference ?? '—' }}
                            </td>
                        </tr>
                        <tr v-if="!transfers.length">
                            <td
                                colspan="7"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                هنوز انتقالی ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
