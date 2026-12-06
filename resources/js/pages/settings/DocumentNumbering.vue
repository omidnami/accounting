<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Hash, Pencil, Save, X } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    edit as documentNumbering,
    update as updateSequence,
} from '@/routes/document-numbering-settings';

type FiscalYear = {
    id: number;
    title: string;
    starts_on: string;
    ends_on: string;
    is_current: boolean;
};

type Sequence = {
    id: number;
    branch_id: number;
    branch_name: string | null;
    branch_code: string | null;
    document_type: string;
    document_type_label: string;
    prefix: string;
    pattern: string;
    next_number: number;
    padding: number;
    reset_policy: string;
    is_active: boolean;
    last_allocated_at: string | null;
    preview: string;
};

const props = defineProps<{
    fiscal_years: FiscalYear[];
    selected_year_id: number | null;
    branches: Array<{
        id: number;
        code: string;
        name: string;
        is_active: boolean;
    }>;
    sequences: Sequence[];
    reset_policies: Array<{ value: string; label: string }>;
    tokens: string[];
}>();

const editingId = ref<number | null>(null);
const editForm = useForm({
    prefix: '',
    pattern: '',
    padding: 6,
    reset_policy: 'fiscal_year',
    is_active: true,
});

const changeYear = (event: Event) => {
    const fiscalYearId = Number((event.target as HTMLSelectElement).value);

    router.get(
        documentNumbering().url,
        { fiscal_year_id: fiscalYearId },
        { preserveScroll: true, preserveState: true },
    );
};

const startEdit = (sequence: Sequence) => {
    editingId.value = sequence.id;
    editForm.prefix = sequence.prefix;
    editForm.pattern = sequence.pattern;
    editForm.padding = sequence.padding;
    editForm.reset_policy = sequence.reset_policy;
    editForm.is_active = sequence.is_active;
};

const cancelEdit = () => {
    editingId.value = null;
    editForm.reset();
};

const saveEdit = (sequence: Sequence) => {
    editForm.patch(updateSequence(sequence.id).url, {
        preserveScroll: true,
        onSuccess: cancelEdit,
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'شماره‌گذاری اسناد',
                href: documentNumbering(),
            },
        ],
    },
});
</script>

