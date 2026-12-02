<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Save, Trash2 } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    destroy as destroyDimension,
    update as updateDimension,
} from '@/routes/dimension-settings';

const props = defineProps<{
    value: {
        id: number;
        code: string;
        name: string;
        is_active: boolean;
        usage_count: number;
    };
}>();

const form = useForm({
    code: props.value.code,
    name: props.value.name,
    is_active: props.value.is_active,
});

const valueError = computed(
    () => (form.errors as Record<string, string | undefined>).value,
);

const save = () => {
    form.patch(updateDimension(props.value.id).url, { preserveScroll: true });
};

const remove = () => {
    if (props.value.usage_count > 0) {
        return;
    }

    router.delete(destroyDimension(props.value.id).url, {
        preserveScroll: true,
    });
};
</script>

<template>
    <tr class="border-b last:border-0">
        <td class="px-3 py-2">
            <input
                v-model="form.code"
                class="h-9 w-28 rounded-lg border bg-background px-2 font-mono text-[11px]"
                :disabled="value.usage_count > 0"
            />
            <InputError :message="form.errors.code" />
        </td>
        <td class="px-3 py-2">
            <input
                v-model="form.name"
                class="h-9 w-full min-w-40 rounded-lg border bg-background px-2 text-xs"
            />
            <InputError :message="form.errors.name" />
        </td>
        <td class="px-3 py-2 text-center">
            <input
                v-model="form.is_active"
                type="checkbox"
                class="size-4 rounded border"
            />
        </td>
        <td class="px-3 py-2 text-center text-[10px] text-muted-foreground">
            {{ value.usage_count }}
        </td>
        <td class="px-3 py-2">
            <div class="flex justify-end gap-1">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="size-8"
                    :disabled="form.processing"
                    aria-label="ذخیره"
                    @click="save"
                >
                    <Save class="size-3.5" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    class="size-8 text-red-600"
                    :disabled="value.usage_count > 0"
                    aria-label="حذف"
                    @click="remove"
                >
                    <Trash2 class="size-3.5" />
                </Button>
            </div>
            <InputError :message="valueError" />
        </td>
    </tr>
</template>
