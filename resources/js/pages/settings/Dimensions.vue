<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { FolderKanban, Plus, Save } from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import DimensionValueRow from '@/components/settings/DimensionValueRow.vue';
import { Button } from '@/components/ui/button';
import {
    edit as dimensionSettings,
    requirements as updateDimensionRequirements,
    store as storeDimension,
} from '@/routes/dimension-settings';

const props = defineProps<{
    types: Array<{
        id: number;
        code: string;
        name: string;
        values: Array<{
            id: number;
            code: string;
            name: string;
            is_active: boolean;
            usage_count: number;
        }>;
    }>;
    requirementAccounts: Array<{
        id: number;
        code: string;
        name: string;
        type: string;
        requirements: { cost_center: boolean; profit_center: boolean };
    }>;
}>();

const form = useForm({
    dimension_type_id: props.types[0]?.id.toString() ?? '',
    code: '',
    name: '',
});

const submit = () => {
    form.post(storeDimension().url, {
        preserveScroll: true,
        onSuccess: () => form.reset('code', 'name'),
    });
};

const requirementForm = useForm({
    requirements: Object.fromEntries(
        props.requirementAccounts.map((account) => [
            account.id,
            { ...account.requirements },
        ]),
    ) as Record<string, { cost_center: boolean; profit_center: boolean }>,
});

const submitRequirements = () => {
    requirementForm.patch(updateDimensionRequirements().url, {
        preserveScroll: true,
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'تفصیلی‌ها',
                href: dimensionSettings(),
            },
        ],
    },
});
</script>

<template>
    <Head title="مدیریت تفصیلی‌ها" />

    <div class="space-y-6">
        <Heading
            variant="small"
            title="مدیریت تفصیلی‌های اختیاری"
            description="پروژه، مرکز هزینه و مرکز سود را برای استفاده در اسناد و گزارش‌ها تعریف کنید."
        />

        <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
            <div class="flex items-center gap-2">
                <FolderKanban class="size-5 text-primary" />
                <h2 class="text-sm font-bold">افزودن مقدار تفصیلی</h2>
            </div>

            <form
                class="mt-4 grid gap-3 sm:grid-cols-[1fr_1fr_2fr_auto]"
                @submit.prevent="submit"
            >
                <label class="space-y-1.5">
                    <span class="text-xs font-semibold">نوع</span>
                    <select
                        v-model="form.dimension_type_id"
                        class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                    >
                        <option
                            v-for="type in types"
                            :key="type.id"
                            :value="type.id.toString()"
                        >
                            {{ type.name }}
                        </option>
                    </select>
                    <InputError :message="form.errors.dimension_type_id" />
                </label>
                <label class="space-y-1.5">
                    <span class="text-xs font-semibold">کد</span>
                    <input
                        v-model="form.code"
                        maxlength="80"
                        placeholder="PRJ-001"
                        class="h-10 w-full rounded-xl border bg-background px-3 font-mono text-sm uppercase"
                        required
                    />
                    <InputError :message="form.errors.code" />
                </label>
                <label class="space-y-1.5">
                    <span class="text-xs font-semibold">نام</span>
                    <input
                        v-model="form.name"
                        maxlength="150"
                        placeholder="پروژهٔ توسعه شعبه"
                        class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                        required
                    />
                    <InputError :message="form.errors.name" />
                </label>
                <Button
                    type="submit"
                    class="mt-auto h-10 rounded-xl"
                    :disabled="form.processing"
                >
                    <Plus class="size-4" />
                    افزودن
                </Button>
            </form>
        </section>

        <section
            v-for="type in types"
            :key="type.id"
            class="overflow-hidden rounded-2xl border bg-card shadow-sm"
        >
            <div class="border-b px-5 py-4">
                <h2 class="text-sm font-bold">{{ type.name }}</h2>
                <p class="mt-1 text-[10px] text-muted-foreground">
                    {{ type.values.length }} مقدار تعریف‌شده
                </p>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead class="bg-muted/40 text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2 text-right font-semibold">
                                کد
                            </th>
                            <th class="px-3 py-2 text-right font-semibold">
                                نام
                            </th>
                            <th class="px-3 py-2 text-center font-semibold">
                                فعال
                            </th>
                            <th class="px-3 py-2 text-center font-semibold">
                                استفاده
                            </th>
                            <th class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <DimensionValueRow
                            v-for="value in type.values"
                            :key="value.id"
                            :value="value"
                        />
                        <tr v-if="type.values.length === 0">
                            <td
                                colspan="5"
                                class="px-4 py-8 text-center text-muted-foreground"
                            >
                                هنوز مقداری برای این نوع ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            v-if="requirementAccounts.length"
            class="overflow-hidden rounded-2xl border bg-card shadow-sm"
        >
            <div
                class="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4"
            >
                <div>
                    <h2 class="text-sm font-bold">الزام تفصیلی حساب‌ها</h2>
                    <p class="mt-1 text-[10px] text-muted-foreground">
                        برای حساب‌های درآمد و هزینه، مرکز هزینه یا مرکز سود را
                        اجباری کنید.
                    </p>
                </div>
                <Button
                    type="button"
                    :disabled="requirementForm.processing"
                    @click="submitRequirements"
                >
                    <Save class="size-4" />
                    ذخیره الزامات
                </Button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead class="bg-muted/40 text-muted-foreground">
                        <tr>
                            <th class="px-4 py-3 text-right font-semibold">
                                حساب
                            </th>
                            <th class="px-4 py-3 text-center font-semibold">
                                مرکز هزینه
                            </th>
                            <th class="px-4 py-3 text-center font-semibold">
                                مرکز سود
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="account in requirementAccounts"
                            :key="account.id"
                        >
                            <td class="px-4 py-3">
                                <span class="font-mono text-[10px]">{{
                                    account.code
                                }}</span>
                                — {{ account.name }}
                            </td>
                            <td class="px-4 py-3 text-center">
                                <input
                                    v-if="account.type === 'expense'"
                                    v-model="
                                        requirementForm.requirements[account.id]
                                            .cost_center
                                    "
                                    type="checkbox"
                                    class="size-4 rounded border"
                                />
                                <span
                                    v-else
                                    class="text-[10px] text-muted-foreground"
                                    >—</span
                                >
                            </td>
                            <td class="px-4 py-3 text-center">
                                <input
                                    v-model="
                                        requirementForm.requirements[account.id]
                                            .profit_center
                                    "
                                    type="checkbox"
                                    class="size-4 rounded border"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <p
            v-if="types.length === 0"
            class="rounded-2xl border border-dashed px-5 py-10 text-center text-sm text-muted-foreground"
        >
            نوع تفصیلی قابل مدیریتی تعریف نشده است.
        </p>
    </div>
</template>