<template>
    <Head title="تنظیمات شماره‌گذاری اسناد" />

    <div class="space-y-6 p-4 sm:p-6">
        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
        >
            <div class="flex items-start gap-3">
                <span
                    class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
                >
                    <Hash class="size-5" />
                </span>
                <div>
                    <h1 class="text-lg font-bold">شماره‌گذاری اسناد</h1>
                    <p class="mt-1 text-xs text-muted-foreground">
                        الگو، padding و سیاست reset برای هر شعبه و نوع سند.
                    </p>
                </div>
            </div>
            <div class="grid gap-1.5">
                <Label for="fiscal_year_id">سال مالی</Label>
                <select
                    id="fiscal_year_id"
                    :value="selected_year_id ?? ''"
                    class="h-10 rounded-xl border bg-background px-3 text-sm"
                    @change="changeYear"
                >
                    <option
                        v-for="year in fiscal_years"
                        :key="year.id"
                        :value="year.id"
                    >
                        {{ year.title }}
                        {{ year.is_current ? '(جاری)' : '' }}
                    </option>
                </select>
            </div>
        </div>

        <div
            class="rounded-2xl border bg-muted/20 p-4 text-xs text-muted-foreground"
        >
            توکن‌های مجاز:
            <span
                v-for="token in tokens"
                :key="token"
                dir="ltr"
                class="mx-1 rounded bg-background px-2 py-1 font-mono"
            >
                {{ token }}
            </span>
            <p class="mt-2">
                شمارهٔ بعدی فقط نمایشی است و برای جلوگیری از دوباره‌شماری قابل
                ویرایش نیست.
            </p>
        </div>

        <section class="overflow-x-auto rounded-2xl border bg-card">
            <table class="w-full min-w-[1100px] text-right text-sm">
                <thead
                    class="border-b bg-muted/30 text-xs text-muted-foreground"
                >
                    <tr>
                        <th class="px-4 py-3">شعبه</th>
                        <th class="px-4 py-3">نوع سند</th>
                        <th class="px-4 py-3">پیشوند</th>
                        <th class="px-4 py-3">الگو</th>
                        <th class="px-4 py-3">padding</th>
                        <th class="px-4 py-3">reset</th>
                        <th class="px-4 py-3">بعدی</th>
                        <th class="px-4 py-3">پیش‌نمایش</th>
                        <th class="px-4 py-3">وضعیت</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="sequence in sequences"
                        :key="sequence.id"
                        class="border-b last:border-0"
                    >
                        <td class="px-4 py-3">
                            <span class="font-semibold">
                                {{ sequence.branch_name }}
                            </span>
                            <span
                                class="mr-1 font-mono text-[10px] text-muted-foreground"
                                dir="ltr"
                            >
                                {{ sequence.branch_code }}
                            </span>
                        </td>
                        <td class="px-4 py-3">
                            {{ sequence.document_type_label }}
                        </td>
                        <td class="px-4 py-3">
                            <Input
                                v-if="editingId === sequence.id"
                                v-model="editForm.prefix"
                                dir="ltr"
                                class="h-9 min-w-32 text-left"
                            />
                            <span v-else class="font-mono text-xs" dir="ltr">
                                {{ sequence.prefix }}
                            </span>
                            <InputError
                                v-if="editingId === sequence.id"
                                :message="editForm.errors.prefix"
                            />
                        </td>
                        <td class="px-4 py-3">
                            <Input
                                v-if="editingId === sequence.id"
                                v-model="editForm.pattern"
                                dir="ltr"
                                class="h-9 min-w-56 text-left"
                            />
                            <span v-else class="font-mono text-xs" dir="ltr">
                                {{ sequence.pattern }}
                            </span>
                            <InputError
                                v-if="editingId === sequence.id"
                                :message="editForm.errors.pattern"
                            />
                        </td>
                        <td class="px-4 py-3">
                            <Input
                                v-if="editingId === sequence.id"
                                v-model.number="editForm.padding"
                                type="number"
                                min="1"
                                max="12"
                                dir="ltr"
                                class="h-9 w-20 text-left"
                            />
                            <span v-else>{{ sequence.padding }}</span>
                            <InputError
                                v-if="editingId === sequence.id"
                                :message="editForm.errors.padding"
                            />
                        </td>
                        <td class="px-4 py-3">
                            <select
                                v-if="editingId === sequence.id"
                                v-model="editForm.reset_policy"
                                class="h-9 rounded-xl border bg-background px-2 text-xs"
                            >
                                <option
                                    v-for="policy in reset_policies"
                                    :key="policy.value"
                                    :value="policy.value"
                                >
                                    {{ policy.label }}
                                </option>
                            </select>
                            <span v-else class="text-xs">
                                {{
                                    reset_policies.find(
                                        (policy) =>
                                            policy.value ===
                                            sequence.reset_policy,
                                    )?.label
                                }}
                            </span>
                        </td>
                        <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                            {{ sequence.next_number }}
                        </td>
                        <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                            {{ sequence.preview }}
                        </td>
                        <td class="px-4 py-3">
                            <label
                                v-if="editingId === sequence.id"
                                class="flex items-center gap-2 text-xs"
                            >
                                <input
                                    v-model="editForm.is_active"
                                    type="checkbox"
                                    class="size-4"
                                />
                                فعال
                            </label>
                            <span
                                v-else
                                class="rounded-full px-3 py-1 text-[10px] font-semibold"
                                :class="
                                    sequence.is_active
                                        ? 'bg-emerald-500/10 text-emerald-700'
                                        : 'bg-muted text-muted-foreground'
                                "
                            >
                                {{ sequence.is_active ? 'فعال' : 'غیرفعال' }}
                            </span>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-1">
                                <template v-if="editingId === sequence.id">
                                    <Button
                                        type="button"
                                        size="icon-sm"
                                        variant="ghost"
                                        @click="saveEdit(sequence)"
                                    >
                                        <Save class="size-4" />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon-sm"
                                        variant="ghost"
                                        @click="cancelEdit"
                                    >
                                        <X class="size-4" />
                                    </Button>
                                </template>
                                <Button
                                    v-else
                                    type="button"
                                    size="icon-sm"
                                    variant="ghost"
                                    @click="startEdit(sequence)"
                                >
                                    <Pencil class="size-4" />
                                </Button>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="!sequences.length">
                        <td
                            colspan="10"
                            class="px-4 py-8 text-center text-xs text-muted-foreground"
                        >
                            برای این سال مالی شماره‌گذاری‌ای ثبت نشده است.
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>
    </div>
</template>
