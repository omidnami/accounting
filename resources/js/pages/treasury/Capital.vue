<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Landmark, PiggyBank } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    index as capitalTransactions,
    store as storeCapital,
} from '@/routes/capital-transactions';

type Kind = 'contribution' | 'withdrawal';
type Settlement = 'cash' | 'non_cash';
type TreasuryOption = {
    id: number;
    code: string;
    name: string;
    type: 'cash' | 'bank' | 'card';
    gl_account: { code: string; name: string };
};
type AccountOption = { id: number; code: string; name: string };
type PartyOption = { id: number; code: string; name: string };
type TransactionRow = {
    id: number;
    document_number: string;
    transaction_date: string;
    kind: Kind;
    settlement_type: Settlement;
    amount: string;
    reference: string | null;
    description: string | null;
    entry_number: string | null;
    treasury_name: string | null;
    asset_account: { code: string; name: string } | null;
    party_name: string | null;
};

const props = defineProps<{
    defaults: { transaction_date: string; submission_token: string };
    fiscal_year: { title: string; starts_on: string; ends_on: string };
    branch: { id: number; name: string };
    treasury_accounts: TreasuryOption[];
    asset_accounts: AccountOption[];
    parties: PartyOption[];
    transactions: TransactionRow[];
}>();

const kind = ref<Kind>('contribution');
const settlement = ref<Settlement>('cash');
const transactionDate = ref(props.defaults.transaction_date);
const treasuryAccountId = ref('');
const assetAccountId = ref('');
const partyId = ref('');
const clientError = ref('');

const form = useForm({
    submission_token: props.defaults.submission_token,
    transaction_date: props.defaults.transaction_date,
    treasury_account_id: '',
    asset_account_id: '',
    party_id: '',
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

const isCash = computed(() => settlement.value === 'cash');
const kindLabel: Record<Kind, string> = {
    contribution: 'آورده سرمایه',
    withdrawal: 'برداشت سرمایه',
};
const settlementLabel: Record<Settlement, string> = {
    cash: 'نقدی / بانکی',
    non_cash: 'غیرنقدی',
};
const selectedTreasury = computed(() =>
    props.treasury_accounts.find(
        (account) => account.id === Number(treasuryAccountId.value),
    ),
);
const selectedAsset = computed(() =>
    props.asset_accounts.find(
        (account) => account.id === Number(assetAccountId.value),
    ),
);
const previewDebit = computed(() => {
    if (kind.value === 'withdrawal') {
        return 'برداشت سرمایه (3201)';
    }

    return isCash.value
        ? `خزانه ${selectedTreasury.value?.gl_account.code ?? ''}`
        : `دارایی ${selectedAsset.value?.code ?? ''}`;
});
const previewCredit = computed(() => {
    if (kind.value === 'contribution') {
        return 'سرمایه مالک (3101)';
    }

    return isCash.value
        ? `خزانه ${selectedTreasury.value?.gl_account.code ?? ''}`
        : `دارایی ${selectedAsset.value?.code ?? ''}`;
});

const changeKind = (next: Kind) => {
    kind.value = next;
};

const changeSettlement = (next: Settlement) => {
    settlement.value = next;

    if (next === 'cash') {
        assetAccountId.value = '';
    } else {
        treasuryAccountId.value = '';
    }
};

watch(transactionDate, (value) => {
    form.transaction_date = value;
});

const submit = () => {
    clientError.value = '';

    if (Number(form.amount) <= 0) {
        clientError.value = 'مبلغ تراکنش باید بزرگ‌تر از صفر باشد.';
        return;
    }

    if (isCash.value && !treasuryAccountId.value) {
        clientError.value = 'حساب خزانه را انتخاب کنید.';
        return;
    }

    if (!isCash.value && !assetAccountId.value) {
        clientError.value = 'حساب دارایی غیرجاری را انتخاب کنید.';
        return;
    }

    form.transform((data) => ({
        ...data,
        transaction_date: transactionDate.value,
        kind: kind.value,
        settlement_type: settlement.value,
        treasury_account_id:
            isCash.value && treasuryAccountId.value
                ? Number(treasuryAccountId.value)
                : null,
        asset_account_id:
            !isCash.value && assetAccountId.value
                ? Number(assetAccountId.value)
                : null,
        party_id: partyId.value ? Number(partyId.value) : null,
    })).post(storeCapital().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.submission_token = crypto.randomUUID();
            treasuryAccountId.value = '';
            assetAccountId.value = '';
            partyId.value = '';
        },
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'آورده و برداشت سرمایه',
                href: capitalTransactions(),
            },
        ],
    },
});
</script>

