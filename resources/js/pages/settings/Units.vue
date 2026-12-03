<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Ruler, Save, X } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    edit as unitSettings,
    status as updateUnitStatus,
    store as storeUnit,
    update as updateUnit,
} from '@/routes/unit-settings';

type Unit = {
    id: number;
    code: string;
    name: string;
    dimension: string;
    precision: number;
    is_active: boolean;
    usage_count: number;
};

const props = defineProps<{
    units: Unit[];
}>();

const dimensionLabels: Record<string, string> = {
    quantity: 'تعداد',
    weight: 'وزن',
    volume: 'حجم',
    length: 'طول',
    time: 'زمان',
    custom: 'سفارشی',
};

const form = useForm({
    code: '',
    name: '',
    dimension: 'quantity',
    precision: 3,
});

const editForm = useForm({
    name: '',
    precision: 3,
});
const editingId = ref<number | null>(null);

const submit = () => {
    form.post(storeUnit().url, {
        preserveScroll: true,
        onSuccess: () => form.reset('code', 'name'),
    });
};

const startEdit = (unit: Unit) => {
    editingId.value = unit.id;
    editForm.name = unit.name;
    editForm.precision = unit.precision;
};

const cancelEdit = () => {
    editingId.value = null;
    editForm.reset();
};

const saveEdit = (unit: Unit) => {
    editForm.patch(updateUnit(unit.id).url, {
        preserveScroll: true,
        onSuccess: cancelEdit,
    });
};

const toggle = (unit: Unit) => {
    router.patch(
        updateUnitStatus(unit.id).url,
        { is_active: !unit.is_active },
        { preserveScroll: true },
    );
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'تنظیمات واحدها',
                href: unitSettings(),
            },
        ],
    },
});
</script>

<template>
    <Head title="تنظیمات واحدهای اندازه‌گیری" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <Ruler class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">واحدهای اندازه‌گیری</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    واحد پایه، خرید و فروش کالاها از این فهرست انتخاب می‌شود.
                </p>
            </div>
        </div>

        <section class="rounded-2xl border bg-card p-5">
            <h2 class="mb-4 text-sm font-bold">افزودن واحد</h2>
            <form
                class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5"
                @submit.prevent="submit"
            >
                <div class="grid gap-1.5">
                    <Label for="code">کد</Label>
                    <Input
                        id="code"
                        v-model="form.code"
                        dir="ltr"
                        placeholder="PCS"
                        class="h-10 text-left"
                    />
                    <InputError :message="form.errors.code" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="name">نام</Label>
                    <Input id="name" v-model="form.name" class="h-10" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="dimension">بُعد</Label>
                    <select
                        id="dimension"
                        v-model="form.dimension"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option
                            v-for="(label, value) in dimensionLabels"
                            :key="value"
                            :value="value"
                        >
                            {{ label }}
                        </option>
                    </select>
                    <InputError :message="form.errors.dimension" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="precision">دقت اعشار</Label>
                    <Input
                        id="precision"
                        v-model.number="form.precision"
                        type="number"
                        min="0"
                        max="3"
                        dir="ltr"
                        class="h-10 text-left"
                    />
                    <InputError :message="form.errors.precision" />
                </div>
                <div class="flex items-end">
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        class="w-full"
                    >
                        <Plus class="size-4" />
                        افزودن
                    </Button>
                </div>
            </form>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <table class="w-full text-right text-sm">
                <thead
                    class="border-b bg-muted/30 text-xs text-muted-foreground"
                >
                    <tr>
                        <th class="px-4 py-3">کد</th>
                        <th class="px-4 py-3">نام</th>
                        <th class="px-4 py-3">بُعد</th>
                        <th class="px-4 py-3">دقت</th>
                        <th class="px-4 py-3">استفاده</th>
                        <th class="px-4 py-3">وضعیت</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="unit in props.units"
                        :key="unit.id"
                        class="border-b last:border-0"
                    >
                        <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                            {{ unit.code }}
                        </td>
                        <td class="px-4 py-3">
                            <template v-if="editingId === unit.id">
                                <Input v-model="editForm.name" class="h-9" />
                                <InputError :message="editForm.errors.name" />
                            </template>
                            <template v-else>{{ unit.name }}</template>
                        </td>
                        <td class="px-4 py-3 text-xs">
                            {{
                                dimensionLabels[unit.dimension] ??
                                unit.dimension
                            }}
                        </td>
                        <td class="px-4 py-3">
                            <template v-if="editingId === unit.id">
                                <Input
                                    v-model.number="editForm.precision"
                                    type="number"
                                    min="0"
                                    max="3"
                                    dir="ltr"
                                    class="h-9 w-20 text-left"
                                />
                                <InputError
                                    :message="editForm.errors.precision"
                                />
                            </template>
                            <template v-else>{{ unit.precision }}</template>
                        </td>
                        <td class="px-4 py-3 text-xs">
                            {{ unit.usage_count }} کالا
                        </td>
                        <td class="px-4 py-3">
                            <button
                                type="button"
                                class="rounded-full px-3 py-1 text-[10px] font-semibold"
                                :class="
                                    unit.is_active
                                        ? 'bg-emerald-500/10 text-emerald-700'
                                        : 'bg-muted text-muted-foreground'
                                "
                                @click="toggle(unit)"
                            >
                                {{ unit.is_active ? 'فعال' : 'غیرفعال' }}
                            </button>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-1">
                                <template v-if="editingId === unit.id">
                                    <Button
                                        type="button"
                                        size="icon-sm"
                                        variant="ghost"
                                        @click="saveEdit(unit)"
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
                                    @click="startEdit(unit)"
                                >
                                    <Pencil class="size-4" />
                                </Button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>
    </div>
</template>
