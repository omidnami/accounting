<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Banknote, CalendarClock, Coins, Save } from '@lucide/vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { todayIso } from '@/lib/jalali';
import {
    base as updateBase,
    edit as currencySettings,
    store as storeCurrency,
} from '@/routes/currency-settings';
import { store as storeRate } from '@/routes/currency-settings/rates';

const props = defineProps<{
    base_currency: { id: number; code: string; name: string };
    can_change_base: boolean;
    currencies: Array<{
        id: number;
        code: string;
        name: string;
        symbol: string | null;
        precision: number;
        is_active: boolean;
        is_base: boolean;
    }>;
    rates: Array<{
        id: number;
        quote_currency_id: number;
        quote_code: string | null;
        quote_name: string | null;
        rate: string;
        effective_at: string;
        source: string | null;
    }>;
}>();

const baseForm = useForm({
    base_currency_id: props.base_currency.id,
});

const currencyForm = useForm({
    code: '',
    name: '',
    symbol: '',
    precision: 2,
});

const rateForm = useForm({
    quote_currency_id: '',
    rate: '',
    effective_at: todayIso(),
    source: '',
});

const quoteCurrencies = () =>
    props.currencies.filter(
        (currency) => currency.is_active && !currency.is_base,
    );

const saveBase = () => {
    baseForm.patch(updateBase().url, { preserveScroll: true });
};

const saveCurrency = () => {
    currencyForm.post(storeCurrency().url, {
        preserveScroll: true,
        onSuccess: () =>
            currencyForm.reset('code', 'name', 'symbol', 'precision'),
    });
};

const saveRate = () => {
    rateForm.post(storeRate().url, {
        preserveScroll: true,
        onSuccess: () => rateForm.reset('rate', 'source'),
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'تنظیمات ارز',
                href: currencySettings(),
            },
        ],
    },
});
</script>

