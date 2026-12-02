<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Boxes, Save, ShieldCheck } from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    apply as applyAccountPack,
    edit as accountPack,
    update as updateAccountPack,
} from '@/routes/account-pack';

const props = defineProps<{
    pack: {
        code: string;
        version: string;
        name: string;
        items_count: number;
        mappings_count: number;
        manifest_hash: string | null;
        applied_at: string | null;
    } | null;
    mappings: Array<{
        mapping_key: string;
        label: string;
        account_id: number;
        account_code: string | null;
        account_name: string | null;
        version: number;
    }>;
    accounts: Array<{ id: number; code: string; name: string }>;
    parity: {
        counts: {
            pack_items: number;
            store_accounts: number;
            mappings: number;
            missing_accounts: number;
            missing_mappings: number;
            blocking_issues: number;
        };
        can_apply: boolean;
        issues: Array<{ type: string; code: string; message: string }>;
    } | null;
}>();

const form = useForm({
    mappings: Object.fromEntries(
        props.mappings.map((mapping) => [
            mapping.mapping_key,
            mapping.account_id,
        ]),
    ) as Record<string, number>,
});

const applyForm = useForm({});

const submit = () => {
    form.patch(updateAccountPack().url, { preserveScroll: true });
};

const applyMissing = () => {
    applyForm.post(applyAccountPack().url, { preserveScroll: true });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'بستهٔ حساب‌ها',
                href: accountPack(),
            },
        ],
    },
});
</script>

<template>
    <Head title="بستهٔ حساب‌ها" />

    <div class="space-y-6">
        <Heading
            variant="small"
            title="بستهٔ حساب‌ها و نگاشت پیش‌فرض"
            description="بستهٔ فعال، تعداد حساب‌ها و حساب مقصد هر کلید ثبت را مدیریت کنید."
        />

        <section
            v-if="pack"
            class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6"
        >
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="flex items-center gap-3">
                    <span
                        class="flex size-10 items-center justify-center rounded-2xl bg-primary/10 text-primary"
                    >
                        <Boxes class="size-5" />
                    </span>
                    <div>
                        <h2 class="text-sm font-bold">
                            {{ pack.name }}
                        </h2>
                        <p
                            class="mt-1 font-mono text-[11px] text-muted-foreground"
                        >
                            {{ pack.code }}@{{ pack.version }}
                        </p>
                    </div>
                </div>
                <div
                    class="flex flex-wrap gap-3 text-[11px] text-muted-foreground"
                >
                    <span class="rounded-full bg-muted px-3 py-1">
                        {{ pack.items_count }} حساب
                    </span>
                    <span class="rounded-full bg-muted px-3 py-1">
                        {{ pack.mappings_count }} نگاشت
                    </span>
                    <span
                        v-if="pack.applied_at"
                        class="rounded-full bg-muted px-3 py-1"
                    >
                        اعمال‌شده
                    </span>
                </div>
            </div>
            <p
                class="mt-4 flex items-center gap-2 text-[10px] leading-6 text-muted-foreground"
            >
                <ShieldCheck class="size-4 shrink-0" />
                تغییر هر نگاشت فقط روی اسناد جدید اثر دارد؛ اسناد ثبت‌شده
                بازنویسی نمی‌شوند و نسخهٔ نگاشت افزایش می‌یابد.
            </p>
        </section>

        <section
            v-if="parity"
            class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6"
        >
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="text-sm font-bold">تطبیق بسته با فروشگاه</h2>
                    <p class="mt-1 text-[10px] text-muted-foreground">
                        بررسی می‌کند حساب‌ها و نگاشت‌های بسته با دادهٔ فعلی
                        فروشگاه هم‌خوان باشند.
                    </p>
                </div>
                <Button
                    v-if="parity.can_apply"
                    type="button"
                    :disabled="applyForm.processing"
                    @click="applyMissing"
                >
                    <Save class="size-4" />
                    ایجاد موارد ناقص
                </Button>
            </div>

            <div class="mt-4 grid gap-2 text-[11px] sm:grid-cols-3">
                <div class="rounded-xl bg-muted/40 px-3 py-2">
                    حساب‌های بسته:
                    <span class="font-bold">{{
                        parity.counts.pack_items
                    }}</span>
                </div>
                <div class="rounded-xl bg-muted/40 px-3 py-2">
                    حساب‌های فروشگاه:
                    <span class="font-bold">{{
                        parity.counts.store_accounts
                    }}</span>
                </div>
                <div class="rounded-xl bg-muted/40 px-3 py-2">
                    نگاشت‌ها:
                    <span class="font-bold">{{ parity.counts.mappings }}</span>
                </div>
            </div>

            <p
                v-if="parity.issues.length === 0"
                class="mt-4 rounded-xl border border-emerald-300/60 bg-emerald-50 px-3 py-2 text-[11px] text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-300"
            >
                بسته با دادهٔ فعلی کاملاً منطبق است.
            </p>
            <div v-else class="mt-4 space-y-2">
                <p class="text-[11px] font-semibold">
                    {{ parity.issues.length }} مورد نیازمند بررسی
                </p>
                <ul class="space-y-1 text-[10px] leading-6">
                    <li
                        v-for="issue in parity.issues"
                        :key="`${issue.type}-${issue.code}`"
                        class="rounded-lg bg-amber-50 px-3 py-1.5 text-amber-800 dark:bg-amber-500/10 dark:text-amber-300"
                    >
                        <span class="font-mono">{{ issue.code }}</span> —
                        {{ issue.message }}
                    </li>
                </ul>
            </div>
        </section>

        <form
            class="overflow-hidden rounded-2xl border bg-card shadow-sm"
            @submit.prevent="submit"
        >
            <div
                class="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4"
            >
                <div>
                    <h2 class="text-sm font-bold">نگاشت کلیدهای ثبت</h2>
                    <p class="mt-1 text-[10px] text-muted-foreground">
                        برای هر عملیات مالی، حساب معین مقصد را انتخاب کنید.
                    </p>
                </div>
                <Button type="submit" :disabled="form.processing">
                    <Save class="size-4" />
                    ذخیره نگاشت‌ها
                </Button>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead class="bg-muted/40 text-muted-foreground">
                        <tr>
                            <th class="px-4 py-3 text-right font-semibold">
                                کلید
                            </th>
                            <th class="px-4 py-3 text-right font-semibold">
                                عنوان
                            </th>
                            <th class="px-4 py-3 text-right font-semibold">
                                حساب مقصد
                            </th>
                            <th class="px-4 py-3 text-right font-semibold">
                                نسخه
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="mapping in mappings"
                            :key="mapping.mapping_key"
                            class="align-middle"
                        >
                            <td
                                class="px-4 py-3 font-mono text-[10px] text-muted-foreground"
                            >
                                {{ mapping.mapping_key }}
                            </td>
                            <td class="px-4 py-3 font-semibold">
                                {{ mapping.label }}
                            </td>
                            <td class="px-4 py-3">
                                <select
                                    v-model="form.mappings[mapping.mapping_key]"
                                    class="h-9 w-full min-w-56 rounded-xl border bg-background px-3 text-xs"
                                >
                                    <option
                                        v-for="account in accounts"
                                        :key="account.id"
                                        :value="account.id"
                                    >
                                        {{ account.code }} — {{ account.name }}
                                    </option>
                                </select>
                            </td>
                            <td
                                class="px-4 py-3 text-[10px] text-muted-foreground"
                            >
                                {{ mapping.version }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="border-t px-5 py-4">
                <InputError :message="form.errors.mappings" />
            </div>
        </form>
    </div>
</template>