<template>
    <Head title="آورده و برداشت سرمایه" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <PiggyBank class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">آورده و برداشت سرمایه</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    ثبت آورده یا برداشت مالک به‌صورت نقدی/بانکی یا غیرنقدی، بدون
                    ایجاد طرف‌حساب مصنوعی.
                </p>
            </div>
        </div>

        <section class="rounded-2xl border bg-card p-5">
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    :variant="kind === 'contribution' ? 'default' : 'outline'"
                    @click="changeKind('contribution')"
                >
                    آورده سرمایه
                </Button>
                <Button
                    type="button"
                    :variant="kind === 'withdrawal' ? 'default' : 'outline'"
                    @click="changeKind('withdrawal')"
                >
                    برداشت سرمایه
                </Button>
            </div>

            <div class="mt-5 grid gap-4 lg:grid-cols-4">
                <div class="grid gap-1.5">
                    <Label>تاریخ تراکنش</Label>
                    <JalaliDatePicker
                        v-model="transactionDate"
                        :min="fiscal_year.starts_on"
                        :max="fiscal_year.ends_on"
                    />
                    <InputError :message="fieldError('transaction_date')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="settlement_type">روش تسویه</Label>
                    <select
                        id="settlement_type"
                        :value="settlement"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                        @change="
                            changeSettlement(
                                ($event.target as HTMLSelectElement)
                                    .value as Settlement,
                            )
                        "
                    >
                        <option value="cash">نقدی / بانکی</option>
                        <option value="non_cash">غیرنقدی</option>
                    </select>
                    <InputError :message="fieldError('settlement_type')" />
                </div>
                <div v-if="isCash" class="grid gap-1.5">
                    <Label for="treasury_account_id">حساب خزانه</Label>
                    <select
                        id="treasury_account_id"
                        v-model="treasuryAccountId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="account in treasury_accounts"
                            :key="account.id"
                            :value="account.id"
                        >
                            {{ account.name }} — {{ account.gl_account.code }}
                        </option>
                    </select>
                    <InputError :message="fieldError('treasury_account_id')" />
                </div>
                <div v-else class="grid gap-1.5">
                    <Label for="asset_account_id">حساب دارایی غیرجاری</Label>
                    <select
                        id="asset_account_id"
                        v-model="assetAccountId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="account in asset_accounts"
                            :key="account.id"
                            :value="account.id"
                        >
                            {{ account.code }} — {{ account.name }}
                        </option>
                    </select>
                    <InputError :message="fieldError('asset_account_id')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="amount">مبلغ</Label>
                    <Input
                        id="amount"
                        v-model="form.amount"
                        inputmode="decimal"
                        dir="ltr"
                        class="text-left"
                        placeholder="0"
                    />
                    <InputError :message="fieldError('amount')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="party_id">مالک / سرمایه‌گذار (اختیاری)</Label>
                    <select
                        id="party_id"
                        v-model="partyId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">بدون طرف‌حساب</option>
                        <option
                            v-for="party in parties"
                            :key="party.id"
                            :value="party.id"
                        >
                            {{ party.name }} ({{ party.code }})
                        </option>
                    </select>
                    <InputError :message="fieldError('party_id')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="reference">شماره پیگیری / مرجع</Label>
                    <Input
                        id="reference"
                        v-model="form.reference"
                        dir="ltr"
                        class="text-left"
                        placeholder="اختیاری"
                    />
                    <InputError :message="fieldError('reference')" />
                </div>
                <div class="grid gap-1.5 lg:col-span-2">
                    <Label for="description">توضیحات</Label>
                    <Input
                        id="description"
                        v-model="form.description"
                        placeholder="اختیاری"
                    />
                    <InputError :message="fieldError('description')" />
                </div>
            </div>

            <div
                class="mt-5 flex flex-wrap items-center gap-3 rounded-xl border bg-muted/20 px-4 py-3 text-xs"
            >
                <span class="flex items-center gap-1.5">
                    <Landmark v-if="isCash" class="size-4" />
                    <PiggyBank v-else class="size-4" />
                    {{ kindLabel[kind] }}
                </span>
                <span class="font-bold">
                    {{ money.format(Number(form.amount || 0)) }}
                </span>
                <span class="text-muted-foreground">
                    Dr {{ previewDebit }} / Cr {{ previewCredit }}
                </span>
            </div>

            <div class="mt-4 flex items-center justify-between gap-3">
                <span class="text-xs text-muted-foreground">
                    شعبه: {{ branch.name }} · تسویه:
                    {{ settlementLabel[settlement] }}
                </span>
                <Button
                    type="button"
                    :disabled="form.processing"
                    @click="submit"
                >
                    ثبت سند سرمایه
                </Button>
            </div>

            <p
                v-if="clientError || fieldError('capital')"
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ clientError || fieldError('capital') }}
            </p>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">
                    تاریخچهٔ آورده و برداشت سرمایه
                </h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">شماره سند</th>
                            <th class="px-4 py-3">تاریخ</th>
                            <th class="px-4 py-3">نوع</th>
                            <th class="px-4 py-3">تسویه</th>
                            <th class="px-4 py-3">مبلغ</th>
                            <th class="px-4 py-3">مالک</th>
                            <th class="px-4 py-3">سند حسابداری</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="transaction in transactions"
                            :key="transaction.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ transaction.document_number }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ transaction.transaction_date }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    class="rounded-full px-2 py-1"
                                    :class="
                                        transaction.kind === 'contribution'
                                            ? 'bg-sky-500/10 text-sky-700'
                                            : 'bg-rose-500/10 text-rose-700'
                                    "
                                >
                                    {{ kindLabel[transaction.kind] }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{
                                    settlementLabel[transaction.settlement_type]
                                }}
                                <span
                                    v-if="transaction.treasury_name"
                                    class="text-muted-foreground"
                                >
                                    · {{ transaction.treasury_name }}
                                </span>
                                <span
                                    v-else-if="transaction.asset_account"
                                    class="text-muted-foreground"
                                >
                                    · {{ transaction.asset_account.name }}
                                </span>
                            </td>
                            <td class="px-4 py-3 font-semibold">
                                {{ money.format(Number(transaction.amount)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ transaction.party_name ?? '—' }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ transaction.entry_number ?? '—' }}
                            </td>
                        </tr>
                        <tr v-if="!transactions.length">
                            <td
                                colspan="7"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                هنوز تراکنش سرمایه‌ای ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