<template>
    <Head title="تنظیمات ارز" />

    <div class="space-y-6">
        <Heading
            variant="small"
            title="تنظیمات ارز و نرخ تسعیر"
            description="ارز پایه شرکت، ارزهای خارجی و نرخ تاریخی تسعیر را مدیریت کنید."
        />

        <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
            <div class="flex items-center gap-2">
                <Coins class="size-5 text-primary" />
                <h2 class="text-sm font-bold">ارز پایه شرکت</h2>
            </div>
            <p class="mt-2 text-xs leading-6 text-muted-foreground">
                همهٔ اسناد و گزارش‌ها در این ارز ثبت می‌شوند. تا زمانی که سند یا
                نرخی ثبت نشده باشد، تغییر آن مجاز است.
            </p>

            <form
                class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end"
                @submit.prevent="saveBase"
            >
                <label class="flex-1 space-y-1.5">
                    <span class="text-xs font-semibold">ارز پایه</span>
                    <select
                        v-model="baseForm.base_currency_id"
                        class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                        :disabled="!can_change_base"
                    >
                        <option
                            v-for="currency in currencies.filter(
                                (item) => item.is_active,
                            )"
                            :key="currency.id"
                            :value="currency.id"
                        >
                            {{ currency.code }} — {{ currency.name }}
                        </option>
                    </select>
                    <InputError :message="baseForm.errors.base_currency_id" />
                </label>
                <Button
                    type="submit"
                    :disabled="!can_change_base || baseForm.processing"
                >
                    <Save class="size-4" />
                    ذخیره
                </Button>
            </form>

            <p
                v-if="!can_change_base"
                class="mt-3 rounded-xl border border-amber-300/60 bg-amber-50 px-3 py-2 text-[11px] leading-6 text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300"
            >
                ارز پایه قفل است؛ چون سند یا نرخ تسعیر ثبت شده است.
            </p>
        </section>

        <div class="grid gap-5 lg:grid-cols-2">
            <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="flex items-center gap-2">
                    <Banknote class="size-5 text-primary" />
                    <h2 class="text-sm font-bold">افزودن ارز</h2>
                </div>

                <form class="mt-4 grid gap-3" @submit.prevent="saveCurrency">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="space-y-1.5">
                            <span class="text-xs font-semibold">کد ارز</span>
                            <input
                                v-model="currencyForm.code"
                                maxlength="3"
                                placeholder="USD"
                                class="h-10 w-full rounded-xl border bg-background px-3 text-sm uppercase"
                                required
                            />
                            <InputError :message="currencyForm.errors.code" />
                        </label>
                        <label class="space-y-1.5">
                            <span class="text-xs font-semibold">نام</span>
                            <input
                                v-model="currencyForm.name"
                                placeholder="دلار آمریکا"
                                class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                                required
                            />
                            <InputError :message="currencyForm.errors.name" />
                        </label>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="space-y-1.5">
                            <span class="text-xs font-semibold">نماد</span>
                            <input
                                v-model="currencyForm.symbol"
                                maxlength="10"
                                placeholder="$"
                                class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                            />
                            <InputError :message="currencyForm.errors.symbol" />
                        </label>
                        <label class="space-y-1.5">
                            <span class="text-xs font-semibold">دقت اعشار</span>
                            <input
                                v-model.number="currencyForm.precision"
                                type="number"
                                min="0"
                                max="4"
                                class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                            />
                            <InputError
                                :message="currencyForm.errors.precision"
                            />
                        </label>
                    </div>
                    <Button type="submit" :disabled="currencyForm.processing">
                        <Save class="size-4" />
                        ثبت ارز
                    </Button>
                </form>

                <div class="mt-5 overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead class="text-muted-foreground">
                            <tr class="border-b">
                                <th class="px-2 py-2 text-right">کد</th>
                                <th class="px-2 py-2 text-right">نام</th>
                                <th class="px-2 py-2 text-right">دقت</th>
                                <th class="px-2 py-2 text-right">وضعیت</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="currency in currencies"
                                :key="currency.id"
                                class="border-b last:border-0"
                            >
                                <td class="px-2 py-2 font-mono">
                                    {{ currency.code }}
                                </td>
                                <td class="px-2 py-2">{{ currency.name }}</td>
                                <td class="px-2 py-2">
                                    {{ currency.precision }}
                                </td>
                                <td class="px-2 py-2">
                                    <span
                                        v-if="currency.is_base"
                                        class="rounded-full bg-primary/10 px-2 py-0.5 text-[10px] text-primary"
                                        >پایه</span
                                    >
                                    <span
                                        v-else
                                        class="rounded-full bg-muted px-2 py-0.5 text-[10px]"
                                        >عادی</span
                                    >
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="flex items-center gap-2">
                    <CalendarClock class="size-5 text-primary" />
                    <h2 class="text-sm font-bold">ثبت نرخ تسعیر</h2>
                </div>
                <p class="mt-2 text-xs leading-6 text-muted-foreground">
                    نرخ یعنی چند واحد
                    <span class="font-bold">{{ base_currency.code }}</span>
                    برای یک واحد ارز خارجی. نرخ‌ها تاریخی‌اند و سند از آخرین نرخ
                    معتبر تا تاریخ خودش استفاده می‌کند.
                </p>

                <form class="mt-4 grid gap-3" @submit.prevent="saveRate">
                    <label class="space-y-1.5">
                        <span class="text-xs font-semibold">ارز خارجی</span>
                        <select
                            v-model="rateForm.quote_currency_id"
                            class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                            required
                        >
                            <option value="" disabled>انتخاب ارز</option>
                            <option
                                v-for="currency in quoteCurrencies()"
                                :key="currency.id"
                                :value="currency.id"
                            >
                                {{ currency.code }} — {{ currency.name }}
                            </option>
                        </select>
                        <InputError
                            :message="rateForm.errors.quote_currency_id"
                        />
                    </label>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="space-y-1.5">
                            <span class="text-xs font-semibold">نرخ</span>
                            <input
                                v-model="rateForm.rate"
                                inputmode="decimal"
                                placeholder="1000000"
                                class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                                required
                            />
                            <InputError :message="rateForm.errors.rate" />
                        </label>
                        <label class="space-y-1.5">
                            <span class="text-xs font-semibold"
                                >تاریخ اعتبار</span
                            >
                            <JalaliDatePicker
                                v-model="rateForm.effective_at"
                                required
                            />
                            <InputError
                                :message="rateForm.errors.effective_at"
                            />
                        </label>
                    </div>

                    <label class="space-y-1.5">
                        <span class="text-xs font-semibold"
                            >منبع نرخ (اختیاری)</span
                        >
                        <input
                            v-model="rateForm.source"
                            maxlength="50"
                            placeholder="مثلاً بانک مرکزی"
                            class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                        />
                        <InputError :message="rateForm.errors.source" />
                    </label>

                    <Button type="submit" :disabled="rateForm.processing">
                        <Save class="size-4" />
                        ثبت نرخ
                    </Button>
                </form>

                <div class="mt-5 overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead class="text-muted-foreground">
                            <tr class="border-b">
                                <th class="px-2 py-2 text-right">ارز</th>
                                <th class="px-2 py-2 text-right">نرخ</th>
                                <th class="px-2 py-2 text-right">
                                    تاریخ اعتبار
                                </th>
                                <th class="px-2 py-2 text-right">منبع</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="rate in rates"
                                :key="rate.id"
                                class="border-b last:border-0"
                            >
                                <td class="px-2 py-2 font-mono">
                                    {{ rate.quote_code }}
                                </td>
                                <td class="px-2 py-2 font-mono">
                                    {{ rate.rate }}
                                </td>
                                <td class="px-2 py-2">
                                    {{ rate.effective_at }}
                                </td>
                                <td class="px-2 py-2">
                                    {{ rate.source ?? '—' }}
                                </td>
                            </tr>
                            <tr v-if="rates.length === 0">
                                <td
                                    colspan="4"
                                    class="px-2 py-6 text-center text-muted-foreground"
                                >
                                    هنوز نرخی ثبت نشده است.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</template>
